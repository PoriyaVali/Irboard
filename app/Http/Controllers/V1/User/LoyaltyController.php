<?php

namespace App\Http\Controllers\V1\User;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\LoyaltyException;
use App\Services\LoyaltyService;
use Illuminate\Http\Request;

/**
 * The customer's loyalty points: balance and rewards, history, and spending.
 * The account is always the session's; nothing here reads a user id from the
 * request.
 */
class LoyaltyController extends Controller
{
    public function info(Request $request)
    {
        $enabled = LoyaltyService::enabled();
        $user = $enabled ? User::find($request->user['id']) : null;
        return response(['data' => [
            'enabled' => $enabled,
            'points' => $user ? (int)$user->loyalty_points : 0,
            'toman_per_point' => LoyaltyService::setting('loyalty_toman_per_point'),
            'rewards' => $enabled ? LoyaltyService::rewards() : [],
            'daily_limit' => LoyaltyService::setting('loyalty_daily_limit'),
            'redeemed_today' => $user ? LoyaltyService::redeemedToday((int)$user->id) : 0,
            'coupon_days' => LoyaltyService::COUPON_DAYS,
            // Paying with points: what one point is worth in tomans (0: off).
            // A price in points is ceil(price / point_toman).
            'point_toman' => $enabled ? LoyaltyService::pointToman() : 0,
            'pay_enabled' => $enabled && LoyaltyService::pointToman() > 0 && $user && !$user->is_staff,
            'streak' => $user ? LoyaltyService::streakStatus($user) : null,
            'streak_bonus' => [3 => LoyaltyService::setting('loyalty_streak3_points'), 6 => LoyaltyService::setting('loyalty_streak6_points')],
        ]]);
    }

    /** Pay what is left of a pending order with points (all of it, or every point and the rest at the gateway). */
    public function pay(Request $request)
    {
        $request->validate(['trade_no' => 'required|string|max:64']);
        try {
            $order = LoyaltyService::payOrder((int)$request->user['id'], (string)$request->input('trade_no'));
        } catch (LoyaltyException $e) {
            abort(422, $e->getMessage());
        }
        return response(['data' => $this->orderMoney($order)]);
    }

    /** Take the points off a pending order again, before its payment starts. */
    public function unpay(Request $request)
    {
        $request->validate(['trade_no' => 'required|string|max:64']);
        try {
            $order = LoyaltyService::unpayOrder((int)$request->user['id'], (string)$request->input('trade_no'));
        } catch (LoyaltyException $e) {
            abort(422, $e->getMessage());
        }
        return response(['data' => $this->orderMoney($order)]);
    }

    private function orderMoney($order): array
    {
        return [
            'trade_no' => $order->trade_no,
            'total_amount' => (int)$order->total_amount,
            'balance_amount' => (int)$order->balance_amount,
            'loyalty_points' => (int)$order->loyalty_points,
            'loyalty_amount' => (int)$order->loyalty_amount,
            'points' => (int)User::whereKey($order->user_id)->value('loyalty_points'),
        ];
    }

    public function history(Request $request)
    {
        if (!LoyaltyService::ready()) return response(['data' => [], 'total' => 0, 'page' => 1, 'pages' => 1]);
        return response(LoyaltyService::history((int)$request->user['id'], max(1, (int)$request->input('page', 1))));
    }

    public function redeem(Request $request)
    {
        $request->validate([
            'type' => 'required|string|in:' . implode(',', array_keys(LoyaltyService::PACKS)),
            'size' => 'required|integer|min:1',
        ]);
        try {
            $result = LoyaltyService::redeem((int)$request->user['id'], (string)$request->input('type'), (int)$request->input('size'));
        } catch (LoyaltyException $e) {
            abort(422, $e->getMessage());
        }
        return response(['data' => $result]);
    }
}
