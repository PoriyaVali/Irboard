<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Models\User;
use App\Services\LoyaltyHistoryService;
use App\Services\LoyaltyService;
use Illuminate\Console\Command;

/**
 * Give every account the points of its purchases from before loyalty points,
 * and the back-to-back bonus they would have earned. Without --apply it only
 * reports what it would credit. Safe to run again: what was credited once is
 * not credited twice.
 */
class LoyaltyBackfill extends Command
{
    protected $signature = 'loyalty:backfill
        {--apply : credit the points (without it, only report)}
        {--no-notify : do not send the Telegram notice}
        {--user= : only this account id}
        {--per-second=20 : Telegram notices queued per second}';

    protected $description = 'امتیاز وفاداری خریدهای قبلی کاربران (پیش‌فرض: فقط گزارش)';

    public function handle(): int
    {
        if (!LoyaltyService::ready()) {
            $this->error('جدول‌های امتیاز وفاداری هنوز ساخته نشده‌اند؛ ابتدا php artisan v2board:update را اجرا کنید.');
            return 1;
        }
        $apply = (bool)$this->option('apply');
        if ($apply && !LoyaltyService::enabled()) {
            $this->error('امتیاز وفاداری در تنظیمات خاموش است؛ ابتدا آن را روشن کنید، بعد دوباره اجرا کنید.');
            return 1;
        }
        $notify = !$this->option('no-notify') && (string)config('v2board.telegram_bot_token', '') !== '';
        $perSecond = max(1, (int)$this->option('per-second'));
        LoyaltyHistoryService::flush();

        $users = User::query()->whereIn('id', Order::query()->select('user_id')->whereIn('status', [3, 4]));
        if ($this->option('user') !== null) $users->whereKey((int)$this->option('user'));

        $sum = ['accounts' => 0, 'orders' => 0, 'points' => 0, 'bonuses' => 0, 'bonus' => 0, 'skipped' => 0, 'notices' => 0];
        $top = [];
        $users->orderBy('id')->chunkById(500, function ($chunk) use ($apply, $notify, $perSecond, &$sum, &$top) {
            foreach ($chunk as $user) {
                if ($apply) {
                    $plan = LoyaltyHistoryService::apply((int)$user->id, $notify, intdiv($sum['notices'], $perSecond));
                    if ($plan['notified']) $sum['notices']++;
                    if (!$plan['rows'] && $plan['total'] <= 0 && ($plan['orders'] || $plan['bonuses'])) {
                        $sum['skipped']++;
                        continue;
                    }
                } else {
                    $plan = LoyaltyHistoryService::plan($user);
                    if ($plan['rows'] && $plan['total'] <= 0) {
                        $sum['skipped']++;
                        continue;
                    }
                    if ($plan['rows'] && $notify && $user->telegram_id && !$user->banned) $sum['notices']++;
                }
                if (!$plan['rows']) continue;
                $sum['accounts']++;
                foreach (['orders', 'points', 'bonuses', 'bonus'] as $key) $sum[$key] += $plan[$key];
                $top[] = [(int)$user->id, (string)$user->email, $plan['orders'], $plan['points'], $plan['bonus'], $plan['total']];
            }
        });

        $this->report($sum, $top, $apply);
        return 0;
    }

    private function report(array $sum, array $top, bool $apply): void
    {
        $total = $sum['points'] + $sum['bonus'];
        $this->line($apply ? 'امتیاز خریدهای قبلی ثبت شد.' : 'گزارش (چیزی ثبت نشد):');
        $this->line('کاربران: ' . number_format($sum['accounts']));
        $this->line('خریدها: ' . number_format($sum['orders']) . ' - امتیاز: ' . number_format($sum['points']));
        $this->line('جایزه‌های خرید پشت‌سرهم: ' . number_format($sum['bonuses']) . ' - امتیاز: ' . number_format($sum['bonus']));
        $line = 'جمع امتیاز: ' . number_format($total);
        if (LoyaltyService::pointToman() > 0) {
            $line .= ' (ارزش خرج‌کردن: ' . number_format($total * LoyaltyService::pointToman()) . ' تومان)';
        }
        $this->line($line);
        if ($sum['skipped']) {
            $this->line('کنار گذاشته شد (جمع سابقه منفی یا صفر، به‌خاطر برگشت مبلغ به کیف پول): ' . number_format($sum['skipped']));
        }
        $this->line(($apply ? 'پیام تلگرام در صف: ' : 'پیام تلگرام: ') . number_format($sum['notices']));
        if ($top) {
            usort($top, fn ($a, $b) => $b[5] <=> $a[5] ?: $a[0] <=> $b[0]);
            $rows = array_map(fn ($row) => [$row[0], $row[1], number_format($row[2]), number_format($row[3]), number_format($row[4]), number_format($row[5])],
                array_slice($top, 0, 10));
            $this->table(['id', 'email', 'خرید', 'امتیاز خرید', 'جایزه', 'جمع'], $rows);
        }
        if (!$apply && $sum['accounts']) {
            $this->line('برای ثبت: php artisan loyalty:backfill --apply');
        }
    }
}
