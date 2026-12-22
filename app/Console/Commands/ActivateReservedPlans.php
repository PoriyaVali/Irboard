<?php
namespace App\Console\Commands;

use App\Models\ReservedPlan;
use App\Models\Plan;
use App\Models\User;
use App\Services\OrderService;
use App\Services\CustomPlanService;
use App\Services\GiftOrderService;
use App\Models\Order;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ActivateReservedPlans extends Command
{
    private const LITTLE_LEFT = 104857600;
    private const HOUR = 3600;

    protected $signature = 'reserved:activate';
    protected $description = 'فعال‌سازی بسته‌های رزرو شده';

    public function handle()
    {
        $users = self::due()->get();

        foreach ($users as $user) {
            if (!$this->needsActivation($user)) continue;

            $reserved = ReservedPlan::where('user_id', $user->id)
                ->where('status', 0)
                ->orderBy('created_at', 'asc')
                ->first();

            if (!$reserved) continue;

            $order = Order::find($reserved->order_id);
            if (!$order) continue;

            try {
                DB::beginTransaction();

                // Re-read both rows under a lock and decide again. The user was
                // loaded with the whole batch, and saving it back could undo a
                // purchase or a renewal made in between; the reserved row could
                // have been activated or cancelled meanwhile.
                $user = User::lockForUpdate()->find($user->id);
                $reserved = ReservedPlan::lockForUpdate()->find($reserved->id);
                if (!$user || !$reserved || (int)$reserved->status !== 0 || !$this->needsActivation($user)) {
                    DB::rollBack();
                    continue;
                }
                $order = Order::lockForUpdate()->find($reserved->order_id);
                if (!$order || (int)$order->user_id !== (int)$user->id || (int)$reserved->user_id !== (int)$user->id || (int)$order->status !== 3) {
                    DB::rollBack();
                    continue;
                }

                $plan = GiftOrderService::fixedPlan($order) ?? Plan::find($reserved->plan_id);
                if (!$plan && !CustomPlanService::isCustom($order)) {
                    DB::rollBack();
                    continue;
                }

                $orderService = new OrderService($order);
                $orderService->user = $user;

                // ریست ترافیک
                if (CustomPlanService::isCustom($order)) {
                    CustomPlanService::activate($order, $user);
                    $order->saveOrFail();
                } else {
                    $user->u = 0;
                    $user->d = 0;
                    $user->transfer_enable = $plan->transfer_enable * 1073741824;
                    $user->plan_id = $plan->id;
                    $user->group_id = $plan->group_id;
                    $user->device_limit = $plan->device_limit;
                    $user->speed_limit = $plan->speed_limit;
                    $user->expired_at = $order->period === 'onetime_price'
                        ? null : $orderService->getTimePublic($order->period, time());
                    $reserved->plan_id = $plan->id;
                    $order->saveOrFail();
                }

                if (!$user->save()) {
                    DB::rollBack();
                    continue;
                }

                $reserved->status = 1;
                $reserved->activated_at = time();
                $reserved->updated_at = time();
                $reserved->save();

                // The plan's expiry moved: paid add-on grants move with it, as
                // after a purchase or a renewal.
                \App\Services\AddonBillingService::syncGrantExpiry($user->id, $user->expired_at);

                DB::commit();
                Log::info("بسته رزرو #{$reserved->id} برای کاربر #{$user->id} فعال شد");
            } catch (\Throwable $e) {
                DB::rollBack();
                Log::error("خطا در فعال‌سازی بسته رزرو #" . ($reserved->id ?? '?') . ": " . $e->getMessage());
            }
        }
    }

    /**
     * Accounts with a reserved plan whose current one has run out, or is about
     * to: needsActivation() below as a query, so that the others, some of
     * which wait for months, are not loaded every minute.
     */
    public static function due(): Builder
    {
        return User::whereIn('id', function ($query) {
            $query->select('user_id')->from('v2_reserved_plans')->where('status', 0);
        })->where(function ($query) {
            $query->whereNull('plan_id')
                ->orWhere('expired_at', '<=', time() + self::HOUR)
                ->orWhereRaw('u + d + ' . self::LITTLE_LEFT . ' >= transfer_enable');
        });
    }

    private function needsActivation($user)
    {
        if ($user->plan_id === null) return true;
        if ($user->expired_at !== null && $user->expired_at <= time()) return true;

        // حجم کمتر از 100 مگابایت
        $remaining = $user->transfer_enable - ($user->u + $user->d);
        if ($remaining <= self::LITTLE_LEFT) return true;

        // زمان کمتر از 1 ساعت
        if ($user->expired_at !== null && ($user->expired_at - time()) <= self::HOUR) return true;

        return false;
    }
}
