<?php

namespace App\Services;

use App\Models\InviteCode;
use App\Models\Plan;
use App\Models\User;
use App\Utils\CacheKey;
use App\Utils\Dict;
use App\Utils\Helper;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use ReCaptcha\ReCaptcha;

class RegistrationService
{
    /** The caller verifies the email or the provider's identity before creating an account. */
    public function create(Request $request, string $email, string $password): User
    {
        if (DeviceIdentityService::bannedDevice($request->header('x-device-ids'))) {
            throw new DomainException('این دستگاه مسدود شده است؛ برای پیگیری با پشتیبانی تماس بگیرید.');
        }
        $limitKey = null;
        if (config('v2board.register_limit_by_ip_enable', 0)) {
            $limitKey = CacheKey::get('REGISTER_IP_RATE_LIMIT', $request->ip());
            $this->checkIpLimit($limitKey);
        }
        if (config('v2board.stop_register', 0)) {
            throw new DomainException(__('Registration has closed'));
        }
        if (config('v2board.email_whitelist_enable', 0) && !Helper::emailSuffixVerify(
            $email, config('v2board.email_whitelist_suffix', Dict::EMAIL_WHITELIST_SUFFIX_DEFAULT)
        )) {
            throw new DomainException(__('Email suffix is not in the Whitelist'));
        }
        if (config('v2board.email_gmail_limit_enable', 0) && strpbrk(explode('@', $email, 2)[0], '.+') !== false) {
            throw new DomainException(__('Gmail alias is not supported'));
        }
        if (config('v2board.recaptcha_enable', 0)) {
            $response = $request->input('recaptcha_data');
            if (!is_string($response) || $response === '' ||
                !(new ReCaptcha(config('v2board.recaptcha_key')))->verify($response)->isSuccess()) {
                throw new DomainException(__('Invalid code is incorrect'));
            }
        }

        $invite = $request->input('invite_code');
        if (config('v2board.invite_force', 0) && !$invite) {
            throw new DomainException(__('You must use the invitation code to register'));
        }
        if (User::where('email', $email)->exists()) {
            throw new DomainException(__('Email already exists'));
        }

        $user = new User();
        $user->email = $email;
        $user->password = password_hash($password, PASSWORD_DEFAULT);
        $user->uuid = Helper::guid(true);
        $user->token = Helper::guid();
        $user->last_login_at = time();

        $planId = config('v2board.try_out_plan_id', 0);
        if ($planId && ($plan = Plan::find($planId))) {
            $user->transfer_enable = $plan->transfer_enable * 1073741824;
            $user->device_limit = $plan->device_limit;
            $user->plan_id = $plan->id;
            $user->group_id = $plan->group_id;
            $user->expired_at = time() + config('v2board.try_out_hour', 1) * 3600;
            $user->speed_limit = $plan->speed_limit;
        }

        if ($limitKey === null) {
            return $this->save($user, $invite);
        }

        return Cache::store('redis')->lock($limitKey . ':lock', 60)->block(5, function () use ($limitKey, $user, $invite) {
            $count = $this->checkIpLimit($limitKey);
            $this->save($user, $invite);
            Cache::put($limitKey, $count + 1, (int) config('v2board.register_limit_expire', 60) * 60);
            return $user;
        });
    }

    private function checkIpLimit(string $key): int
    {
        $count = (int) Cache::get($key, 0);
        if ($count >= (int) config('v2board.register_limit_count', 3)) {
            throw new DomainException(__('Register frequently, please try again after :minute minute', [
                'minute' => config('v2board.register_limit_expire', 60),
            ]));
        }
        return $count;
    }

    private function save(User $user, ?string $invite): User
    {
        try {
            return DB::transaction(function () use ($user, $invite) {
                if ($invite) {
                    $code = InviteCode::where('code', $invite)->where('status', 0)->lockForUpdate()->first();
                    if (!$code && config('v2board.invite_force', 0)) {
                        throw new DomainException(__('Invalid invitation code'));
                    }
                    if ($code) {
                        $user->invite_user_id = $code->user_id ?: null;
                        if (!config('v2board.invite_never_expire', 0)) {
                            $code->status = 1;
                            if (!$code->save()) {
                                throw new DomainException(__('Register failed'));
                            }
                        }
                    }
                }
                if (!$user->save()) {
                    throw new DomainException(__('Register failed'));
                }
                return $user;
            });
        } catch (QueryException $e) {
            if ((string) $e->getCode() === '23000' && User::where('email', $user->email)->exists()) {
                throw new DomainException(__('Email already exists'), 0, $e);
            }
            throw $e;
        }
    }
}
