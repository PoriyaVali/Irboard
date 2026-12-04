<?php

namespace App\Console\Commands;

use App\Services\PaymentProxy;
use App\Services\TelegramService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Asks the payment proxy, every few minutes, whether each way in works - so a
 * broken proxy is a Telegram message to the admins within minutes, not months of
 * payments quietly going wrong. Messages only when the state changes, and every
 * few hours while it stays broken.
 */
class PaymentProxyCheck extends Command
{
    protected $signature = 'payment:proxy-check';
    protected $description = 'Check the payment proxy on the Iran server and tell the admins when that changes';

    private const STATE_CACHE = 'payment_proxy_alert_state';
    private const ALERT_AT_CACHE = 'payment_proxy_alert_at';
    private const REMIND_AFTER = 3 * 3600;

    public function handle(): int
    {
        $proxy = PaymentProxy::fromSettings();
        $report = ($proxy ? $proxy->check() : ['state' => 'off', 'routes' => []]) + ['checked_at' => time()];
        Cache::forever(PaymentProxy::HEALTH_CACHE, $report);

        $before = Cache::get(self::STATE_CACHE);
        $broken = in_array($report['state'], ['degraded', 'down'], true);
        $changed = $before !== $report['state'];
        $remind = $broken && time() - (int) Cache::get(self::ALERT_AT_CACHE, 0) >= self::REMIND_AFTER;
        // The first check ever stays quiet unless something is wrong.
        if (($changed && ($before !== null || $broken)) || $remind) {
            (new TelegramService())->sendMessageWithAdmin(PaymentProxy::describe($report));
            Cache::forever(self::ALERT_AT_CACHE, time());
        }
        Cache::forever(self::STATE_CACHE, $report['state']);

        if ($broken) {
            Log::channel('payment')->warning('Payment proxy check', $report);
        }
        $this->line(PaymentProxy::describe($report));
        return self::SUCCESS;
    }
}
