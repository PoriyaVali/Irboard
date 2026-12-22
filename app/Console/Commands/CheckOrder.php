<?php

namespace App\Console\Commands;

use App\Jobs\OrderHandleJob;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use App\Models\Order;

class CheckOrder extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'check:order';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Check and finalise pending orders';

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Execute the console command.
     *
     * @return mixed
     */
    public function handle()
    {
        $tradeNos = self::due()
            ->orderBy('created_at', 'ASC')
            ->toBase()
            ->pluck('trade_no');
        foreach ($tradeNos as $tradeNo) {
            OrderHandleJob::dispatch($tradeNo);
        }
    }

    /**
     * Only the orders the job acts on: a paid one waiting to be opened, and an
     * unpaid one old enough to be cancelled. Every unpaid order used to get a
     * job each minute, which loaded it and left it alone until it was two
     * hours old - a few hundred jobs a minute on a busy panel, and a scan of
     * the whole order table to find them. The job still checks both conditions
     * itself.
     */
    public static function due(): Builder
    {
        $cancelBefore = time() - OrderHandleJob::CANCEL_UNPAID_AFTER;
        return Order::where(function ($query) use ($cancelBefore) {
            $query->where('status', 1)
                ->orWhere(function ($unpaid) use ($cancelBefore) {
                    $unpaid->where('status', 0)->where('created_at', '<=', $cancelBefore);
                });
        });
    }
}
