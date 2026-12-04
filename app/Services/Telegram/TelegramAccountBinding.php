<?php

namespace App\Services\Telegram;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class TelegramAccountBinding
{
    public const PRIVILEGED_MESSAGE = "❌ این حساب، حساب مدیریتی یا نمایندگی است و با لینک اشتراک به تلگرام متصل نمی‌شود.\n\nبرای اتصال از دستور زیر استفاده کنید:\n/bind [آدرس_اشتراک] [رمز_عبور]";

    public static function generatedEmail(int $chatId): string
    {
        return "tg_{$chatId}@telegram.user";
    }

    public static function userForChat(int $chatId): ?User
    {
        // Older versions could leave the bot-generated account linked alongside the website account.
        return User::where('telegram_id', $chatId)
            ->orderByRaw('CASE WHEN email = ? THEN 1 ELSE 0 END', [self::generatedEmail($chatId)])
            ->orderBy('id')
            ->first();
    }

    public static function bind(User $target, int $chatId, bool $passwordVerified = false): ?string
    {
        return DB::transaction(function () use ($target, $chatId, $passwordVerified) {
            // Serialize attempts by this chat on the generated account's unique email row.
            $generated = User::where('email', self::generatedEmail($chatId))->lockForUpdate()->first();
            $account = User::lockForUpdate()->find($target->id);
            if (!$account || $account->token !== $target->token) {
                return '❌ توکن نامعتبر است.';
            }
            if ($account->banned) {
                return '⛔ این حساب مسدود شده است.';
            }
            if (($account->is_admin || $account->is_staff)
                && (!$passwordVerified || $account->password !== $target->password)) {
                return self::PRIVILEGED_MESSAGE;
            }
            if ($account->telegram_id && (int) $account->telegram_id !== $chatId) {
                return '❌ این حساب قبلاً به حساب تلگرام دیگری متصل شده است. ابتدا اتصال قبلی را قطع کنید.';
            }

            $current = self::userForChat($chatId);
            if ($current && $current->id !== $account->id && (!$generated || $current->id !== $generated->id)) {
                return "❌ این تلگرام به حساب دیگری متصل است. ابتدا /unbind را بفرستید.";
            }
            if ($generated && $generated->id !== $account->id && (int) $generated->telegram_id === $chatId) {
                $generated->update(['telegram_id' => null, 'bot_step' => null, 'bot_data' => null]);
            }
            $account->update(['telegram_id' => $chatId]);
            return null;
        }, 3);
    }
}
