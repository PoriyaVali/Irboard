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
        ]]);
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
