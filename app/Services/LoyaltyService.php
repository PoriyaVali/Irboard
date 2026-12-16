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
 * Loyalty points: earned on paid orders, spent on extra traffic, extra days or
 * a personal discount code.
 *
 * Points follow the money. An order is worth what it took from the customer
 * (gateway and wallet) less what it handed back to the wallet, so a plan
 * change that refunds part of an earlier purchase takes those points back,
 * and a wallet top-up earns nothing until the wallet is spent (otherwise the
 * same toman would earn twice). When points already spent are taken back the
 * balance goes below zero, and nothing can be spent until it is positive.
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
        'loyalty_gb_points' => 100,
        'loyalty_day_points' => 150,
        'loyalty_coupon_toman' => 40,
        'loyalty_daily_limit' => 3,
    ];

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
        return max(0, (int)config('v2board.' . $key, self::DEFAULTS[$key]));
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
            || !Schema::hasColumn('v2_coupon', 'owner_user_id')) {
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

    /** After OrderService::open(). Never fails the opening: a problem here is only logged. */
    public static function afterOpen(int $orderId): void
    {
        try {
            self::awardForOrder($orderId);
        } catch (\Throwable $e) {
            Log::warning('Loyalty points not awarded', ['order_id' => $orderId, 'exception' => get_class($e)]);
        }
    }

    /** Award (or take back) the points of one opened order, once. Returns the change. */
    public static function awardForOrder(int $orderId): int
    {
        if (!self::enabled()) return 0;
        $done = DB::transaction(function () use ($orderId) {
            $order = Order::find($orderId);
            if (!$order || (int)$order->status !== 3) return null;
            $points = self::pointsFor($order);
            if ($points === 0) return null;
            $user = User::lockForUpdate()->find($order->user_id);
            if (!$user) return null;
            // Under the account lock a second worker waits here. A locking read,
            // so it sees the row the first one committed meanwhile: a plain read
            // would use this transaction's snapshot, taken at the order read
            // above, and run into the unique key instead.
            if (LoyaltyLog::where('order_id', $order->id)->lockForUpdate()->exists()) return null;
            $balance = (int)$user->loyalty_points + $points;
            DB::table('v2_user')->where('id', $user->id)->update(['loyalty_points' => $balance]);
            self::log((int)$user->id, $points, $balance, 'order', (string)$order->trade_no, (int)$order->id);
            return [$user, $points, $balance];
        });
        if (!$done) return 0;
        [$user, $points, $balance] = $done;
        self::notify($user, $points, $balance);
        return $points;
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
                return self::setting('loyalty_coupon_toman') > 0 ? $size : null;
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
                if ($type === 'coupon') $item['value'] = $size * self::setting('loyalty_coupon_toman');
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
                    $coupon = self::issueCoupon($user, $size * self::setting('loyalty_coupon_toman'), $now);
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

    private static function log(int $userId, int $points, int $balance, string $type, ?string $detail, ?int $orderId = null, ?int $at = null): void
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

    private static function notify(User $user, int $points, int $balance): void
    {
        if (!$user->telegram_id || (string)config('v2board.telegram_bot_token', '') === '') return;
        $n = number_format(abs($points));
        $b = number_format($balance);
        $text = $points > 0
            ? "🎁 {$n} امتیاز وفاداری گرفتید.\nموجودی امتیاز شما: {$b}\n\nاز دکمه «⭐ امتیاز من» در ربات می‌توانید امتیاز را به حجم، روز یا کد تخفیف تبدیل کنید."
            : "ℹ️ چون بخشی از مبلغ یک سفارش به کیف پول شما برگشت، {$n} امتیاز وفاداری کم شد.\nموجودی امتیاز شما: {$b}";
        $chatId = (int)$user->telegram_id;
        $send = function () use ($chatId, $text) {
            try {
                SendTelegramJob::dispatch($chatId, $text);
            } catch (\Throwable $e) {
                Log::warning('Loyalty notice not queued', ['exception' => get_class($e)]);
            }
        };
        DB::transactionLevel() > 0 ? DB::afterCommit($send) : $send();
    }
}
