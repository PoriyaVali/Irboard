<?php

namespace App\Http\Controllers\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\LoyaltyException;
use App\Services\LoyaltyService;
use Illuminate\Http\Request;

/** An account's loyalty points as the admin sees and corrects them. */
class LoyaltyController extends Controller
{
    public function fetch(Request $request)
    {
        $request->validate(['user_id' => 'required|integer', 'page' => 'nullable|integer|min:1']);
        if (!LoyaltyService::ready()) abort(500, 'جدول امتیاز هنوز ساخته نشده است؛ ابتدا به‌روزرسانی پایگاه داده را اجرا کنید.');
        $user = User::find((int)$request->input('user_id'));
        if (!$user) abort(500, 'کاربر یافت نشد');
        return response(['points' => (int)$user->loyalty_points]
            + LoyaltyService::history((int)$user->id, (int)$request->input('page', 1), 20));
    }

    public function adjust(Request $request)
    {
        $request->validate([
            'user_id' => 'required|integer',
            'points' => 'required|integer|not_in:0|min:-100000000|max:100000000',
            'note' => 'nullable|string|max:200',
        ]);
        $note = trim((string)$request->input('note', ''));
        $admin = (int)($request->user['id'] ?? 0);
        try {
            $balance = LoyaltyService::adjust((int)$request->input('user_id'), (int)$request->input('points'),
                'admin #' . $admin . ($note !== '' ? ': ' . $note : ''));
        } catch (LoyaltyException $e) {
            abort(500, $e->getMessage());
        }
        return response(['data' => ['points' => $balance]]);
    }
}
