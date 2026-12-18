<?php

namespace App\Console\Commands;

use App\Models\CommissionLog;
use Illuminate\Console\Command;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class CheckCommission extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'check:commission';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Settle affiliate commissions';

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
        $this->autoCheck();
        $this->autoPayCommission();
    }

    public function autoCheck()
    {
        if ((int)config('v2board.commission_auto_check_enable', 1)) {
            $cutoff = strtotime('-3 day', time());
            Order::where('commission_status', 0)
                ->where('invite_user_id', '!=', NULL)
                ->where('status', 3)
                ->where('updated_at', '<=', $cutoff)
                ->update([
                    'commission_status' => 1
                ]);

            // Status 4 covers both opened orders offset by a plan change AND
            // cancelled orders whose late payment went to the wallet. Only the
            // offset ones were fulfilled and should pay referral commission.
            $status4 = Order::where('commission_status', 0)
                ->where('invite_user_id', '!=', NULL)
                ->where('status', 4)
                ->where('updated_at', '<=', $cutoff)
                ->get(['id', 'user_id']);
            if ($status4->isNotEmpty()) {
                $offsetIds = [];
                $userIds = $status4->pluck('user_id')->unique()->all();
                foreach (Order::whereIn('user_id', $userIds)->whereIn('status', [3, 4])->whereNotNull('surplus_order_ids')->pluck('surplus_order_ids') as $list) {
                    if (is_array($list)) {
                        foreach ($list as $id) {
                            $offsetIds[(int)$id] = true;
                        }
                    }
                }
                $eligible = $status4->pluck('id')->filter(fn ($id) => isset($offsetIds[(int)$id]))->all();
                if (!empty($eligible)) {
                    Order::whereIn('id', $eligible)->where('commission_status', 0)->update(['commission_status' => 1]);
                }
            }
        }
    }

    public function autoPayCommission()
    {
        $orders = Order::where('commission_status', 1)
            ->where('invite_user_id', '!=', NULL)
            ->get();
        foreach ($orders as $order) {
            DB::beginTransaction();
            // Re-read the order under a lock: the list above is unlocked and
            // this job has no overlap guard, so two runs could both pay the
            // same order's commission.
            $order = Order::lockForUpdate()->find($order->id);
            if (!$order || (int)$order->commission_status !== 1) {
                DB::rollBack();
                continue;
            }
            if (!$this->payHandle($order->invite_user_id, $order)) {
                DB::rollBack();
                continue;
            }
            $order->commission_status = 2;
            if (!$order->save()) {
                DB::rollBack();
                continue;
            }
            DB::commit();
        }
    }

    public function payHandle($inviteUserId, Order $order)
    {
        $level = 3;
        if ((int)config('v2board.commission_distribution_enable', 0)) {
            $commissionShareLevels = [
                0 => (int)config('v2board.commission_distribution_l1'),
                1 => (int)config('v2board.commission_distribution_l2'),
                2 => (int)config('v2board.commission_distribution_l3')
            ];
        } else {
            $commissionShareLevels = [
                0 => 100
            ];
        }
        for ($l = 0; $l < $level; $l++) {
            // Locked: this adds to the inviter's balance and writes the row back,
            // and an unlocked read lost any change made to it meanwhile.
            $inviter = User::lockForUpdate()->find($inviteUserId);
            if (!$inviter) continue;
            if (!isset($commissionShareLevels[$l])) continue;
            $commissionBalance = $order->commission_balance * ($commissionShareLevels[$l] / 100);
            if (!$commissionBalance) continue;
            if ((int)config('v2board.withdraw_close_enable', 0)) {
                $inviter->balance = $inviter->balance + $commissionBalance;
            } else {
                $inviter->commission_balance = $inviter->commission_balance + $commissionBalance;
            }
            if (!$inviter->save()) {
                DB::rollBack();
                return false;
            }
            if (!CommissionLog::create([
                'invite_user_id' => $inviteUserId,
                'user_id' => $order->user_id,
                'trade_no' => $order->trade_no,
                'order_amount' => $order->total_amount,
                'get_amount' => $commissionBalance
            ])) {
                DB::rollBack();
                return false;
            }
            $inviteUserId = $inviter->invite_user_id;
            // update order actual commission balance
            $order->actual_commission_balance = $order->actual_commission_balance + $commissionBalance;
        }
        return true;
    }

}
