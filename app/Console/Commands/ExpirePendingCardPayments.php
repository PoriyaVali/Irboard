<?php

namespace App\Console\Commands;

use App\Models\CardPayment;
use App\Models\Order;
use App\Services\OrderService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;

class ExpirePendingCardPayments extends Command
{
    protected $signature = 'card:expire-pending {--debug}';
    protected $description = 'Expire pending card-to-card payments past their deadline';

    public function handle()
    {
        $debug = $this->option('debug');
        $now = time();

        $rows = self::due()
            ->with('order')
            ->limit(2000)
            ->get();

        $expired = 0; $fixedPaid = 0; $cancelledOrders = 0;

        foreach ($rows as $c) {
            $order = $c->order;

            // سفارش از طریق درگاه دیگر پرداخت شده → رکورد کارت بلااستفاده را لغو کن (بدون تورم آمار کارت‌به‌کارت)
            if ($order && in_array((int)$order->status, [1, 3, 4], true)) {
                $updated = CardPayment::where('id', $c->id)
                    ->where('status', CardPayment::STATUS_PENDING)
                    ->update([
                        'status' => CardPayment::STATUS_CANCELLED,
                        'updated_at' => $now,
                    ]);
                if ($updated) {
                    $fixedPaid++;
                }
                continue;
            }

            // Atomic transition: skip if the user claimed or an admin settled it meanwhile.
            $updated = CardPayment::where('id', $c->id)
                ->where('status', CardPayment::STATUS_PENDING)
                ->update([
                    'status' => CardPayment::STATUS_EXPIRED,
                    'updated_at' => $now,
                ]);
            if (!$updated) {
                continue;
            }
            $expired++;

            // اگه سفارش هنوز بازه، کنسلش کن
            // Through OrderService, which gives back the wallet part of the
            // order; the bare status write here kept it.
            if ($order && (int)$order->status === 0 && (new OrderService($order))->cancel()) {
                $cancelledOrders++;
            }
        }

        $msg = "card:expire-pending → expired={$expired}, cancelledOrders={$cancelledOrders}, fixedPaid={$fixedPaid}, total=" . $rows->count();
        if ($debug) $this->info($msg);
        Log::channel('payment')->info($msg);

        return 0;
    }

    /** Pending payments past their deadline. */
    public static function due(): Builder
    {
        return CardPayment::where('status', CardPayment::STATUS_PENDING)->where('expires_at', '<', time());
    }
}
