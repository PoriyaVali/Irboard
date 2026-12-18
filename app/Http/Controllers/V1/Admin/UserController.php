<?php

namespace App\Http\Controllers\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UserFetch;
use App\Http\Requests\Admin\UserGenerate;
use App\Http\Requests\Admin\UserSendMail;
use App\Http\Requests\Admin\UserUpdate;
use App\Jobs\SendEmailJob;
use App\Models\InviteCode;
use App\Models\Ticket;
use App\Models\Order;
use App\Models\Plan;
use App\Models\TicketMessage;
use App\Models\User;
use App\Services\AuthService;
use App\Utils\Helper;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;

class UserController extends Controller
{
    public function resetSecret(Request $request)
    {
        $user = User::find($request->input('id'));
        if (!$user) abort(500, 'کاربر یافت نشد');
        $user->token = Helper::guid();
        $user->uuid = Helper::guid(true);
        return response([
            'data' => $user->save()
        ]);
    }

    private const ALLOWED_FILTER_KEYS = [
        'id', 'email', 'transfer_enable', 'd', 'u', 'expired_at', 'uuid', 'token',
        'plan_id', 'invite_by_email', 'invite_user_id', 'remarks', 'banned',
        'is_admin', 'is_staff', 'balance', 'commission_balance', 'device_limit',
        'speed_limit', 'telegram_id', 'created_at', 'updated_at', 't',
    ];

    private const ALLOWED_FILTER_CONDITIONS = ['=', '!=', '>', '>=', '<', '<=', 'like', '模糊', 'تقریبی'];

    private const ALLOWED_SORT_COLUMNS = [
        'id', 'email', 'u', 'd', 'total_used', 'transfer_enable', 'expired_at',
        'balance', 'commission_balance', 'created_at', 'updated_at', 't',
        'plan_id', 'banned', 'device_limit', 'speed_limit', 'last_login_at',
    ];

    private function safeSort($sort): string
    {
        return (is_string($sort) && in_array($sort, self::ALLOWED_SORT_COLUMNS, true)) ? $sort : 'created_at';
    }

    private function filter(Request $request, $builder)
    {
        $filters = $request->input('filter');
        if ($filters && is_array($filters)) {
            foreach ($filters as $k => $filter) {
                if (!is_array($filter) || !isset($filter['key'], $filter['condition'])) {
                    continue;
                }
                if (!in_array($filter['key'], self::ALLOWED_FILTER_KEYS, true)) {
                    abort(422, 'فیلتر نامعتبر است');
                }
                if (!in_array($filter['condition'], self::ALLOWED_FILTER_CONDITIONS, true)) {
                    abort(422, 'شرط فیلتر نامعتبر است');
                }
                if ($filter['condition'] === '模糊' || $filter['condition'] === 'تقریبی') {
                    $filter['condition'] = 'like';
                    $filter['value'] = "%{$filter['value']}%";
                }
                if ($filter['key'] === 'd' || $filter['key'] === 'transfer_enable') {
                    $filter['value'] = $filter['value'] * 1073741824;
                }
                if ($filter['key'] === 'invite_by_email') {
                    $user = User::where('email', $filter['condition'], $filter['value'])->first();
                    $inviteUserId = isset($user->id) ? $user->id : 0;
                    $builder->where('invite_user_id', $inviteUserId);
                    unset($filters[$k]);
                    continue;
                }
                if ($filter['key'] === 'plan_id' && $filter['value'] == 'null') {
                    $builder->whereNull('plan_id');
                    continue;
                }
                $builder->where($filter['key'], $filter['condition'], $filter['value']);
            }
        }
    }

    public function fetch(UserFetch $request)
    {
        $current = $request->input('current') ? $request->input('current') : 1;
        $pageSize = $request->input('pageSize') >= 10 ? $request->input('pageSize') : 10;
        $sortType = in_array($request->input('sort_type'), ['ASC', 'DESC']) ? $request->input('sort_type') : 'DESC';
        $sort = $this->safeSort($request->input('sort'));
        $userModel = User::select(
            DB::raw('*'),
            DB::raw('(u+d) as total_used')
        )
            ->orderBy($sort, $sortType);
        $this->filter($request, $userModel);
        $total = $userModel->count();
        $res = $userModel->forPage($current, $pageSize)
            ->get();
        $plan = Plan::get();
        for ($i = 0; $i < count($res); $i++) {
            for ($k = 0; $k < count($plan); $k++) {
                if ($plan[$k]['id'] == $res[$i]['plan_id']) {
                    $res[$i]['plan_name'] = $plan[$k]['name'];
                }
            }
            //统计在线设备
            $countalive = 0;
            $ips = [];
            $ips_array = Cache::get('ALIVE_IP_USER_'. $res[$i]['id']);
            if ($ips_array) {
                $countalive = $ips_array['alive_ip'];
                foreach($ips_array as $nodetypeid => $data) {
                    if (!is_int($data) && isset($data['aliveips'])) {
                        foreach($data['aliveips'] as $ip_NodeId) {
                            $ip = explode("_", $ip_NodeId)[0];
                            $ips[] = $ip . '_' . $nodetypeid;
                        }
                    }
                }
            }
            $res[$i]['alive_ip'] = $countalive;
            $res[$i]['ips'] = implode(', ', $ips);
            $res[$i]['subscribe_url'] = Helper::getSubscribeUrl($res[$i]['token']);
        }
        return response([
            'data' => $res,
            'total' => $total
        ]);
    }

    public function getUserInfoById(Request $request)
    {
        if (empty($request->input('id'))) {
            abort(500, 'پارامتر نادرست است');
        }
        $user = User::find($request->input('id'));
        if (!$user) {
            abort(500, 'کاربر یافت نشد');
        }
        if ($user->invite_user_id) {
            $user['invite_user'] = User::find($user->invite_user_id);
        }
        $user['reserved_plans'] = \App\Models\ReservedPlan::where('user_id', $user->id)
            ->where('status', 0)
            ->with('plan:id,name')
            ->orderBy('created_at', 'asc')
            ->get();
        // The network each of the account's devices is on now, newest first
        // (UserNetworkService); empty until the app reports one.
        $user['networks'] = \App\Services\UserNetworkService::forUsers([$user->id])[$user->id] ?? [];
        return response([
            'data' => $user
        ]);
    }

    public function deleteReservedPlan(Request $request)
    {
        $id = $request->input('id');
        if (empty($id)) {
            abort(500, 'پارامتر نامعتبر');
        }
        DB::transaction(function () use ($id) {
            $reserved = \App\Models\ReservedPlan::lockForUpdate()->find($id);
            if (!$reserved) {
                abort(500, 'بسته رزرو یافت نشد');
            }
            // Only one still waiting in the queue: an activated plan is the user's
            // current plan, and marking it cancelled only falsified its record.
            if ((int)$reserved->status !== 0) {
                abort(500, 'این بسته رزرو قبلاً فعال یا لغو شده است');
            }
            $reserved->status = 2; // cancelled
            $reserved->save();
        });
        return response([
            'data' => true
        ]);
    }

    public function update(UserUpdate $request)
    {
        $params = $request->validated();
        $user = User::find($request->input('id'));
        if (!$user) {
            abort(500, 'کاربر یافت نشد');
        }
        if (User::where('email', $params['email'])->first() && $user->email !== $params['email']) {
            abort(500, 'این ایمیل قبلاً استفاده شده است');
        }
        if (isset($params['password'])) {
            $params['password'] = password_hash($params['password'], PASSWORD_DEFAULT);
            $params['password_algo'] = NULL;
        } else {
            unset($params['password']);
        }
        // Only touch group_id when plan_id is actually part of THIS request.
        // Otherwise a partial update (ban / edit traffic / edit email — which do
        // not send plan_id) would wipe the user's group to null, stripping their
        // VIP/Test tier and server access. When plan_id is present we derive the
        // group from the plan (or clear it if the plan is being removed).
        if ($request->exists('plan_id')) {
            if ($request->input('plan_id')) {
                $plan = Plan::find($request->input('plan_id'));
                if (!$plan) {
                    abort(500, 'پلن اشتراک یافت نشد');
                }
                $params['group_id'] = $plan->group_id;
            } else {
                $params['group_id'] = null;
            }
        }
        // Likewise: only change invite_user_id when the field is submitted, so a
        // partial update doesn't drop the user's referrer.
        if ($request->exists('invite_user_email')) {
            if ($request->input('invite_user_email')) {
                $inviteUser = User::where('email', $request->input('invite_user_email'))->first();
                if ($inviteUser) {
                    $params['invite_user_id'] = $inviteUser->id;
                }
            } else {
                $params['invite_user_id'] = null;
            }
        }

        try {
            if (!$user->update($params)) abort(500, 'ذخیره ناموفق بود');
            if ($user->wasChanged(['password', 'email', 'banned', 'is_admin', 'is_staff'])) {
                (new AuthService($user))->removeAllSession();
            }
            // If this edit moved the plan expiry or switched the plan, carry any
            // paid add-on grant to the new date, keeping the invariant that a
            // paid grant ends exactly when the plan it rides on does. Guarded so
            // a partial update (ban, edit email) does not touch grants at all.
            if ($request->exists('expired_at') || $request->exists('plan_id')) {
                \App\Services\AddonBillingService::syncGrantExpiry($user->id, $user->expired_at);
            }
        } catch (\Exception $e) {
            abort(500, 'ذخیره ناموفق بود');
        }
        return response([
            'data' => true
        ]);
    }

    public function dumpCSV(Request $request)
    {
        $userModel = User::orderBy('id', 'asc');
        $this->filter($request, $userModel);
        $res = $userModel->get();
        $planNames = Plan::pluck('name', 'id');

        $data = "ایمیل,موجودی,پورسانت معرفی,کل ترافیک,محدودیت دستگاه,ترافیک باقی‌مانده,زمان انقضای بسته,پلن اشتراک,آدرس اشتراک\r\n";
        foreach($res as $user) {
            $expireDate = $user['expired_at'] === NULL ? 'دائمی' : date('Y-m-d H:i:s', $user['expired_at']);
            $balance = (int)$user['balance'];
            $commissionBalance = (int)$user['commission_balance'];
            $transferEnable = $user['transfer_enable'] ? $user['transfer_enable'] / 1073741824 : 0;
            $deviceLimit = $user['device_limit'] ?? NULL;
            $notUseFlow = (($user['transfer_enable'] - ($user['u'] + $user['d'])) / 1073741824) ?? 0;
            $planName = $planNames[$user['plan_id']] ?? 'بدون اشتراک';
            $subscribeUrl =  Helper::getSubscribeUrl($user['token']);
            $data .= "{$user['email']},{$balance},{$commissionBalance},{$transferEnable}, {$deviceLimit}, {$notUseFlow},{$expireDate},{$planName},{$subscribeUrl}\r\n";

        }
        echo "\xEF\xBB\xBF" . $data;
    }

    public function generate(UserGenerate $request)
    {
        if ($request->input('email_prefix')) {
            if ($request->input('plan_id')) {
                $plan = Plan::find($request->input('plan_id'));
                if (!$plan) {
                    abort(500, 'پلن اشتراک یافت نشد');
                }
            }
            $user = [
                'email' => $request->input('email_prefix') . '@' . $request->input('email_suffix'),
                'plan_id' => isset($plan->id) ? $plan->id : NULL,
                'group_id' => isset($plan->group_id) ? $plan->group_id : NULL,
                // Traffic: an explicitly-entered transfer_enable (GB) wins, so a
                // user created WITHOUT a plan still gets the admin's traffic instead
                // of 0; otherwise fall back to the plan's traffic.
                'transfer_enable' => $request->input('transfer_enable') !== null
                    ? (int)$request->input('transfer_enable') * 1073741824
                    : (isset($plan->transfer_enable) ? $plan->transfer_enable * 1073741824 : 0),
                'device_limit' => isset($plan->device_limit) ? $plan->device_limit : NULL,
                'expired_at' => $request->input('expired_at') ?? NULL,
                'uuid' => Helper::guid(true),
                'token' => Helper::guid()
            ];
            if (User::where('email', $user['email'])->first()) {
                abort(500, 'این ایمیل از قبل در سیستم وجود دارد');
            }
            $user['password'] = password_hash($request->input('password') ?? $user['email'], PASSWORD_DEFAULT);
            if (!User::create($user)) {
                abort(500, 'تولید ناموفق بود');
            }
            return response([
                'data' => true
            ]);
        }
        if ($request->input('generate_count')) {
            $this->multiGenerate($request);
        }
    }

    private function multiGenerate(Request $request)
    {
        if ($request->input('plan_id')) {
            $plan = Plan::find($request->input('plan_id'));
            if (!$plan) {
                abort(500, 'پلن اشتراک یافت نشد');
            }
        }
        $users = [];
        for ($i = 0;$i < $request->input('generate_count');$i++) {
            $user = [
                'email' => Helper::randomChar(6) . '@' . $request->input('email_suffix'),
                'plan_id' => isset($plan->id) ? $plan->id : NULL,
                'group_id' => isset($plan->group_id) ? $plan->group_id : NULL,
                'transfer_enable' => isset($plan->transfer_enable) ? $plan->transfer_enable * 1073741824 : 0,
                'device_limit' => isset($plan->device_limit) ? $plan->device_limit : NULL,
                'expired_at' => $request->input('expired_at') ?? NULL,
                'uuid' => Helper::guid(true),
                'token' => Helper::guid(),
                'created_at' => time(),
                'updated_at' => time()
            ];
            $user['password'] = password_hash($request->input('password') ?? $user['email'], PASSWORD_DEFAULT);
            array_push($users, $user);
        }
        DB::beginTransaction();
        if (!User::insert($users)) {
            DB::rollBack();
            abort(500, 'تولید ناموفق بود');
        }
        DB::commit();
        $data = "نام کاربری,رمز عبور,زمان انقضا,UUID,زمان ساخت,آدرس اشتراک\r\n";
        foreach($users as $user) {
            $expireDate = $user['expired_at'] === NULL ? 'دائمی' : date('Y-m-d H:i:s', $user['expired_at']);
            $createDate = date('Y-m-d H:i:s', $user['created_at']);
            $password = $request->input('password') ?? $user['email'];
            $subscribeUrl = Helper::getSubscribeUrl($user['token']);
            $data .= "{$user['email']},{$password},{$expireDate},{$user['uuid']},{$createDate},{$subscribeUrl}\r\n";
        }
        echo $data;
    }

    public function sendMail(UserSendMail $request)
    {
        $sortType = in_array($request->input('sort_type'), ['ASC', 'DESC']) ? $request->input('sort_type') : 'DESC';
        $sort = $this->safeSort($request->input('sort'));
        $builder = User::orderBy($sort, $sortType);
        $this->filter($request, $builder);
        foreach ($builder->cursor() as $user) {
            SendEmailJob::dispatch([
                'email' => $user->email,
                'subject' => $request->input('subject'),
                'template_name' => 'notify',
                'template_value' => [
                    'name' => config('v2board.app_name', 'V2Board'),
                    'url' => config('v2board.app_url'),
                    'content' => $request->input('content')
                ]
            ], 'send_email_mass');
        }

        return response([
            'data' => true
        ]);
    }

    public function ban(Request $request)
    {
        $builder = User::query();
        $this->filter($request, $builder);
        try {
            AuthService::banUsers($builder);
        } catch (\Exception $e) {
            abort(500, 'پردازش ناموفق بود');
        }

        return response([
            'data' => true
        ]);
    }

    public function allDel(Request $request)
    {
        $filters = $request->input('filter');
        if (empty($filters) || !is_array($filters)) {
            abort(422, 'برای حذف انبوه باید حداقل یک فیلتر مشخص شود');
        }
        $sortType = in_array($request->input('sort_type'), ['ASC', 'DESC']) ? $request->input('sort_type') : 'DESC';
        $sort = $this->safeSort($request->input('sort'));
        $builder = User::where('is_admin', 0)->orderBy($sort, $sortType);
        $this->filter($request, $builder);

        DB::beginTransaction();
        try {
            $builder->each(function ($user){
                $authService = new AuthService($user);
                $authService->removeAllSession();
                Order::where('user_id', $user->id)->delete();
                InviteCode::where('user_id', $user->id)->delete();
                $tickets = Ticket::where('user_id', $user->id)->get();
                foreach($tickets as $ticket) {
                    TicketMessage::where('ticket_id', $ticket->id)->delete();
                }
                Ticket::where('user_id', $user->id)->delete();
                User::where('invite_user_id', $user->id)->update(['invite_user_id' => null]);
            });
            $builder->delete();
            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            abort(500, 'حذف انبوه اطلاعات کاربران ناموفق بود');
        }  

        return response([
            'data' => true
        ]);
    }

    public function delUser(Request $request)
    {
        $user = User::find($request->input('id'));
        if (!$user) {
            abort(500, 'کاربر یافت نشد');
        }
        DB::beginTransaction();
        try {
            $authService = new AuthService($user);
            $authService->removeAllSession();
            Order::where('user_id', $request->input('id'))->delete();
            User::where('invite_user_id', $request->input('id'))->update(['invite_user_id' => null]);
            InviteCode::where('user_id', $request->input('id'))->delete();
            
            $tickets = Ticket::where('user_id', $request->input('id'))->get();
            foreach($tickets as $ticket) {
                TicketMessage::where('ticket_id', $ticket->id)->delete();
            }
            Ticket::where('user_id', $request->input('id'))->delete();
    
            $user->delete();
            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            abort(500, 'حذف کاربر ناموفق بود');
        }

        return response([
            'data' => true
        ]);
    }
}
