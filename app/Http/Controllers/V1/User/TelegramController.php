<?php

namespace App\Http\Controllers\V1\User;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\TelegramService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class TelegramController extends Controller
{
    /** How long the bot's username is kept: it changes only with the token. */
    public const USERNAME_TTL = 3600;

    public function getBotInfo()
    {
        return response([
            'data' => [
                'username' => self::botUsername()
            ]
        ]);
    }

    /**
     * The bot's username, asked of Telegram once an hour rather than on every
     * call: each was an HTTPS round trip to Telegram holding a PHP worker, and
     * the hourly mirror build asked once per account. Keyed by the token, so a
     * new bot is asked about at once. A failed call is not kept and fails
     * here as it always did.
     */
    public static function botUsername(): string
    {
        $token = (string) config('v2board.telegram_bot_token');
        return Cache::remember('TELEGRAM_BOT_USERNAME_' . sha1($token), self::USERNAME_TTL, function () {
            return (string) (new TelegramService())->getMe()->result->username;
        });
    }

    public function unbind(Request $request)
    {
        $user = User::where('user_id', $request->user['id'])->first();
    }
}
