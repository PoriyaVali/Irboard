<?php

namespace App\Services;

use App\Jobs\SendTelegramJob;
use App\Models\Coupon;
use App\Models\LoyaltyLog;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Loyalty points: earned on paid orders and on runs of back-to-back purchases,
 * spent on extra traffic, extra days, a personal discount code, or towards the
 * price of a plan or a tailored package.
 *
 * Points follow the money. An order is worth what it took from the customer
 * (gateway and wallet) less what it handed back to the wallet, so a plan
 * change that refunds part of an earlier purchase takes those points back,
 * and a wallet top-up earns nothing until the wallet is spent (otherwise the
 * same toman would earn twice). When points already spent are taken back the
 * balance goes below zero, and nothing can be spent until it is positive.
 *
 * A purchase continues a run when it was placed at most two days after the
 * previous subscription ran out (or before). The 3rd and the 6th purchase of a
 * run earn a bonus, then the count starts over: the 9th is a "3rd" again.
 *
 * Every change is one v2_loyalty_log row, written in the same transaction as
 * the balance and under the account's row lock: two taps or two queue workers
 * can neither spend the same points twice nor award one order twice.
 */
final class LoyaltyService
{
    public const DEFAULTS = [
        'loyalty_enable' => 0,
        'loyalty_toman_per_point' => 1000,
        // What one point is worth when it is spent: discount codes and paying
        // for a plan. 0 turns both off.
        'loyalty_point_toman' => 40,
        'loyalty_gb_points' => 100,
        'loyalty_day_points' => 150,
        'loyalty_daily_limit' => 3,
        'loyalty_streak3_points' => 100,
        'loyalty_streak6_points' => 300,
    ];

    /** A run of purchases survives this long after the subscription ran out. */
    public const STREAK_GAP = 2 * 86400;

    /** The reward sizes on offer: gigabytes, days, and points turned into a discount code. */
    public const PACKS = [
        'gb' => [1, 5, 10],
        'day' => [1, 7, 30],
        'coupon' => [250, 500, 1000],
    ];

    public const COUPON_DAYS = 30;
    public const HISTORY_PER_PAGE = 10;
    private const GB = 1073741824;
    private const CODE_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    /** @var \WeakMap|null connection => true once the loyalty schema is there */
    private static $ready;

    public static function setting(string $key): int
    {
        $value = config('v2board.' . $key);
        // The first version called the point's value loyalty_coupon_toman.
        if ($value === null && $key === 'loyalty_point_toman') $value = config('v2board.loyalty_coupon_toman');
        return max(0, (int)($value ?? self::DEFAULTS[$key]));
    }

    public static function enabled(): bool
    {
        return self::setting('loyalty_enable') === 1 && self::ready();
    }

    /**
     * Whether database/update.sql has added the loyalty columns and table. A
     * schema found once is not asked about again; a missing one is, so the
     * feature starts working as soon as the update runs.
     */
    public static function ready(): bool
    {
        $connection = DB::connection();
        self::$ready = self::$ready ?? new \WeakMap();
        if (isset(self::$ready[$connection])) return true;
        if (!Schema::hasTable('v2_loyalty_log')
            || !Schema::hasColumn('v2_user', 'loyalty_points')
            || !Schema::hasColumn('v2_coupon', 'owner_user_id')
            || !Schema::hasColumn('v2_user', 'loyalty_streak')
            || !Schema::hasColumn('v2_order', 'loyalty_points')) {
            return false;
        }
        self::$ready[$connection] = true;
        return true;
    }

    /** Points an order is worth once it is open; negative when it gave back more than it took. */
    public static function pointsFor(Order $order): int
    {
        if ((int)$order->type === 9) return 0; // wallet top-up: points come when the wallet is spent
        $net = (int)$order->total_amount + (int)$order->balance_amount - (int)$order->refund_amount;
        $rate = max(1, self::setting('loyalty_toman_per_point'));
        return $net >= 0 ? intdiv($net, $rate) : -intdiv(-$net, $rate);
    }

    /**
     * After OrderService::open(). $prior is the account's plan_id and
     * expired_at from just before the order took effect (null: unknown, no
     * streak). Never fails the opening: a problem here is only logged.
     */
    public static function afterOpen(int $orderId, ?array $prior = null): void
    {
        try {
            self::awardForOrder($orderId, $prior);
        } catch (\Throwable $e) {
            Log::warning('Loyalty points not awarded', ['order_id' => $orderId, 'exception' => get_class($e)]);
        }
    }

    /**
     * Award (or take back) the points of one opened order, and count it in the
     * account's run of purchases, once each. Returns the change in points.
     */
    public static function awardForOrder(int $orderId, ?array $prior = null): int
    {
        if (!self::enabled()) return 0;
        $done = DB::transaction(function () use ($orderId, $prior) {
            $order = Order::find($orderId);
            if (!$order || (int)$order->status !== 3) return null;
            $points = self::pointsFor($order);
            $streakable = $prior !== null && self::countsForStreak($order);
            if ($points === 0 && !$streakable) return null;
            $user = User::lockForUpdate()->find($order->user_id);
            if (!$user) return null;
            $balance = (int)$user->loyalty_points;
            $lines = [];
            // Under the account lock a second worker waits here. A locking read,
            // so it sees the row the first one committed meanwhile: a plain read
            // would use this transaction's snapshot, taken at the order read
            // above, and run into the unique key instead.
            if ($points !== 0 && !LoyaltyLog::where('order_id', $order->id)->lockForUpdate()->exists()) {
                $balance += $points;
                DB::table('v2_user')->where('id', $user->id)->update(['loyalty_points' => $balance]);
                self::log((int)$user->id, $points, $balance, 'order', (string)$order->trade_no, (int)$order->id);
                $lines[] = $points > 0
                    ? '🎁 ' . number_format($points) . ' امتیاز وفاداری برای این خرید گرفتید.'
                    : 'ℹ️ چون بخشی از مبلغ یک سفارش به کیف پول شما برگشت، ' . number_format(-$points) . ' امتیاز وفاداری کم شد.';
            }
            // Orders are counted in id order, so a replay cannot count one twice.
            if ($streakable && (int)$order->id > (int)$user->loyalty_streak_order) {
                $streak = self::continues($prior, (int)$order->created_at) ? (int)$user->loyalty_streak + 1 : 1;
                $bonus = self::streakBonus($streak);
                $balance += $bonus;
                DB::table('v2_user')->where('id', $user->id)->update([
                    'loyalty_streak' => $streak, 'loyalty_streak_order' => $order->id, 'loyalty_points' => $balance,
                ]);
                if ($bonus > 0) {
                    self::log((int)$user->id, $bonus, $balance, 'streak', $order->trade_no . ' #' . $streak);
                    $lines[] = '🔥 ' . self::ordinal($streak) . ' خرید پشت‌سرهم: ' . number_format($bonus) . ' امتیاز جایزه گرفتید.';
                }
            }
            return $lines ? [$user, $lines, $balance - (int)$user->loyalty_points, $balance] : null;
        });
        if (!$done) return 0;
        [$user, $lines, $change, $balance] = $done;
        self::notify($user, $lines, $balance);
        return $change;
    }

    /** Whether an opened order counts as a purchase in a run: something was paid for a plan, in money or points. */
    public static function countsForStreak(Order $order): bool
    {
        if (!$order->plan_id || (int)$order->type === 9 || $order->is_gift) return false;
        if (in_array($order->period, ['deposit', 'reset_price', ProductOrderService::PERIOD], true)) return false;
        return (int)$order->total_amount + (int)$order->balance_amount + (int)$order->loyalty_amount > 0;
    }

    /** Whether a purchase placed at $at continues the run: the subscription before it had not been over for more than two days. */
    public static function continues(?array $prior, int $at): bool
    {
        if (!$prior || empty($prior['plan_id'])) return false;
        return $prior['expired_at'] === null || (int)$prior['expired_at'] >= $at - self::STREAK_GAP;
    }

    /** Bonus for the n-th purchase of a run: the 3rd and the 6th, then again from the start. */
    public static function streakBonus(int $streak): int
    {
        if ($streak < 1) return 0;
        $step = ($streak - 1) % 6 + 1;
        if ($step === 3) return self::setting('loyalty_streak3_points');
        if ($step === 6) return self::setting('loyalty_streak6_points');
        return 0;
    }

    /**
     * The account's run as it stands: purchases in it (0 once it has lapsed),
     * how many more until the next bonus, and that bonus.
     */
    public static function streakStatus(User $user): array
    {
        $alive = self::continues(['plan_id' => $user->plan_id, 'expired_at' => $user->expired_at], time());
        $count = $alive ? (int)$user->loyalty_streak : 0;
        $step = $count % 6;
        $target = $step < 3 ? 3 : 6;
        $next = $count + ($target - $step);
        return ['count' => $count, 'remaining' => $target - $step, 'next_bonus' => self::streakBonus($next),
            'gap_days' => intdiv(self::STREAK_GAP, 86400)];
    }

    private static function ordinal(int $n): string
    {
        $words = [1 => 'اولین', 2 => 'دومین', 3 => 'سومین', 4 => 'چهارمین', 5 => 'پنجمین', 6 => 'ششمین',
            7 => 'هفتمین', 8 => 'هشتمین', 9 => 'نهمین', 10 => 'دهمین', 11 => 'یازدهمین', 12 => 'دوازدهمین'];
        return $words[$n] ?? ($n . 'ام');
    }

    /** The toman value of one point when it is spent; 0 when spending on codes and plans is off. */
    public static function pointToman(): int
    {
        return self::setting('loyalty_point_toman');
    }

    /** Points that pay $amount tomans in full, rounded up; null when points cannot pay. */
    public static function pointsToCover(int $amount): ?int
    {
        $unit = self::pointToman();
        if ($unit <= 0 || $amount <= 0) return null;
        return intdiv($amount + $unit - 1, $unit);
    }

    /** Why points cannot pay towards this order now, or null when they can. */
    public static function payProblem(Order $order, User $user): ?string
    {
        if (!self::enabled() || self::pointToman() <= 0) return 'پرداخت با امتیاز در حال حاضر فعال نیست.';
        if ((int)$order->status !== 0) return 'این سفارش دیگر در انتظار پرداخت نیست.';
        if ($order->period === 'deposit' || (int)$order->type === 9) return 'شارژ کیف پول با امتیاز ممکن نیست.';
        if ($order->is_gift) return 'خرید هدیه با امتیاز ممکن نیست.';
        if (ProductOrderService::isProduct($order) || !$order->plan_id) return 'این سفارش با امتیاز پرداخت نمی‌شود.';
        if ($user->is_staff) return 'حساب‌های کارمند با امتیاز خرید نمی‌کنند.';
        if ((int)$order->total_amount <= 0) return 'مبلغی برای پرداخت باقی نمانده است.';
        if (self::paymentStarted($order)) {
            return 'پرداخت این سفارش شروع شده است؛ برای استفاده از امتیاز، سفارش را لغو و دوباره ثبت کنید.';
        }
        if ((int)$user->loyalty_points <= 0) return 'امتیازی برای پرداخت ندارید.';
        return null;
    }

    /**
     * A gateway link or a card-to-card request was made for the amount as it
     * is. Changing the amount under it would make the payment and the order
     * disagree, so points go on (or come off) only before that.
     */
    public static function paymentStarted(Order $order): bool
    {
        return $order->payment_id !== null
            || DB::table('v2_card_payments')->where('trade_no', $order->trade_no)->exists();
    }

    /**
     * Pay what is left of a pending order with points: all of it when they are
     * enough, otherwise every point and the customer pays the rest. A second
     * tap returns the order as it is.
     *
     * @throws LoyaltyException with a message for the customer
     */
    public static function payOrder(int $userId, string $tradeNo): Order
    {
        return DB::transaction(function () use ($userId, $tradeNo) {
            // Order before account, as OrderService::cancel() locks them.
            $order = Order::where('user_id', $userId)->where('trade_no', $tradeNo)->lockForUpdate()->first();
            if (!$order) throw new LoyaltyException('سفارش یافت نشد.');
            $user = User::lockForUpdate()->find($userId);
            if (!$user || $user->banned) throw new LoyaltyException('حساب شما در دسترس نیست.');
            if ((int)$order->loyalty_points > 0 && (int)$order->status === 0) return $order;
            if ($problem = self::payProblem($order, $user)) throw new LoyaltyException($problem);
            $beforeTotal = (int)$order->total_amount;
            $points = min((int)$user->loyalty_points, self::pointsToCover($beforeTotal));
            $amount = min($beforeTotal, $points * self::pointToman());
            $order->loyalty_points = $points;
            $order->loyalty_amount = $amount;
            $order->total_amount = $beforeTotal - $amount;
            if ((int)$order->commission_balance > 0 && $beforeTotal > 0) {
                $order->commission_balance = $order->total_amount <= 0
                    ? 0
                    : (int)round((int)$order->commission_balance * ($order->total_amount / $beforeTotal));
            }
            $order->saveOrFail();
            $balance = (int)$user->loyalty_points - $points;
            DB::table('v2_user')->where('id', $user->id)->update(['loyalty_points' => $balance]);
            self::log((int)$user->id, -$points, $balance, 'pay', (string)$order->trade_no);
            return $order;
        });
    }

    /**
     * Take the points off a pending order again, before its payment starts.
     *
     * @throws LoyaltyException with a message for the customer
     */
    public static function unpayOrder(int $userId, string $tradeNo): Order
    {
        return DB::transaction(function () use ($userId, $tradeNo) {
            $order = Order::where('user_id', $userId)->where('trade_no', $tradeNo)->lockForUpdate()->first();
            if (!$order) throw new LoyaltyException('سفارش یافت نشد.');
            if ((int)$order->loyalty_points <= 0) return $order;
            if ((int)$order->status !== 0) throw new LoyaltyException('این سفارش دیگر در انتظار پرداخت نیست.');
            if (self::paymentStarted($order)) {
                throw new LoyaltyException('پرداخت این سفارش شروع شده است؛ برای برگرداندن امتیاز، سفارش را لغو کنید.');
            }
            $user = User::lockForUpdate()->find($userId);
            if (!$user) throw new LoyaltyException('حساب شما در دسترس نیست.');
            $points = (int)$order->loyalty_points;
            $order->total_amount = (int)$order->total_amount + (int)$order->loyalty_amount;
            $order->loyalty_points = 0;
            $order->loyalty_amount = 0;
            if ($order->invite_user_id) {
                $order->commission_balance = 0;
                (new OrderService($order))->setInvite($user);
            }
            $order->saveOrFail();
            $balance = (int)$user->loyalty_points + $points;
            DB::table('v2_user')->where('id', $user->id)->update(['loyalty_points' => $balance]);
            self::log((int)$user->id, $points, $balance, 'unpay', (string)$order->trade_no);
            return $order;
        });
    }

    /**
     * A cancelled order gives its points back. cancel() holds the order lock
     * and moves 0 -> 2 only once, so this runs once per order. The order keeps
     * its loyalty_points, which tells a late payment to go to the wallet.
     */
    public static function restoreCancelledPoints(Order $order): void
    {
        $points = (int)$order->loyalty_points;
        if ($points <= 0 || !self::ready()) return;
        $user = User::lockForUpdate()->find($order->user_id);
        if (!$user) return;
        $balance = (int)$user->loyalty_points + $points;
        DB::table('v2_user')->where('id', $user->id)->update(['loyalty_points' => $balance]);
        self::log((int)$user->id, $points, $balance, 'refund', (string)$order->trade_no);
    }

    /** Points one pack costs, or null when that pack is not on offer. */
    public static function cost(string $type, int $size): ?int
    {
        if (!in_array($size, self::PACKS[$type] ?? [], true)) return null;
        switch ($type) {
            case 'gb':
                $unit = self::setting('loyalty_gb_points');
                return $unit > 0 ? $unit * $size : null;
            case 'day':
                $unit = self::setting('loyalty_day_points');
                return $unit > 0 ? $unit * $size : null;
            case 'coupon':
                return self::pointToman() > 0 ? $size : null;
        }
        return null;
    }

    /** Every pack on offer now, with its cost (and the code's value in tomans for coupons). */
    public static function rewards(): array
    {
        $list = [];
        foreach (self::PACKS as $type => $sizes) {
            foreach ($sizes as $size) {
                $cost = self::cost($type, $size);
                if ($cost === null) continue;
                $item = ['type' => $type, 'size' => $size, 'cost' => $cost];
                if ($type === 'coupon') $item['value'] = $size * self::pointToman();
                $list[] = $item;
            }
        }
        return $list;
    }

    public static function hasActivePlan(User $user): bool
    {
        return $user->plan_id && ($user->expired_at === null || (int)$user->expired_at > time());
    }

    /** How many rewards this account took in the last 24 hours. */
    public static function redeemedToday(int $userId): int
    {
        return LoyaltyLog::where('user_id', $userId)
            ->whereIn('type', array_keys(self::PACKS))
            ->where('created_at', '>', time() - 86400)
            ->count();
    }

    /**
     * Spend points on one pack. Returns what was given.
     *
     * @throws LoyaltyException with a message for the customer
     */
    public static function redeem(int $userId, string $type, int $size): array
    {
        if (!self::enabled()) throw new LoyaltyException('امتیاز وفاداری در حال حاضر فعال نیست.');
        $cost = self::cost($type, $size);
        if ($cost === null) throw new LoyaltyException('این جایزه در حال حاضر ارائه نمی‌شود.');

        return DB::transaction(function () use ($userId, $type, $size, $cost) {
            $user = User::lockForUpdate()->find($userId);
            if (!$user || $user->banned) throw new LoyaltyException('حساب شما در دسترس نیست.');
            $limit = self::setting('loyalty_daily_limit');
            if ($limit > 0 && self::redeemedToday((int)$user->id) >= $limit) {
                throw new LoyaltyException("در ۲۴ ساعت گذشته {$limit} بار امتیاز خرج کرده‌اید؛ کمی بعد دوباره امتحان کنید.");
            }
            $points = (int)$user->loyalty_points;
            if ($points < $cost) {
                throw new LoyaltyException('امتیاز کافی نیست: این جایزه ' . number_format($cost)
                    . ' امتیاز می‌خواهد و شما ' . number_format($points) . ' امتیاز دارید.');
            }
            $now = time();
            $result = ['type' => $type, 'size' => $size, 'cost' => $cost];
            switch ($type) {
                case 'gb':
                    if (!self::hasActivePlan($user)) {
                        throw new LoyaltyException('برای گرفتن حجم اضافه باید اشتراک فعال داشته باشید.');
                    }
                    $user->transfer_enable = (int)$user->transfer_enable + $size * self::GB;
                    $detail = $size . ' GB';
                    break;
                case 'day':
                    if (!self::hasActivePlan($user) || $user->expired_at === null) {
                        throw new LoyaltyException('برای افزودن روز باید اشتراک زمان‌دارِ فعال داشته باشید.');
                    }
                    $user->expired_at = (int)$user->expired_at + $size * 86400;
                    $detail = $size . ' days';
                    break;
                default: // coupon
                    $coupon = self::issueCoupon($user, $size * self::pointToman(), $now);
                    $result['code'] = $coupon->code;
                    $result['value'] = (int)$coupon->value;
                    $result['ends_at'] = (int)$coupon->ended_at;
                    $detail = $coupon->code;
            }
            $user->loyalty_points = $points - $cost;
            if (!$user->save()) throw new \RuntimeException('loyalty: account not saved');
            if ($type === 'day') {
                // As a renewal does: a paid add-on rides to the plan's new end.
                AddonBillingService::syncGrantExpiry((int)$user->id, $user->expired_at);
            }
            self::log((int)$user->id, -$cost, (int)$user->loyalty_points, $type, $detail, null, $now);
            return $result + [
                'balance' => (int)$user->loyalty_points,
                'transfer_enable' => (int)$user->transfer_enable,
                'expired_at' => $user->expired_at === null ? null : (int)$user->expired_at,
            ];
        });
    }

    /** An admin's correction, recorded like any other change. Returns the new balance. */
    public static function adjust(int $userId, int $points, string $note): int
    {
        if (!self::ready()) throw new LoyaltyException('جدول امتیاز هنوز ساخته نشده است؛ ابتدا به‌روزرسانی پایگاه داده را اجرا کنید.');
        if ($points === 0) throw new LoyaltyException('مقدار تغییر نمی‌تواند صفر باشد.');
        return DB::transaction(function () use ($userId, $points, $note) {
            $user = User::lockForUpdate()->find($userId);
            if (!$user) throw new LoyaltyException('کاربر یافت نشد.');
            $balance = (int)$user->loyalty_points + $points;
            DB::table('v2_user')->where('id', $user->id)->update(['loyalty_points' => $balance]);
            self::log((int)$user->id, $points, $balance, 'admin', mb_substr($note, 0, 255));
            return $balance;
        });
    }

    /** One page of an account's history, newest first. */
    public static function history(int $userId, int $page = 1, int $perPage = self::HISTORY_PER_PAGE): array
    {
        $query = LoyaltyLog::where('user_id', $userId);
        $total = (clone $query)->count();
        $pages = max(1, (int)ceil($total / $perPage));
        $page = max(1, min($page, $pages));
        $rows = $query->orderByDesc('id')->skip(($page - 1) * $perPage)->take($perPage)
            ->get(['id', 'points', 'balance', 'type', 'detail', 'created_at']);
        return ['data' => $rows->toArray(), 'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    /** Whether a coupon is a personal one (a loyalty reward), usable only by its owner. */
    public static function isPersonalCoupon(?Coupon $coupon): bool
    {
        return $coupon !== null && !empty($coupon->owner_user_id);
    }

    /**
     * A cancelled order gives its personal coupon back. cancel() holds the
     * order lock and moves 0 -> 2 only once, so this runs once per use.
     */
    public static function restoreCancelledCoupon(Order $order): void
    {
        if (!$order->coupon_id || !self::ready()) return;
        $coupon = Coupon::lockForUpdate()->find($order->coupon_id);
        if (self::isPersonalCoupon($coupon) && (int)$coupon->limit_use === 0) {
            $coupon->limit_use = 1;
            $coupon->saveOrFail();
        }
    }

    private static function issueCoupon(User $user, int $value, int $now): Coupon
    {
        do {
            $code = 'LP';
            for ($i = 0; $i < 8; $i++) $code .= self::CODE_ALPHABET[random_int(0, strlen(self::CODE_ALPHABET) - 1)];
        } while (Coupon::where('code', $code)->exists());
        return Coupon::create([
            'code' => $code,
            'name' => 'امتیاز وفاداری',
            'type' => 1,
            'value' => $value,
            'show' => 1,
            'limit_use' => 1,
            'limit_use_with_user' => 1,
            'owner_user_id' => $user->id,
            'started_at' => $now,
            'ended_at' => $now + self::COUPON_DAYS * 86400,
        ]);
    }

    /** One row of the account's history. Call it under the account's row lock, with the balance just written. */
    public static function log(int $userId, int $points, int $balance, string $type, ?string $detail, ?int $orderId = null, ?int $at = null): void
    {
        LoyaltyLog::create([
            'user_id' => $userId,
            'points' => $points,
            'balance' => $balance,
            'type' => $type,
            'order_id' => $orderId,
            'detail' => $detail,
            'created_at' => $at ?? time(),
        ]);
    }

    /**
     * Tell the account's Telegram chat what changed, once the transaction
     * commits. $delay (seconds) spreads a mass notice under Telegram's rate limit.
     */
    public static function notify(User $user, array $lines, int $balance, int $delay = 0): void
    {
        if (!$user->telegram_id || (string)config('v2board.telegram_bot_token', '') === '') return;
        $text = implode("\n", $lines) . "\nموجودی امتیاز شما: " . number_format($balance)
            . "\n\nاز دکمه «⭐ امتیاز من» در ربات می‌توانید امتیاز را به حجم، روز یا کد تخفیف تبدیل کنید یا با آن اشتراک بخرید.";
        $chatId = (int)$user->telegram_id;
        $send = function () use ($chatId, $text, $delay) {
            try {
                // One statement: the job is queued when this temporary goes
                // away, so a queue failure is still caught here.
                SendTelegramJob::dispatch($chatId, $text)->delay($delay > 0 ? $delay : null);
            } catch (\Throwable $e) {
                Log::warning('Loyalty notice not queued', ['exception' => get_class($e)]);
            }
        };
        DB::transactionLevel() > 0 ? DB::afterCommit($send) : $send();
    }
}
