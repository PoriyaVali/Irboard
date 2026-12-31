<?php

namespace App\Services;

use App\Models\Plan;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class PlanService
{
    /** Price in dollars => the price in toman that is worked out from it. */
    public const USD_PRICES = [
        'month_price_usd' => 'month_price',
        'quarter_price_usd' => 'quarter_price',
        'half_year_price_usd' => 'half_year_price',
        'year_price_usd' => 'year_price',
        'two_year_price_usd' => 'two_year_price',
        'three_year_price_usd' => 'three_year_price',
        'onetime_price_usd' => 'onetime_price',
        'reset_price_usd' => 'reset_price',
    ];

    public $plan;

    public function __construct(int $planId)
    {
        $this->plan = Plan::find($planId);
    }

    public function haveCapacity(): bool
    {
        if ($this->plan->capacity_limit === NULL) return true;
        $count = self::countActiveUsers([$this->plan->id]);
        $count = $count[$this->plan->id]['count'] ?? 0;
        return ($this->plan->capacity_limit - $count) > 0;
    }

    /**
     * Put the dollar prices of a plan where plan:sync-prices reads them. A price
     * that is null in $fields is cleared there too - left behind, it would bring
     * the toman price back at the next sync; one that is not in it stays.
     */
    public static function recordUsdPrices(int $planId, array $fields): void
    {
        $prices = array_intersect_key($fields, self::USD_PRICES);
        if ($prices) {
            DB::table('v2_plan_prices')->updateOrInsert(['plan_id' => $planId], $prices + ['updated_at' => now()]);
        }
    }

    /**
     * How many accounts have each plan right now, by plan id.
     *
     * @param int[]|null $planIds only these plans
     */
    public static function countActiveUsers(?array $planIds = null)
    {
        return User::select(
            DB::raw("plan_id"),
            DB::raw("count(*) as count")
        )
            ->when($planIds === null, function ($query) {
                $query->whereNotNull('plan_id');
            }, function ($query) use ($planIds) {
                $query->whereIn('plan_id', $planIds);
            })
            ->where(function ($query) {
                $query->where('expired_at', '>=', time())
                    ->orWhere('expired_at', NULL);
            })
            ->groupBy("plan_id")
            ->get()
            ->keyBy('plan_id');
    }
}
