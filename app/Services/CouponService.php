<?php

namespace App\Services;

use App\Models\Coupon;
use App\Models\Order;
use Illuminate\Support\Facades\DB;

class CouponService
{
    public $coupon;
    public $planId;
    public $userId;
    public $period;

    public function __construct($code)
    {
        $this->coupon = Coupon::where('code', $code)
            ->lockForUpdate()
            ->first();
    }

    public function use(Order $order):bool
    {
        if ($order->is_gift) abort(422, __('Discount codes cannot be used to buy gifts'));
        $source = $this->coupon ? GiftOrderService::sourceForCoupon($this->coupon->id) : null;
        if ($source && CustomPlanService::isCustom($source)
            && (!CustomPlanService::isCustom($order) || CustomPlanService::commercialSnapshot($source) !== CustomPlanService::commercialSnapshot($order))) {
            abort(422, __('Redeem the purchased tailored gift without changing its allowance'));
        }
        $this->setPlanId($order->plan_id);
        $this->setUserId($order->user_id);
        $this->setPeriod($order->period);
        $this->check();
        if ($source && GiftOrderService::isFixedGift($source)) {
            // All redemption paths, including checkout and Telegram, deliver
            // the same purchased terms. Validate the source plan/period first.
            $order->custom_snapshot = $source->custom_snapshot;
            $order->exchange_rate = $source->exchange_rate;
        }
        switch ($this->coupon->type) {
            case 1:
                $order->discount_amount = $this->coupon->value;
                break;
            case 2:
                $order->discount_amount = $order->total_amount * ($this->coupon->value / 100);
                break;
        }
        if ($order->discount_amount > $order->total_amount) {
            $order->discount_amount = $order->total_amount;
        }
        if ($this->coupon->limit_use !== NULL) {
            if ($this->coupon->limit_use <= 0) return false;
            $this->coupon->limit_use = $this->coupon->limit_use - 1;
            if (!$this->coupon->save()) {
                return false;
            }
        }
        return true;
    }

    public function getId()
    {
        return $this->coupon->id;
    }

    public function getCoupon()
    {
        return $this->coupon;
    }

    public function isPurchasedGift(): bool
    {
        return $this->coupon && GiftOrderService::sourceForCoupon($this->coupon->id) !== null;
    }

    public function setPlanId($planId)
    {
        $this->planId = $planId;
    }

    public function setUserId($userId)
    {
        $this->userId = $userId;
    }

    public function setPeriod($period)
    {
        $this->period = $period;
    }

    public static function hasRemainingUse(Coupon $coupon, int $userId): bool
    {
        if ($coupon->limit_use_with_user === null) return true;
        // Pending orders reserve a use until cancelled. Read current rows even
        // when checkout established a snapshot before locking the coupon.
        $orders = Order::where('coupon_id', $coupon->id)
            ->where('user_id', $userId)
            ->where('status', '!=', 2);
        if (DB::transactionLevel() > 0) $orders->lockForUpdate();
        return $orders->count() < $coupon->limit_use_with_user;
    }

    public function check()
    {
        if ($this->isPurchasedGift()) {
            $source = GiftOrderService::sourceForCoupon($this->coupon->id);
            if ((int)$source->status !== 3 || (int)$this->planId !== (int)$source->plan_id || $this->period !== $source->period) {
                abort(500, __('The gift code requires its purchased subscription and period'));
            }
        }
        if (!$this->coupon || !$this->coupon->show) {
            abort(500, __('Invalid coupon'));
        }
        // A loyalty reward code belongs to the account that spent the points.
        if (LoyaltyService::isPersonalCoupon($this->coupon) && (int)$this->coupon->owner_user_id !== (int)$this->userId) {
            abort(500, __('Invalid coupon'));
        }
        if ($this->coupon->limit_use <= 0 && $this->coupon->limit_use !== NULL) {
            abort(500, __('This coupon is no longer available'));
        }
        if (time() < $this->coupon->started_at) {
            abort(500, __('This coupon has not yet started'));
        }
        if (time() > $this->coupon->ended_at) {
            abort(500, __('This coupon has expired'));
        }
        if ($this->coupon->limit_plan_ids && $this->planId) {
            if (!in_array($this->planId, $this->coupon->limit_plan_ids)) {
                abort(500, __('The coupon code cannot be used for this subscription'));
            }
        }
        if ($this->coupon->limit_period && $this->period) {
            if (!in_array($this->period, $this->coupon->limit_period)) {
                abort(500, __('The coupon code cannot be used for this period'));
            }
        }
        if ($this->coupon->limit_use_with_user !== NULL && $this->userId) {
            if (!self::hasRemainingUse($this->coupon, $this->userId)) {
                abort(500, __('The coupon can only be used :limit_use_with_user per person', [
                    'limit_use_with_user' => $this->coupon->limit_use_with_user
                ]));
            }
        }
    }
}
