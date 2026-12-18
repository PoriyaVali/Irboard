<?php

namespace App\Http\Controllers\V1\Passport;

use App\Http\Controllers\Controller;
use App\Http\Requests\Passport\AuthForget;
use App\Http\Requests\Passport\AuthLogin;
use App\Http\Requests\Passport\AuthRegister;
use App\Jobs\SendEmailJob;
use App\Models\User;
use App\Services\AuthService;
use App\Services\DeviceIdentityService;
use App\Services\RegistrationService;
use App\Utils\CacheKey;
use App\Utils\Helper;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class AuthController extends Controller
{
    public function register(AuthRegister $request, RegistrationService $registration)
    {
        $email = $request->input('email');
        $cacheKeyEmail = is_string($email) ? strtolower(trim($email)) : '';
        if ((int)config('v2board.email_verify', 0)) {
            // Never test an OTP against an already-registered email, otherwise
            // /register acts as an unthrottled oracle for /forget reset codes.
            if (is_string($email) && User::where('email', $email)->exists()) {
                abort(500, __('Email already exists'));
            }
            $inputCode = $request->input('email_code');
            if (!is_string($inputCode) || !preg_match('/^\d{6}$/', $inputCode)) {
                abort(500, __('Incorrect email verification code'));
            }
            $limitKey = CacheKey::get('FORGET_REQUEST_LIMIT', 'reg:' . $cacheKeyEmail);
            $attempts = (int)Cache::get($limitKey, 0);
            if ($attempts >= 5) {
                Cache::forget(CacheKey::get('EMAIL_VERIFY_CODE', $cacheKeyEmail));
                abort(500, __('Incorrect email verification code'));
            }
            $cachedCode = Cache::get(CacheKey::get('EMAIL_VERIFY_CODE', $cacheKeyEmail));
            if ($cachedCode === null || $cachedCode === '' || !hash_equals((string)$cachedCode, $inputCode)) {
                $nextAttempts = $attempts + 1;
                Cache::put($limitKey, $nextAttempts, 300);
                if ($nextAttempts >= 5) {
                    Cache::forget(CacheKey::get('EMAIL_VERIFY_CODE', $cacheKeyEmail));
                }
                abort(500, __('Incorrect email verification code'));
            }
        }
        try {
            $user = $registration->create($request, $email, $request->input('password'));
        } catch (DomainException $e) {
            abort(500, $e->getMessage());
        }
        if ((int)config('v2board.email_verify', 0)) {
            Cache::forget(CacheKey::get('EMAIL_VERIFY_CODE', $cacheKeyEmail));
            Cache::forget(CacheKey::get('FORGET_REQUEST_LIMIT', 'reg:' . $cacheKeyEmail));
        }

        $authService = new AuthService($user);

        return response()->json([
            'data' => $authService->generateAuthData($request)
        ]);
    }

    public function login(AuthLogin $request)
    {
        $email = $request->input('email');
        $password = $request->input('password');

        $user = User::where('email', $email)->first();
        if (!$user) {
            abort(500, __('Incorrect email or password'));
        }

        $verdict = AuthService::checkPasswordWithLimit($user, $password);
        if ($verdict === 'locked') {
            abort(500, __('There are too many password errors, please try again after :minute minutes.', [
                'minute' => config('v2board.password_limit_expire', 60)
            ]));
        }
        if ($verdict !== null) {
            abort(500, __('Incorrect email or password'));
        }

        if ($user->banned) {
            abort(500, __('Your account has been suspended'));
        }
        // Nor sign in to another account. Admins and staff are exempt: a ban
        // tested on the operator's own phone must not lock them out.
        if (!$user->is_admin && !$user->is_staff
            && DeviceIdentityService::bannedDevice($request->header('x-device-ids'))) {
            abort(500, 'این دستگاه مسدود شده است؛ برای پیگیری با پشتیبانی تماس بگیرید.');
        }

        $authService = new AuthService($user);
        return response([
            'data' => $authService->generateAuthData($request)
        ]);
    }

    public function token2Login(Request $request)
    {
        if ($request->input('token')) {
            $redirect = '/#/login?verify=' . $request->input('token') . '&redirect=' . ($request->input('redirect') ? $request->input('redirect') : 'dashboard');
            if (config('v2board.app_url')) {
                $location = config('v2board.app_url') . $redirect;
            } else {
                $location = url($redirect);
            }
            return redirect()->to($location)->send();
        }

        if ($request->input('verify')) {
            $key =  CacheKey::get('TEMP_TOKEN', $request->input('verify'));
            $userId = Cache::get($key);
            if (!$userId) {
                abort(500, __('Token error'));
            }
            $user = User::find($userId);
            if (!$user) {
                abort(500, __('The user does not '));
            }
            if ($user->banned) {
                abort(500, __('Your account has been suspended'));
            }
            Cache::forget($key);
            $authService = new AuthService($user);
            return response([
                'data' => $authService->generateAuthData($request)
            ]);
        }
    }

    public function getQuickLoginUrl(Request $request)
    {
        $authorization = $request->input('auth_data') ?? $request->header('authorization');
        if (!$authorization) abort(403, 'وارد نشده‌اید یا نشست منقضی شده است');

        $user = AuthService::decryptAuthData($authorization);
        if (!$user) abort(403, 'وارد نشده‌اید یا نشست منقضی شده است');

        $code = Helper::guid();
        $key = CacheKey::get('TEMP_TOKEN', $code);
        Cache::put($key, $user['id'], 60);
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

    public function forget(AuthForget $request)
    {
        $email     = $request->input('email');
        $inputCode = $request->input('email_code');
        $password  = $request->input('password');

        if (!is_string($email) || !is_string($inputCode) || !is_string($password)) {
            abort(500, __('Incorrect email verification code'));
        }
        if (!preg_match('/^\d{6}$/', $inputCode)) {
            abort(500, __('Incorrect email verification code'));
        }

        $cacheKeyEmail         = strtolower(trim($email));
        $forgetRequestLimitKey = CacheKey::get('FORGET_REQUEST_LIMIT', $cacheKeyEmail);
        $forgetRequestLimit    = (int)Cache::get($forgetRequestLimitKey);
        if ($forgetRequestLimit >= 3) {
            abort(500, __('Reset failed, Please try again later'));
        }

        $cachedCode = Cache::get(CacheKey::get('EMAIL_VERIFY_CODE', $cacheKeyEmail));
        if ($cachedCode === null || $cachedCode === '' || !hash_equals((string)$cachedCode, $inputCode)) {
            Cache::put($forgetRequestLimitKey, $forgetRequestLimit + 1, 300);
            abort(500, __('Incorrect email verification code'));
        }
        $user = User::where('email', $email)->first();
        if (!$user) {
            abort(500, __('This email is not registered in the system'));
        }
        $user->password      = password_hash($password, PASSWORD_DEFAULT);
        $user->password_algo = null;
        $user->password_salt = null;
        if (!$user->save()) {
            abort(500, __('Reset failed'));
        }
        Cache::forget(CacheKey::get('EMAIL_VERIFY_CODE', $cacheKeyEmail));
        Cache::forget($forgetRequestLimitKey);
        Cache::forget(AuthService::passwordLimitKey($user->email));
        (new AuthService($user))->removeAllSession();
        return response([
            'data' => true
        ]);
    }
}