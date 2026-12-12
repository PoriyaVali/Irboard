<?php

namespace App\Http\Controllers\V1\Passport;

use App\Http\Controllers\Controller;
use App\Http\Requests\Passport\AuthGoogle;
use App\Models\User;
use App\Services\AuthService;
use App\Services\GoogleAuthService;
use App\Services\DeviceIdentityService;
use App\Services\RegistrationService;
use App\Utils\Helper;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class GoogleAuthController extends Controller
{
    private $googleAuthService;

    public function __construct(GoogleAuthService $googleAuthService)
    {
        $this->googleAuthService = $googleAuthService;
    }

    /**
     * دریافت URL ورود به گوگل
     */
    public function getLoginUrl(Request $request)
    {
        try {
            $state = $request->query('platform') === 'app' ? 'app' : '';
            $url = $this->googleAuthService->getAuthorizationUrl($state);
            return response()->json(['data' => $url]);
        } catch (\Exception $e) {
            Log::error('Google getLoginUrl Error: ' . $e->getMessage());
            return response()->json([
                'message' => 'Failed to generate Google login URL'
            ], 500);
        }
    }

    /**
     * Callback از گوگل — GET و POST
     */
    public function callback(AuthGoogle $request, RegistrationService $registration)
    {
        try {
            // دریافت کد تایید از Google
            $code = $request->validated()['code'] ?? null;
            
            if (!$code || $request->filled('error')) {
                Log::warning('Google OAuth: No authorization code received');
                return $this->errorResponse($request, 'کد تایید از Google دریافت نشد', 422);
            }

            // دریافت اطلاعات کاربر از Google
            $googleUser = $this->googleAuthService->getUserFromCode($code);
            
            if (!filter_var($googleUser['email'] ?? null, FILTER_VALIDATE_EMAIL)) {
                Log::warning('Google OAuth: Missing user email');
                return $this->errorResponse($request, 'دریافت اطلاعات کاربر از Google با خطا مواجه شد', 401);
            }

            if (($googleUser['verified_email'] ?? false) !== true) {
                Log::warning('Google OAuth: Unverified email refused', [
                    'email' => $googleUser['email']
                ]);
                return $this->errorResponse($request, 'ایمیل حساب گوگل شما تأیید نشده است', 403);
            }

            Log::info('Google OAuth: User info received', [
                'email' => $googleUser['email']
            ]);

            // بررسی وجود کاربر
            $email = $googleUser['email'];
            $user = User::where('email', $email)->first();

            if ($user) {
                return $this->handleExistingUser($user, $request);
            }

            try {
                $user = $registration->create($request, $email, Helper::randomChar(32));
            } catch (DomainException $e) {
                // A concurrent registration can finish after our first lookup.
                $user = User::where('email', $email)->first();
                if ($user) {
                    return $this->handleExistingUser($user, $request);
                }
                return $this->errorResponse($request, $e->getMessage(), 403);
            }
            return $this->generateAuthResponse($user, $request);
            
        } catch (\Exception $e) {
            Log::error('Google OAuth callback failed', [
                'exception' => get_class($e)
            ]);
            return $this->errorResponse($request, 'خطای سیستمی رخ داد. لطفاً دوباره تلاش کنید');
        }
    }

    /**
     * مدیریت کاربر موجود
     */
    private function handleExistingUser(User $user, Request $request)
    {
        // بررسی مسدود بودن کاربر
        if ($user->banned) {
            Log::warning('Google OAuth: Banned user attempted login', ['user_id' => $user->id]);
            return $this->errorResponse($request, 'حساب کاربری شما مسدود شده است', 403);
        }

        if (!$user->is_admin && !$user->is_staff && DeviceIdentityService::bannedDevice($request->header('x-device-ids'))) {
            return $this->errorResponse($request, 'این دستگاه مسدود شده است؛ برای پیگیری با پشتیبانی تماس بگیرید.', 403);
        }

        // بروزرسانی زمان آخرین ورود
        $user->last_login_at = time();
        $user->save();

        Log::info('Google OAuth: Existing user logged in', [
            'user_id' => $user->id,
            'email' => $user->email
        ]);

        return $this->generateAuthResponse($user, $request);
    }

    private function generateAuthResponse(User $user, Request $request)
    {
        $authData = (new AuthService($user))->generateAuthData($request);
        if ($this->wantsAuthJson($request)) {
            return response()->json(['data' => $authData]);
        }

        return $this->redirectToLogin($request, ['auth_data' => $authData['auth_data']]);
    }

    private function errorResponse(Request $request, string $message, int $status = 500)
    {
        if ($this->wantsAuthJson($request)) {
            return response()->json(['message' => $message], $status);
        }

        return $this->redirectToLogin($request, ['error' => $message]);
    }

    private function wantsAuthJson(Request $request): bool
    {
        return $request->isMethod('post') && $request->isJson() && $request->wantsJson()
            && $request->input('state') !== 'app';
    }

    private function redirectToLogin(Request $request, array $parameters)
    {
        $query = http_build_query($parameters);
        if ($request->input('state') === 'app') {
            return redirect()->away('drmobile://auth?' . $query);
        }

        $frontend = rtrim((string) config('v2board.frontend_url'), '/');
        $path = ltrim((string) config('v2board.frontend_login_path', 'index.html'), '/');
        return redirect($frontend . '/' . $path . '?' . $query . '#/login');
    }
}
