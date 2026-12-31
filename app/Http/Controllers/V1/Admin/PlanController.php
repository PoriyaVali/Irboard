<?php

namespace App\Http\Controllers\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\PlanSave;
use App\Http\Requests\Admin\PlanSort;
use App\Http\Requests\Admin\PlanUpdate;
use App\Models\Order;
use App\Models\Plan;
use App\Models\User;
use App\Services\PlanService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Models\BotSetting;
use App\Services\ExchangeService;

class PlanController extends Controller
{
    public function fetch(Request $request)
    {
        $counts = PlanService::countActiveUsers();
        $plans = Plan::orderBy('sort', 'ASC')->get();
        // The form saves the dollar prices it shows, an empty one as cleared, so
        // it has to show those in force: of a plan whose prices were worked out
        // by `plan:sync-prices --reverse`, v2_plan knows none.
        $inForce = DB::table('v2_plan_prices')->get()->keyBy('plan_id');
        foreach ($plans as $k => $v) {
            foreach (array_keys(PlanService::USD_PRICES) as $field) {
                $plans[$k]->$field = $inForce[$v->id]->$field ?? $v->$field;
            }
            $plans[$k]->count = 0;
            foreach ($counts as $kk => $vv) {
                if ($plans[$k]->id === $counts[$kk]->plan_id) $plans[$k]->count = $counts[$kk]->count;
            }
        }
        return response([
            'data' => $plans
        ]);
    }

    public function save(PlanSave $request)
    {
        $params = $request->validated();
        $params = $this->calculateTomanPrices($params);
        if ($request->input('id')) {
            $plan = Plan::find($request->input('id'));
            if (!$plan) {
                abort(500, 'این اشتراک یافت نشد');
            }
            DB::beginTransaction();
            // update user group id and transfer
            try {
                if ($request->input('force_update')) {
                    User::where('plan_id', $plan->id)->update([
                        'group_id' => $params['group_id'],
                        'transfer_enable' => $params['transfer_enable'] * 1073741824,
                        'device_limit' => $params['device_limit'],
                        'speed_limit' => $params['speed_limit']
                    ]);
                }
                $plan->update($params);
                PlanService::recordUsdPrices($plan->id, $params);
            } catch (\Exception $e) {
                DB::rollBack();
                abort(500, 'ذخیره ناموفق بود');
            }
            DB::commit();
            return response([
                'data' => true
            ]);
        }
        DB::beginTransaction();
        try {
            $plan = Plan::create($params);
            PlanService::recordUsdPrices($plan->id, $params);
        } catch (\Exception $e) {
            DB::rollBack();
            abort(500, 'ساخت ناموفق بود');
        }
        DB::commit();
        return response([
            'data' => true
        ]);
    }

    public function drop(Request $request)
    {
        $id = $request->input('id');
        if (empty($id)) {
            abort(500, 'شناسه‌ی این اشتراک یافت نشد');
        }
        if (Order::where('plan_id', $id)->first()) {
            abort(500, 'به‌دلیل وجود سفارش، این اشتراک قابل حذف نیست');
        }
        if (User::where('plan_id', $id)->first()) {
            abort(500, 'به‌دلیل وجود کاربر، این اشتراک قابل حذف نیست');
        }
        $plan = Plan::find($id);
        if (!$plan) {
            abort(500, 'شناسه‌ی این اشتراک یافت نشد');
        }
        return response([
            'data' => $plan->delete()
        ]);
    }

    public function update(PlanUpdate $request)
    {
        $updateData = $request->only([
            'show',
            'renew',
            'carry_over_days'
        ]);

        $plan = Plan::find($request->input('id'));
        if (!$plan) {
            abort(500, 'این اشتراک یافت نشد');
        }

        try {
            $plan->update($updateData);
        } catch (\Exception $e) {
            abort(500, 'ذخیره ناموفق بود');
        }

        return response([
            'data' => true
        ]);
    }

    public function sort(PlanSort $request)
    {
        DB::beginTransaction();
        foreach ($request->input('plan_ids') as $k => $v) {
            if (!Plan::find($v)->update(['sort' => $k + 1])) {
                DB::rollBack();
                abort(500, 'ذخیره ناموفق بود');
            }
        }
        DB::commit();
        return response([
            'data' => true
        ]);
    }

    /**
     * محاسبه قیمت‌های تومانی از دلاری
     */
    private function calculateTomanPrices(array $params): array
    {
        if (BotSetting::get('usd_pricing_enabled', '0') !== '1') {
            return $params;
        }

        $rate = ExchangeService::getCurrentRate();
        if (!$rate) {
            return $params;
        }

        foreach (PlanService::USD_PRICES as $usdField => $tomanField) {
            if (isset($params[$usdField]) && $params[$usdField] !== null && $params[$usdField] !== '') {
                $rawPrice = floatval($params[$usdField]) * $rate;
                $params[$tomanField] = (int) floor($rawPrice / 1000) * 1000;
            }
        }

        return $params;
    }
}