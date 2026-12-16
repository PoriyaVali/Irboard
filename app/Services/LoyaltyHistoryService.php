<?php

namespace App\Services;

use App\Models\LoyaltyLog;
use App\Models\Order;
use App\Models\Plan;
use App\Models\ReservedPlan;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Credits the points of purchases made before loyalty points existed (or
 * while they were switched off), and the back-to-back bonus those purchases
 * would have earned.
 *
 * Purchase points are exact: every opened order that has no row in the
 * loyalty history gets one 'history' row worth LoyaltyService::pointsFor(),
 * the same rule a purchase earns by today, with the order in the row's unique
 * order_id. Running it again finds nothing left to credit.
 *
 * The bonus is a replay. The order table does not keep each purchase's
 * subscription end, so the account's plan and end date are rebuilt from the
 * orders in the order they were opened, by the rules OrderService and the
 * reserved-plan activation use today. Plans set by hand, gift cards and trials
 * are not orders and are not seen, and a rule changed since then is applied
 * as it is now. Only purchases before the account's first live-awarded order
 * are replayed: from that one on the live run has counted them already.
 */
final class LoyaltyHistoryService
{
    /** Orders that took effect: opened, or opened and later credited to a plan change (status 4 with surplus). */
    private const OPENED = [3, 4];

    /** @var array<int, bool>|null plan id => carries remaining days over on renewal */
    private static $carryOver;

    /**
     * What crediting one account's history would write, as it stands now.
     *
     * @return array{
     *   rows: list<array{type: string, points: int, detail: string, order_id: ?int}>,
     *   orders: int, points: int, bonuses: int, bonus: int, total: int,
     *   streak: ?array{count: int, order: int}
     * }
     */
    public static function plan(User $user): array
    {
        $orders = Order::where('user_id', $user->id)->whereIn('status', self::OPENED)->orderBy('id')->get();
        // A status 4 order is either an opened one whose remaining value a plan
        // change took over, or a late payment that went to the wallet without
        // ever opening. Only the first is a purchase.
        $offset = [];
        foreach ($orders as $order) {
            foreach ((array)$order->surplus_order_ids as $id) $offset[(int)$id] = true;
        }
        $orders = $orders->filter(fn (Order $order) => (int)$order->status === 3 || isset($offset[(int)$order->id]))->values();

        $log = LoyaltyLog::where('user_id', $user->id)->get(['type', 'order_id', 'detail']);
        $logged = [];
        $bonused = [];
        $live = PHP_INT_MAX;
        foreach ($log as $row) {
            if ($row->order_id !== null) $logged[(int)$row->order_id] = true;
            if ($row->type === 'order' && $row->order_id !== null) $live = min($live, (int)$row->order_id);
            // A bonus row names the order as "TRADE_NO #n".
            if ($row->type === 'streak') $bonused[strstr((string)$row->detail, ' #', true) ?: (string)$row->detail] = true;
        }
        // An order paid with points, opened or not: loyalty was live by then.
        $pointsPaid = Order::where('user_id', $user->id)->where('loyalty_points', '>', 0)->min('id');
        if ($pointsPaid) $live = min($live, (int)$pointsPaid);

        $bonus = self::replay($orders->filter(fn (Order $order) => (int)$order->id < $live)->values(), (int)$user->id);
        $counted = (int)$user->loyalty_streak_order;
        if ($counted > 0 && $counted !== ($bonus['last'] ?? 0) && $counted < $live) {
            // The live run counted an order without awarding it points (an
            // order worth under one point). Replay only what came before it.
            $bonus = self::replay($orders->filter(fn (Order $order) => (int)$order->id < $counted)->values(), (int)$user->id);
        }

        $rows = [];
        $summary = ['orders' => 0, 'points' => 0, 'bonuses' => 0, 'bonus' => 0];
        foreach ($orders as $order) {
            $points = LoyaltyService::pointsFor($order);
            if ($points !== 0 && !isset($logged[(int)$order->id])) {
                $rows[] = ['type' => 'history', 'points' => $points, 'detail' => (string)$order->trade_no, 'order_id' => (int)$order->id];
                $summary['orders']++;
                $summary['points'] += $points;
            }
            $run = $bonus['bonus'][(int)$order->id] ?? null;
            if ($run && !isset($bonused[(string)$order->trade_no])) {
                $rows[] = ['type' => 'streak', 'points' => $run[1], 'detail' => $order->trade_no . ' #' . $run[0], 'order_id' => null];
                $summary['bonuses']++;
                $summary['bonus'] += $run[1];
            }
        }
        // Continue the replayed run when the live one has not counted anything yet.
        $streak = ($bonus['last'] ?? 0) > $counted ? ['count' => $bonus['count'], 'order' => $bonus['last']] : null;
        return $summary + ['rows' => $rows, 'total' => $summary['points'] + $summary['bonus'], 'streak' => $streak];
    }

    /**
     * Write one account's plan, under its row lock, and tell the account.
     * Returns the plan that was written (empty rows when there was nothing,
     * or when the history is worth nothing in total and was left alone).
     */
    public static function apply(int $userId, bool $notify = true, int $delay = 0): array
    {
        $done = DB::transaction(function () use ($userId) {
            $user = User::lockForUpdate()->find($userId);
            if (!$user) return null;
            // Read under the lock, so a purchase opened meanwhile is seen with its row.
            $plan = self::plan($user);
            $balance = (int)$user->loyalty_points;
            $credit = $plan['total'] > 0 && $plan['rows'];
            if ($credit) {
                foreach ($plan['rows'] as $row) {
                    $balance += $row['points'];
                    LoyaltyService::log((int)$user->id, $row['points'], $balance, $row['type'], $row['detail'], $row['order_id']);
                }
            } else {
                $plan['rows'] = [];
            }
            $update = $credit ? ['loyalty_points' => $balance] : [];
            if ($plan['streak']) {
                $update += ['loyalty_streak' => $plan['streak']['count'], 'loyalty_streak_order' => $plan['streak']['order']];
            }
            if ($update) DB::table('v2_user')->where('id', $user->id)->update($update);
            return [$user, $plan, $balance];
        });
        if (!$done) return ['rows' => [], 'orders' => 0, 'points' => 0, 'bonuses' => 0, 'bonus' => 0, 'total' => 0, 'streak' => null, 'notified' => false];
        [$user, $plan, $balance] = $done;
        $plan['notified'] = $notify && $plan['rows'] && !$user->banned && $user->telegram_id
            && (string)config('v2board.telegram_bot_token', '') !== '';
        if ($plan['notified']) LoyaltyService::notify($user, self::noticeLines($plan), $balance, $delay);
        return $plan;
    }

    /** What the account is told. Markdown: no underscores, stars or brackets. */
    public static function noticeLines(array $plan): array
    {
        if ($plan['points'] <= 0) {
            return ['🎁 بابت سابقهٔ خریدهای شما ' . number_format($plan['total']) . ' امتیاز وفاداری به حسابتان اضافه شد.'];
        }
        $lines = ['🎁 بابت ' . number_format($plan['orders']) . ' خرید قبلی شما ' . number_format($plan['points'])
            . ' امتیاز وفاداری به حسابتان اضافه شد.'];
        if ($plan['bonus'] > 0) {
            $lines[] = '🔥 جایزهٔ خریدهای پشت‌سرهم: ' . number_format($plan['bonus']) . ' امتیاز دیگر.';
        }
        return $lines;
    }

    /**
     * Rebuild the run of back-to-back purchases. Returns the bonus of each
     * order that earned one ([n-th, points]), and the run after the last order.
     *
     * @return array{bonus: array<int, array{0: int, 1: int}>, count: int, last: ?int}
     */
    private static function replay($orders, int $userId): array
    {
        $reserved = ReservedPlan::where('user_id', $userId)->get(['order_id', 'status', 'activated_at'])->keyBy('order_id');
        $events = [];
        foreach ($orders as $order) {
            $at = (int)($order->paid_at ?: $order->created_at);
            $hold = $reserved->get($order->id);
            $events[] = [$at, 1, (int)$order->id, $order, $hold !== null];
            // A queued plan takes effect when it was activated; one still waiting, or cancelled, not yet.
            if ($hold && (int)$hold->status === 1 && $hold->activated_at) {
                $events[] = [(int)$hold->activated_at, 0, (int)$order->id, $order, false];
            }
        }
        // By time; at the same second an activation first, then purchases by id.
        usort($events, fn ($a, $b) => [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]]);

        $plan = null;
        $end = null;
        $count = 0;
        $last = null;
        $bonus = [];
        foreach ($events as [$at, $kind, $id, $order, $queued]) {
            if ($kind === 1 && LoyaltyService::countsForStreak($order)) {
                $prior = ['plan_id' => $plan, 'expired_at' => $end];
                $count = LoyaltyService::continues($prior, (int)$order->created_at) ? $count + 1 : 1;
                $points = LoyaltyService::streakBonus($count);
                if ($points > 0) $bonus[$id] = [$count, $points];
                $last = max($last ?? 0, $id);
            }
            if ($queued) continue; // its plan starts at its activation
            [$plan, $end] = self::effect($order, $at, $plan, $end, $kind === 0);
        }
        return ['bonus' => $bonus, 'count' => $count, 'last' => $last];
    }

    /** The plan and its end once $order took effect at $at, as the opening code sets them. */
    private static function effect(Order $order, int $at, ?int $plan, ?int $end, bool $activation): array
    {
        if ($order->is_gift || (int)$order->type === 9 || !$order->plan_id) return [$plan, $end];
        if (in_array($order->period, ['deposit', 'reset_price', ProductOrderService::PERIOD], true)) return [$plan, $end];
        if ($order->period === CustomPlanService::PERIOD) {
            $days = (int)(((array)$order->custom_snapshot)['duration_days'] ?? 0);
            return $days > 0 ? [(int)$order->plan_id, $at + $days * 86400] : [$plan, $end];
        }
        if ($order->period === 'onetime_price') return [(int)$order->plan_id, null];
        if (!array_key_exists($order->period, OrderService::STR_TO_TIME)) return [$plan, $end];
        $fresh = $activation || (int)$order->type === 3
            || ((int)$order->type === 2 && !self::carriesOver((int)$order->plan_id));
        $from = $fresh ? $at : max($end ?? 0, $at);
        return [(int)$order->plan_id, (int)OrderService::periodEnd($order->period, $from)];
    }

    private static function carriesOver(int $planId): bool
    {
        if (self::$carryOver === null) {
            self::$carryOver = [];
            foreach (Plan::query()->get(['id', 'carry_over_days']) as $plan) {
                self::$carryOver[(int)$plan->id] = (bool)$plan->carry_over_days;
            }
        }
        return self::$carryOver[$planId] ?? false;
    }

    /** Forget cached plan settings (tests, long-running workers). */
    public static function flush(): void
    {
        self::$carryOver = null;
    }
}
