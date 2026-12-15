<?php

namespace App\Services\Telegram;

use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * The newest messages known in a private chat with the bot.
 *
 * Telegram numbers the messages of a private chat in one sequence for both
 * sides, so a menu whose id is lower than a message still in the chat is no
 * longer at the bottom. Notices, files and the user's own messages push it up
 * until the user thinks the bot stopped answering. Deleted messages are
 * forgotten, so dismissing a notice puts the menu back at the bottom.
 *
 * Best effort: a message sent by code that does not report here only means the
 * menu is edited where it is, as before.
 */
final class TelegramChatTail
{
    private const TTL = 30 * 86400;
    private const KEEP = 32;

    public static function note(string $bot, int $chatId, int $messageId): void
    {
        if ($chatId <= 0 || $messageId <= 0) {
            return;
        }
        self::change($bot, $chatId, function (array $ids) use ($messageId) {
            $ids[] = $messageId;
            return $ids;
        });
    }

    public static function forget(string $bot, int $chatId, int $messageId): void
    {
        if ($chatId <= 0 || $messageId <= 0) {
            return;
        }
        self::change($bot, $chatId, fn (array $ids) => array_diff($ids, [$messageId]));
    }

    /** Whether a message newer than [messageId] is still in the chat. */
    public static function hasNewerThan(string $bot, int $chatId, int $messageId): bool
    {
        try {
            $ids = Cache::get(self::key($bot, $chatId), []);
        } catch (Throwable $e) {
            return false;
        }
        return is_array($ids) && $ids && max($ids) > $messageId;
    }

    public static function bot(string $token): string
    {
        return hash('sha256', $token);
    }

    private static function key(string $bot, int $chatId): string
    {
        return "telegram:chat-tail:{$bot}:{$chatId}";
    }

    private static function change(string $bot, int $chatId, callable $change): void
    {
        $key = self::key($bot, $chatId);
        $write = function () use ($key, $change) {
            $ids = Cache::get($key, []);
            $ids = array_values(array_unique(array_map('intval', $change(is_array($ids) ? $ids : []))));
            sort($ids);
            Cache::put($key, array_slice($ids, -self::KEEP), self::TTL);
        };
        try {
            // Two updates of one chat can run at once (a notice job and a webhook).
            Cache::lock($key . ':lock', 5)->block(2, $write);
        } catch (Throwable $e) {
            try {
                $write();
            } catch (Throwable $e) {
                // Cosmetic: never let menu placement break a delivery.
            }
        }
    }
}
