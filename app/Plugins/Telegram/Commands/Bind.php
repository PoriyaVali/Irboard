<?php

namespace App\Plugins\Telegram\Commands;

use App\Models\User;
use App\Plugins\Telegram\Telegram;
use App\Services\AuthService;
use App\Services\Telegram\TelegramAccountBinding;
use App\Utils\Helper;
use Illuminate\Support\Facades\Cache;

class Bind extends Telegram {
    public $command = '/bind';
    public $description = 'اتصال حساب تلگرام به سایت';
    protected bool $acceptPermanentToken = false;

    public function handle($message, $match = []) {
        if (!$message->is_private) return;
        if (!isset($message->args[0])) {
            abort(400, "❌ لطفاً آدرس اشتراک را همراه دستور بفرستید:\n{$this->command} [آدرس_اشتراک]");
        }
        $subscribeUrl = $message->args[0];
        $subscribeUrl = parse_url($subscribeUrl);
        parse_str($subscribeUrl['query'] ?? '', $query);
        $token = $query['token'] ?? null;
        if (!is_string($token) || $token === '') {
            abort(400, '❌ آدرس اشتراک نامعتبر است.');
        }
        $submethod = $this->acceptPermanentToken ? 0 : (int) config('v2board.show_subscribe_method', 0);
        switch ($submethod) {
            case 0:
                break;
            case 1:
                if (!Cache::has("otpn_{$token}")) {
                    abort(403, '❌ توکن نامعتبر است.');
                }
                $usertoken = Cache::get("otpn_{$token}");
                $token = $usertoken;
                break;
            case 2:
                $usertoken = Cache::get("totp_{$token}");
                if (!$usertoken) {
                    $timestep = max(1, (int)config('v2board.show_subscribe_expire', 5)) * 60;
                    $counter = floor(time() / $timestep);
                    $counterBytes = pack('N*', 0) . pack('N*', $counter);
                    $idhash = Helper::base64DecodeUrlSafe($token);
                    $parts = explode(':', $idhash, 2);
                    if (count($parts) !== 2 || !$parts[0] || !$parts[1]) {
                        abort(403, '❌ توکن نامعتبر است.');
                    }
                    [$userid, $clienthash] = $parts;
                    $user = User::where('id', $userid)->select('token')->first();
                    if (!$user) {
                        abort(403, '❌ توکن نامعتبر است.');
                    }
                    $usertoken = $user->token;
                    $hash = hash_hmac('sha1', $counterBytes, $usertoken, false);
                    if ($clienthash !== $hash) {
                        abort(403, '❌ توکن نامعتبر است.');
                    }
                    Cache::put("totp_{$token}", $usertoken, $timestep);
                }
                $token = $usertoken;
                break;
            default:
                break;
        }
        $user = User::where('token', $token)->first();
        if (!$user) {
            abort(404, '❌ کاربر یافت نشد.');
        }
        // A subscription link is handed to VPN apps and shared, so for an admin
        // or reseller account it is not proof enough: binding one gives the
        // bot's admin commands and approval buttons. Their password is asked
        // for too, counted against the login page's wrong-password limit.
        $passwordVerified = false;
        if ($user->is_admin || $user->is_staff) {
            $password = implode(' ', array_slice($message->args, 1));
            if ($password === '') {
                $this->telegramService->sendMessage($message->chat_id,
                    "🔐 این حساب مدیریتی یا نمایندگی است؛ رمز عبور حساب را هم بفرستید:\n{$this->command} [آدرس_اشتراک] [رمز_عبور]");
                return;
            }
            $verdict = AuthService::checkPasswordWithLimit($user, $password);
            if ($verdict === 'locked') {
                $this->telegramService->sendMessage($message->chat_id, '❌ تعداد تلاش‌های ناموفق زیاد است؛ بعداً دوباره تلاش کنید.');
                return;
            }
            if ($verdict !== null) {
                $this->telegramService->sendMessage($message->chat_id, '❌ رمز عبور اشتباه است.');
                return;
            }
            $passwordVerified = true;
        }
        $error = TelegramAccountBinding::bind($user, $message->chat_id, $passwordVerified);
        $this->telegramService->sendMessage($message->chat_id, $error ?? '✅ اتصال با موفقیت انجام شد.');
    }
}
