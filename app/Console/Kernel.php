<?php

namespace App\Console;

use App\Console\Commands\ActivateReservedPlans;
use App\Console\Commands\CheckOrder;
use App\Console\Commands\CheckTicket;
use App\Console\Commands\ExpirePendingCardPayments;
use App\Console\Commands\FixLogsPermissionsCommand;
use App\Console\Commands\SendScheduledBackup;
use App\Node\TrafficLedger;
use App\Services\Agent\Agent;
use App\Services\Agent\LocalModel;
use App\Utils\CacheKey;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Facades\Cache;

class Kernel extends ConsoleKernel
{
    protected function schedule(Schedule $schedule)
    {
        Cache::put(CacheKey::get('SCHEDULE_LAST_CHECK_AT', null), time());

        // withoutOverlapping() always gets the minutes after which a run counts
        // as dead. Without them that is a day: a reboot or a kill in the middle
        // of a run, and no traffic was written, or no paid order opened, until
        // the next day.

        // V2Board Core
        $schedule->command('traffic:update')->everyMinute()->withoutOverlapping(10)->when(self::needed([TrafficLedger::class, 'hasTraffic']));
        $schedule->command('v2board:statistics')->dailyAt('0:10');
        $schedule->command('check:order')->everyMinute()->withoutOverlapping(10)->when(self::needed(function () { return CheckOrder::due()->exists(); }));
        $schedule->command('check:commission')->everyFifteenMinutes();
        $schedule->command('check:ticket')->everyMinute()->withoutOverlapping(10)->when(self::needed(function () { return CheckTicket::due()->exists(); }));
        $schedule->command('reset:traffic')->daily();
        $schedule->command('reset:log')->daily();
        $schedule->command('send:remindMail')->dailyAt('11:30')->withoutOverlapping(120);
        $schedule->command('horizon:snapshot')->everyFiveMinutes();
        $schedule->command('reserved:activate')->everyMinute()->withoutOverlapping(10)->when(self::needed(function () { return ActivateReservedPlans::due()->exists(); }));

        // System Maintenance
        $schedule->command('system:fix-logs-permissions')->everyMinute()->when(self::needed(function () { return FixLogsPermissionsCommand::needsFixing(base_path('storage/logs')); }));
        $schedule->command('system:heartbeat')->everyFiveMinutes();
        // Samples the live per-user device count into v2_stat_user_device.
        // Five minutes is 288 samples a day: fine enough that a peak is not
        // missed, coarse enough that the table stays one row per user per
        // day. withoutOverlapping because a slow run must not stack.
        $schedule->command('stat:devices')->everyFiveMinutes()->withoutOverlapping(10);
        // Renders the snapshot the Iranian relay serves when the tunnel out of
        // Iran is down. Hourly because the things it holds - the subscription
        // token, the node list, the plan and its expiry - change slowly, and a
        // full build measures 70 seconds. In the background so it never
        // sits in front of traffic:update, and withoutOverlapping so a slow
        // build cannot stack on itself.
        $schedule->command('mirror:build')->hourly()->withoutOverlapping(30)->runInBackground();

        // Auto Renewal
        $schedule->command('check:renewal')->everyTenMinutes()->withoutOverlapping(8)->runInBackground();
        $schedule->command('renewal:health-check')->everyThreeHours();
        $schedule->command('renewal:daily-report')->dailyAt('10:00');

        // Payment Recovery
        $schedule->command('payment:check-pending --refund-after=30 --check-interval=5 --expire-after=30 --max-inquiry-fails=3 --hours=6')->everyFiveMinutes()->withoutOverlapping(10)->runInBackground();
        $schedule->command('payment:check-pending --check-cancelled --refund-after=0 --max-inquiry-fails=5 --hours=48')->hourly()->withoutOverlapping(55)->runInBackground();
        $schedule->command('payment:audit --hours=72')->dailyAt('09:00');
        $schedule->command('payment:expire-old-tracks')->dailyAt('02:00');
        $schedule->command('payment:cleanup-tracks --hours=48')->dailyAt('03:00')->withoutOverlapping(120)->runInBackground();
        $schedule->command('payment:health-check')->everyTenMinutes();
        // Ways in to the payment proxy (Iran) and its key; admins hear on Telegram when that changes.
        $schedule->command('payment:proxy-check')->everyFiveMinutes()->withoutOverlapping(5)->runInBackground();
        $schedule->command('card:expire-pending')->everyMinute()->withoutOverlapping(10)->when(self::needed(function () { return ExpirePendingCardPayments::due()->exists(); }));
        $schedule->command('backup:scheduled')->everyMinute()->withoutOverlapping(120)->runInBackground()->when(self::needed([SendScheduledBackup::class, 'isDue']));

        // Price Sync
        // Every fifteen minutes rather than hourly. It costs almost nothing when
        // nothing moved - the command skips any plan whose last_exchange_rate
        // already matches - and hourly meant a plan could carry yesterday's
        // dollar for an hour after the rate had been corrected.
        $schedule->command('plan:sync-prices')->everyFifteenMinutes()->withoutOverlapping(14)->runInBackground();
        // Tells the admins on Telegram when that rate stops updating - a frozen
        // feed once went a day unnoticed. Sends only on a change of state (and
        // every six hours while it lasts), so running often costs nothing.
        $schedule->command('exchange:watch')->everyFifteenMinutes()->withoutOverlapping(14);

        // The agents that fetch songs and apps. Asked every minute and started
        // only when there is something to do; the command itself sees to it
        // that a second one does not run beside a long download.
        // Downloads have a separate lock so normal discovery can continue throughout installation.
        $schedule->command('agent:run --model')->everyMinute()->when(self::needed([LocalModel::class, 'pending']))->runInBackground();
        $schedule->command('agent:run')->everyMinute()->when(self::needed([Agent::class, 'due']))->runInBackground();

        // Uploads nobody finished, files no song uses, old day counts.
        $schedule->command('music:clean')->dailyAt('04:20')->withoutOverlapping(120);
    }

    /**
     * Whether a command has something to do. Starting one loads PHP and
     * Laravel anew, 170 ms of CPU and 55 MB, and most of the eight started
     * every minute found nothing. The question costs a query here, where
     * Laravel is running already. When it cannot be answered the command
     * starts, and reports what is wrong as it always did.
     */
    private static function needed(callable $question): \Closure
    {
        return static function () use ($question): bool {
            try {
                return (bool)$question();
            } catch (\Throwable $e) {
                return true;
            }
        };
    }

    protected function commands()
    {
        $this->load(__DIR__ . '/Commands');
        require base_path('routes/console.php');
    }
}