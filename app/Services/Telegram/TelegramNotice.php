<?php

namespace App\Services\Telegram;

use App\Jobs\DeleteTelegramNoticeJob;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class TelegramNotice
{
    public const CALLBACK = 'notice_seen';
    private const LIFETIME = 48 * 60 * 60;

    public static function send(int $chatId, string $text, string $parseMode = '', array $buttons = [], ?string $token = null): void
    {
        $token = $token ?? (string) config('v2board.telegram_bot_token');
        if ($token === '') {
            return;
        }

        if ($chatId > 0) {
            $buttons[] = [['text' => 'دیدم', 'callback_data' => self::CALLBACK]];
        }
        $payload = ['chat_id' => $chatId, 'text' => $text, 'disable_web_page_preview' => true];
        if ($buttons) {
            $payload['reply_markup'] = json_encode(['inline_keyboard' => $buttons], JSON_UNESCAPED_UNICODE);
        }
        if ($parseMode !== '') {
            $payload['parse_mode'] = $parseMode;
        }

        $url = "https://api.telegram.org/bot{$token}/sendMessage";
        try {
            $response = Http::timeout(5)->post($url, $payload);
            if ($response->status() === 400 && $parseMode !== ''
                && stripos((string) $response->json('description'), 'parse entities') !== false) {
                unset($payload['parse_mode']);
                if ($parseMode === 'HTML') {
                    $payload['text'] = html_entity_decode(strip_tags($text), ENT_QUOTES, 'UTF-8');
                }
                $response = Http::timeout(5)->post($url, $payload);
            }
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            throw new RuntimeException('Telegram notice delivery unavailable.');
        }

        $messageId = (int) $response->json('result.message_id');
        if (!$response->successful() || !$response->json('ok')) {
            throw new RuntimeException('Telegram notice delivery rejected (HTTP ' . $response->status() . ').');
        }
        if ($chatId > 0 && $messageId > 0) {
            // The notice is now below the menu; the menu's next render moves under it.
            TelegramChatTail::note(TelegramChatTail::bot($token), $chatId, $messageId);
            try {
                Cache::put(self::key(hash('sha256', $token), $chatId, $messageId), true, self::LIFETIME);
            } catch (Throwable $e) {
                // The notice was already delivered. Do not retry the send.
                Log::warning('Telegram notice could not be registered for dismissal', ['exception' => get_class($e)]);
            }
        }
    }

    public static function acknowledge(string $token, int $chatId, int $messageId): bool
    {
        $bot = hash('sha256', $token);
        $key = self::key($bot, $chatId, $messageId);
        try {
            if ($messageId <= 0 || !Cache::has($key)) {
                return false;
            }
            if (Cache::add($key . ':queued', true, self::LIFETIME)) {
                try {
                    // Redis schedules by whole seconds. Round up so the notice is visible for at least two seconds.
                    $deleteAt = now()->addSeconds(2)->ceilSecond();
                    Bus::dispatch((new DeleteTelegramNoticeJob($chatId, $messageId, $bot))->delay($deleteAt));
                } catch (Throwable $e) {
                    Cache::forget($key . ':queued');
                    throw $e;
                }
            }
            return true;
        } catch (Throwable $e) {
            Log::warning('Telegram notice dismissal could not be queued', ['exception' => get_class($e)]);
            return false;
        }
    }

    public static function key(string $bot, int $chatId, int $messageId): string
    {
        return "telegram:notice:{$bot}:{$chatId}:{$messageId}";
    }
}
