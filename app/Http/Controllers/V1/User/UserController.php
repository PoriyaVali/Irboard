<?php

namespace App\Http\Controllers\V1\User;

use App\Http\Controllers\Controller;
use App\Http\Requests\User\UserChangePassword;
use App\Http\Requests\User\UserRedeemGiftCard;
use App\Http\Requests\User\UserTransfer;
use App\Http\Requests\User\UserUpdate;
use App\Models\Giftcard;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Ticket;
use App\Models\User;
use App\Services\AuthService;
use App\Services\OrderService;
use App\Services\UserService;
use App\Utils\CacheKey;
use App\Utils\Helper;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class UserController extends Controller
{
    /**
     * دریافت ایمیل کاربر با استفاده از توکن UUID
     * این endpoint برای یافتن ایمیل کاربر از روی توکن اشتراک استفاده می‌شود
     */
    public function getEmailByToken(Request $request)
    {
        // دریافت توکن از request
        $token = $request->input('token');
        
        // بررسی وجود توکن
        if (!$token) {
            abort(400, __('Token is required'));
        }
        
        // بررسی فرمت صحیح توکن (UUID 32 کاراکتری)
        if (!preg_match('/^[a-f0-9]{32}$/i', $token)) {
            abort(400, __('Invalid token format'));
        }
        
        // کش کردن نتیجه برای 60 ثانیه (جلوگیری از spam)
        $cacheKey = 'TOKEN_TO_EMAIL_' . $token;
        
        $result = Cache::remember($cacheKey, 60, function() use ($token) {
            // جستجوی کاربر با توکن
            $user = User::where('token', $token)
                ->select(['id', 'email', 'banned'])
                ->first();
            
            if (!$user) {
                return null;
            }
            
            // بررسی مسدود بودن کاربر
            if ($user->banned) {
                return ['banned' => true];
            }
            
            return [
                'email' => $user->email,
                'masked_email' => $this->maskEmail($user->email),
                'banned' => false
            ];
        });
        
        // اگر کاربر پیدا نشد
        if ($result === null) {
            abort(404, __('User not found'));
        }
        
        // اگر کاربر مسدود است
        if ($result['banned']) {
            abort(403, __('User account is banned'));
        }
        
        return response([
            'data' => [
                'email' => $result['email'],
                'masked_email' => $result['masked_email']
            ]
        ]);
    }

    /**
     * ماسک کردن ایمیل برای امنیت بیشتر
     * مثال: test@gmail.com → t***@gmail.com
     */
    private function maskEmail($email)
    {
        $parts = explode('@', $email);
        if (count($parts) !== 2) {
            return $email;
        }
        
        $name = $parts[0];
        $domain = $parts[1];
        
        if (strlen($name) <= 2) {
            return $name . '***@' . $domain;
        }
        
        return substr($name, 0, 1) . '***' . substr($name, -1) . '@' . $domain;
    }

    public function getActiveSession(Request $request)
    {
        $user = User::find($request->user['id']);
        if (!$user) {
            abort(500, __('The user does not exist'));
        }
        $authService = new AuthService($user);
        // auth_data is the session's JWT. The client needs the guid to remove a
        // session and never the token itself, so it stops here - one session
        // must not be able to read every other session's credential.
        //
        // 'current' replaces the only legitimate reason the client had for
        // seeing tokens: telling which row is the device that is asking. Read
        // the same way the User middleware reads it, so the two agree.
        $token = $request->input('auth_data') ?? $request->header('authorization');
        $sessions = [];
        foreach ($authService->getSessions() as $guid => $meta) {
            $meta['current'] = isset($meta['auth_data']) && $meta['auth_data'] === $token;
            unset($meta['auth_data']);
            $sessions[$guid] = $meta;
        }
        return response([
            'data' => $sessions
        ]);
    }

    public function removeActiveSession(Request $request)
    {
        $request->validate(['session_id' => 'required|string']);
        $user = User::find($request->user['id']);
        if (!$user) {
            abort(500, __('The user does not exist'));
        }
        $authService = new AuthService($user);
        return response([
            'data' => $authService->removeSession($request->input('session_id'))
        ]);
    }

    public function checkLogin(Request $request)
    {
        $data = [
            'is_login' => $request->user['id'] ? true : false
        ];
        if ($request->user['is_admin']) {
            $data['is_admin'] = true;
        }
        $data["is_staff"] = $request->user["is_staff"] ? true : false;



        return response([
            'data' => $data
        ]);
    }

    public function changePassword(UserChangePassword $request)
    {
        $user = User::find($request->user['id']);
        if (!$user) {
            abort(500, __('The user does not exist'));
        }
        if (!Helper::multiPasswordVerify(
            $user->password_algo,
            $user->password_salt,
            $request->input('old_password'),
            $user->password
        )) {
            abort(500, __('The old password is wrong'));
        }
        $user->password = password_hash($request->input('new_password'), PASSWORD_DEFAULT);
        $user->password_algo = NULL;
        $user->password_salt = NULL;
        if (!$user->save()) {
            abort(500, __('Save failed'));
        }
        $authService = new AuthService($user);
        Cache::forget(AuthService::passwordLimitKey($user->email));
        $authService->removeAllSession();
        return response([
            'data' => true
        ]);
    }

    public function newPeriod(Request $request) 
    {
        if (!config('v2board.allow_new_period', 0)) {
            abort(500, __('Renewal is not allowed'));
        }
        DB::beginTransaction();
        try {
            $user = User::find($request->user['id']);
            if (!$user) {
                abort(500, __('The user does not exist'));
            }
            if ($user->transfer_enable > $user->u + $user->d) {
                abort(500, __('You have not used up your traffic, you cannot renew your subscription'));
            }
            $userService = new UserService();
            $reset_day = $userService->getResetDay($user);
            if ($reset_day === null) {
                abort(500, __('You do not allow to renew the subscription'));
            }
            unset($user->plan);
            $reset_period = $userService->getResetPeriod($user);
            if ($reset_period === null) {
                abort(500, __('You do not allow to renew the subscription'));
            }
            switch ($reset_period) {
                case 1:
                    $reset_day = 30;
                    $reset_period = 30;
                    break;
                case 30:
                    break;
                case 12:
                    $reset_day = 365;
                    $reset_period = 365;
                    break;
                case 365:
                    break;
                default:
                    abort(500, __('Invalid reset period'));
            }
            if ($reset_day <= 0) {
                $reset_day = $reset_period;
            }
            if ($user->expired_at !== null && ($reset_period + 1) * 86400 < $user->expired_at - time()) {
                if (!$user->update(
                    [
                        'expired_at' => $user->expired_at - $reset_day * 86400,
                        'u' => 0,
                        'd' => 0
                    ]
                )) {
                    throw new \Exception(__('Save failed'));
                }
                // This shortens the plan expiry, so pull any paid add-on grant
                // in with it - a grant left on the longer date would keep the
                // tier alive past the plan it is meant to ride on.
                \App\Services\AddonBillingService::syncGrantExpiry($user->id, $user->expired_at);
            } else {
                abort(500, __('You do not have enough time to renew your subscription'));
            }

            DB::commit();
            return response([
                'data' => true
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            abort(500, $e->getMessage());
        }
    }

    public function redeemgiftcard(UserRedeemGiftCard $request)
    {
        $giftOrder = \App\Services\GiftOrderService::redeem((int)$request->user['id'], (string)$request->giftcard);
        if ($giftOrder) {
            return response(['data' => true, 'type' => 5, 'value' => 0, 'trade_no' => $giftOrder->trade_no,
                'redemption' => method_exists(\App\Services\GiftOrderService::class, 'redemptionSummary')
                    ? \App\Services\GiftOrderService::redemptionSummary($giftOrder) : null]);
        }
        DB::beginTransaction();

        try {
            // Both rows are read under a lock, user first then card (the same
            // order everywhere, so two redemptions cannot deadlock). Without it,
            // the same request sent several times at once passed the "already
            // used by this user" and usage-limit checks together and credited
            // the card once per request - and a single-use card served many.
            $user = User::lockForUpdate()->find($request->user['id']);
            if (!$user) {
                abort(500, __('The user does not exist'));
            }
            $giftcard_input = $request->giftcard;
            $giftcard = Giftcard::where('code', $giftcard_input)->lockForUpdate()->first();

            if (!$giftcard) {
                abort(500, __('The gift card does not exist'));
            }

            $currentTime = time();
            if ($giftcard->started_at && $currentTime < $giftcard->started_at) {
                abort(500, __('The gift card is not yet valid'));
            }

            if ($giftcard->ended_at && $currentTime > $giftcard->ended_at) {
                abort(500, __('The gift card has expired'));
            }

            if ($giftcard->limit_use !== null) {
                if (!is_numeric($giftcard->limit_use) || $giftcard->limit_use <= 0) {
                    abort(500, __('The gift card usage limit has been reached'));
                }
            }

            $usedUserIds = $giftcard->used_user_ids ? json_decode($giftcard->used_user_ids, true) : [];
            if (!is_array($usedUserIds)) {
                $usedUserIds = [];
            }

            if (in_array($user->id, $usedUserIds)) {
                abort(500, __('The gift card has already been used by this user'));
            }

            $usedUserIds[] = $user->id;
            $giftcard->used_user_ids = json_encode($usedUserIds);

            switch ($giftcard->type) {
                case 1:
                    $user->balance += $giftcard->value;
                    break;
                case 2:
                    if ($user->expired_at !== null) {
                        if ($user->expired_at <= $currentTime) {
                            $user->expired_at = $currentTime + $giftcard->value * 86400;
                        } else {
                            $user->expired_at += $giftcard->value * 86400;
                        }
                    } else {
                        abort(500, __('Not suitable gift card type'));
                    }
                    break;
                case 3:
                    $user->transfer_enable += $giftcard->value * 1073741824;
                    break;
                case 4:
                    $user->u = 0;
                    $user->d = 0;
                    break;
                case 5:
                    if ($user->plan_id == null || ($user->expired_at !== null && $user->expired_at < $currentTime)) {
                        $plan = Plan::where('id', $giftcard->plan_id)->first();
                        $user->plan_id = $plan->id;
                        $user->group_id = $plan->group_id;
                        $user->transfer_enable = $plan->transfer_enable * 1073741824;
                        $user->device_limit = $plan->device_limit;
                        $user->u = 0;
                        $user->d = 0;
                        if($giftcard->value == 0) {
                            $user->expired_at = null;
                        } else {
                            $user->expired_at = $currentTime + $giftcard->value * 86400;
                        }
                    } else {
                        abort(500, __('Not suitable gift card type'));
                    }
                    break;
                default:
                    abort(500, __('Unknown gift card type'));
            }

            if ($giftcard->limit_use !== null) {
                $giftcard->limit_use -= 1;
            }

            if (!$user->save() || !$giftcard->save()) {
                throw new \Exception(__('Save failed'));
            }

            // Days added (2) or a plan handed over (5) move the plan's expiry;
            // paid add-on grants ride on it, as after any purchase.
            if (in_array((int)$giftcard->type, [2, 5], true)) {
                \App\Services\AddonBillingService::syncGrantExpiry($user->id, $user->expired_at);
            }

            DB::commit();

            return response([
                'data' => true,
                'type' => $giftcard->type,
                'value' => $giftcard->value,
                'redemption' => (int)$giftcard->type === 5 ? [
                    'status' => 'active',
                    'plan_name' => $plan->name,
                    'period' => null,
                    'is_custom' => false,
                    'volume_gb' => (float)$plan->transfer_enable,
                    'duration_days' => (int)$giftcard->value,
                ] : null,
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            abort(500, $e->getMessage());
        }
    }

    public function info(Request $request)
    {
        $user = User::where('id', $request->user['id'])
            ->select([
                'email',
                'transfer_enable',
                'device_limit',
                'last_login_at',
                'created_at',
                'banned',
                'auto_renewal',
                'remind_expire',
                'remind_traffic',
                'expired_at',
                'balance',
                'commission_balance',
                'plan_id',
                'discount',
                'commission_rate',
                'telegram_id',
                'uuid',
                'is_staff'
            ])
            ->first();
        if (!$user) {
            abort(500, __('The user does not exist'));
        }
        $user['avatar_url'] = 'https://cravatar.cn/avatar/' . md5($user->email) . '?s=64&d=identicon';
        $pendingCardPayment = \App\Models\CardPayment::where('user_id', $request->user['id'])
            ->where('status', 'claimed')
            ->where('created_at', '>', time() - 172800)
            ->orderBy('created_at', 'desc')
            ->first();
        if ($pendingCardPayment) {
            $user['pending_card_payment'] = [
                'trade_no' => $pendingCardPayment->trade_no,
                'amount' => $pendingCardPayment->expected_amount,
                'claimed_at' => $pendingCardPayment->claimed_at,
                'status' => 'claimed'
            ];
        }
        $user['reserved_count'] = \App\Models\ReservedPlan::where('user_id', $request->user['id'])->where('status', 0)->count();
        return response([
            'data' => $user
        ]);
    }

    public function getStat(Request $request)
    {
        $stat = [
            Order::where('status', 0)
                ->where('user_id', $request->user['id'])
                ->count(),
            Ticket::where('status', 0)
                ->where('user_id', $request->user['id'])
                ->count(),
            User::where('invite_user_id', $request->user['id'])
                ->count()
        ];
        return response([
            'data' => $stat
        ]);
    }

    public function getSubscribe(Request $request)
    {
        $user = User::where('id', $request->user['id'])
            ->select([
                'plan_id',
                'token',
                'expired_at',
                'u',
                'd',
                'transfer_enable',
                'device_limit',
                'email',
                'uuid',
                'is_staff',
                'auto_renewal'
            ])
            ->first();
        if (!$user) {
            abort(500, __('The user does not exist'));
        }
        if ($user->plan_id) {
            $user['plan'] = Plan::find($user->plan_id);
            if (!$user['plan']) {
                abort(500, __('Subscription plan does not exist'));
            }
            if ($user['plan']->custom_key && !\App\Services\GiftOrderService::isFixedAccessPlan($user['plan'])) {
                // The shared access template has no quota of its own. Present
                // this account's purchased allowance without mutating the plan.
                $user['plan']->transfer_enable = (int)($user->transfer_enable / 1073741824);
                $user['plan']->is_custom = true;
            }
        }
    
        // Cache key برای devices این user
        $cacheKey = 'USER_DEVICES_PROCESSED_' . $request->user['id'];
    
        // دریافت از cache یا محاسبه مجدد (TTL: 30 ثانیه)
        $deviceData = Cache::remember($cacheKey, 30, function() use ($request) {
            $countalive = 0;
            $ips = [];
            $uniqueIPs = [];
        
            $ips_array = Cache::get('ALIVE_IP_USER_' . $request->user['id']);
        
            if ($ips_array) {
                $countalive = $ips_array['alive_ip'];
            
                foreach($ips_array as $nodetypeid => $data) {
                    if (!is_int($data) && isset($data['aliveips'])) {
                        foreach($data['aliveips'] as $ip_NodeId) {
                            $parts = explode("_", $ip_NodeId);
                            $ip = $parts[0];
                        
                            if (!in_array($ip, $uniqueIPs)) {
                                $uniqueIPs[] = $ip;
                                $ips[] = $ip . '_' . $nodetypeid;
                            }
                        }
                    }
                }
            }
        
            return [
                'alive_ip' => $countalive,
                'ips' => implode(', ', $ips)
            ];
        });
    
        $user['alive_ip'] = $deviceData['alive_ip'];
        $user['ips'] = $deviceData['ips'];
    
        $user['subscribe_url'] = Helper::getSubscribeUrl($user['token']);
    
        $userService = new UserService();
        $user['reset_day'] = $userService->getResetDay($user);
        $user['allow_new_period'] = config('v2board.allow_new_period', 0);
    
        return response([
            'data' => $user
        ]);
    }

    public function unbindTelegram(Request $request)
    {
        $user = User::find($request->user['id']);
        if (!$user) {
            abort(500, __('The user does not exist'));
        }
        if (!$user->update(['telegram_id' => null])) {
            abort(500, __('Unbind telegram failed'));
        }
        return response([
            'data' => true
        ]);
    }

    public function resetSecurity(Request $request)
    {
        $user = User::find($request->user['id']);
        if (!$user) {
            abort(500, __('The user does not exist'));
        }
        $user->uuid = Helper::guid(true);
        $user->token = Helper::guid();
        if (!$user->save()) {
            abort(500, __('Reset failed'));
        }
        return response([
            'data' => Helper::getSubscribeUrl($user['token'])
        ]);
    }

    public function update(UserUpdate $request)
    {
        $updateData = $request->only([
            'auto_renewal',
            'remind_expire',
            'remind_traffic'
        ]);

        $user = User::find($request->user['id']);
        if (!$user) {
            abort(500, __('The user does not exist'));
        }
        try {
            $user->update($updateData);
        } catch (\Exception $e) {
            abort(500, __('Save failed'));
        }

        return response([
            'data' => true
        ]);
    }

    public function transfer(UserTransfer $request)
    {
        DB::beginTransaction();
        // Check and move the money on a locked row. The check used to run on an
        // unlocked read before the transaction, so a transfer submitted twice
        // at once passed it twice: the commission went negative and the wallet
        // was credited twice.
        $user = User::lockForUpdate()->find($request->user['id']);
        if (!$user) {
            DB::rollBack();
            abort(500, __('The user does not exist'));
        }
        if ($request->input('transfer_amount') > $user->commission_balance) {
            DB::rollBack();
            abort(500, __('Insufficient commission balance'));
        }
        $order = new Order();
        $orderService = new OrderService($order);
        $order->user_id = $request->user['id'];
        $order->plan_id = 0;
        $order->period = 'deposit';
        $order->trade_no = Helper::generateOrderNo();
        $order->total_amount = $request->input('transfer_amount');

        $orderService->setOrderType($user);
        // No setInvite(): this moves commission the user already earned into
        // their wallet - it is not a sale. With an inviter attached, the
        // order earned that inviter a commission on the commission.

        $user->commission_balance = $user->commission_balance - $request->input('transfer_amount');
        $user->balance = $user->balance + $request->input('transfer_amount');
        $order->status = 3;
        $order->total_amount = 0;
        $order->surplus_amount = $request->input('transfer_amount');
        $order->callback_no = 'انتقال پورسانت Commission transfer';
        if (!$order->save()||!$user->save()) {
            DB::rollback();
            abort(500, __('Transfer failed'));
        }

        DB::commit();

        return response([
            'data' => true
        ]);
    }

    public function getQuickLoginUrl(Request $request)
    {
        $user = User::find($request->user['id']);
        if (!$user) {
            abort(500, __('The user does not exist'));
        }

        $code = Helper::guid();
        $key = CacheKey::get('TEMP_TOKEN', $code);
        Cache::put($key, $user->id, 60);
        $redirect = '/#/login?verify=' . $code . '&redirect=' . ($request->input('redirect') ? $request->input('redirect') : 'dashboard');
        if (config('v2board.app_url')) {
            $url = config('v2board.app_url') . $redirect;
        } else {
            $url = url($redirect);
        }
        return response([
            'data' => $url
        ]);
    }

    /**
     * ✅ دریافت گزینه‌های شارژ پیشنهادی و محاسبه بونوس
     * 
     * @param Request $request
     * @return \Illuminate\Http\Response
     */
    public function getRechargeOptions(Request $request)
    {
        $bonusConfig = config('v2board.deposit_bounus', []);
        
        // مبالغ پیشنهادی (به تومان)
        $amounts = [10000, 50000, 100000, 200000, 500000, 1000000];
        
        $options = [];
        foreach ($amounts as $amount) {
            $bonus = $this->calculateBonus($amount, $bonusConfig);
            $options[] = [
                'amount' => $amount,
                'bonus' => $bonus,
                'total' => $amount + $bonus,
                'formatted_amount' => number_format($amount),
                'formatted_bonus' => number_format($bonus),
                'formatted_total' => number_format($amount + $bonus)
            ];
        }
        
        return response([
            'data' => $options
        ]);
    }

    /**
     * ✅ دریافت تاریخچه شارژ کیف پول
     * 
     * @param Request $request
     * @return \Illuminate\Http\Response
     */
    public function getWalletHistory(Request $request)
    {
        $deposits = Order::where('user_id', $request->user['id'])
            ->where('type', 9) // نوع شارژ کیف پول
            ->whereIn('status', [2, 3]) // فقط موفق یا کنسل شده
            ->orderBy('created_at', 'DESC')
            ->select(['id', 'trade_no', 'total_amount', 'status', 'created_at', 'paid_at'])
            ->limit(20)
            ->get()
            ->map(function($order) {
                return [
                    'trade_no' => $order->trade_no,
                    'amount' => $order->total_amount,
                    'formatted_amount' => number_format($order->total_amount),
                    'status' => $order->status,
                    'status_text' => $this->getOrderStatusText($order->status),
                    'created_at' => date('Y-m-d H:i:s', $order->created_at),
                    'paid_at' => $order->paid_at ? date('Y-m-d H:i:s', $order->paid_at) : null
                ];
            });
        
        return response([
            'data' => $deposits
        ]);
    }

    /**
     * ✅ محاسبه بونوس بر اساس مبلغ شارژ
     * 
     * @param int $amount مبلغ شارژ
     * @param array $bonusConfig تنظیمات بونوس از config
     * @return int مبلغ بونوس
     */
    private function calculateBonus($amount, $bonusConfig)
    {
        if (empty($bonusConfig) || $bonusConfig[0] === null) {
            return 0;
        }
        
        $bonus = 0;
        foreach ($bonusConfig as $tier) {
            list($minAmount, $bonusAmount) = explode(':', $tier);
            $minAmount = (int)((float)$minAmount * 100);
            $bonusAmount = (int)((float)$bonusAmount * 100);
            
            if ($amount >= $minAmount) {
                $bonus = max($bonus, $bonusAmount);
            }
        }
        
        return $bonus;
    }

    /**
     * ✅ تبدیل وضعیت سفارش به متن فارسی
     * 
     * @param int $status وضعیت سفارش
     * @return string متن فارسی وضعیت
     */
    private function getOrderStatusText($status)
    {
        switch ($status) {
            case 0:
                return 'در انتظار پرداخت';
            case 1:
                return 'در حال پردازش';
            case 2:
                return 'لغو شده';
            case 3:
                return 'پرداخت شده';
            case 4:
                return 'ناموفق';
            default:
                return 'نامشخص';
        }
    }

    public function getReservedPlans(Request $request)
    {
        $user = User::find($request->user['id']);
        $reserved = \App\Models\ReservedPlan::where('user_id', $user->id)
            ->where('status', 0)
            ->with('plan:id,name,transfer_enable')
            ->with('order')
            ->orderBy('created_at', 'asc')
            ->get()
            ->map(function($item) {
                $custom = $item->order && (int)$item->order->user_id === (int)$item->user_id && \App\Services\CustomPlanService::isCustom($item->order) ? $item->order->custom_snapshot : null;
                return [
                    'id' => $item->id,
                    'plan_name' => $custom ? 'تعرفه دست‌دوز' : ($item->plan ? $item->plan->name : 'نامشخص'),
                    'transfer_enable' => $custom ? (int)$custom['volume_gb'] : ($item->plan ? $item->plan->transfer_enable : 0),
                    'is_custom' => $custom !== null,
                    'custom_volume_gb' => $custom ? (int)$custom['volume_gb'] : null,
                    'custom_duration_days' => $custom ? (int)$custom['duration_days'] : null,
                    'period' => $item->period,
                    'months' => (function($p) { if(preg_match('/^month_(\d+)$/', $p, $m)) return (int)$m[1]; if(preg_match('/^year_(\d+)$/', $p, $m)) return (int)$m[1]*12; return 0; })($item->period),
                    'created_at' => $item->created_at
                ];
            });
        return response([
            'data' => $reserved
        ]);
    }
}
