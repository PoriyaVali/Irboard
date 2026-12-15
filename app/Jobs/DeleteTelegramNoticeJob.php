<?php

namespace App\Jobs;

use App\Services\Telegram\TelegramChatTail;
use App\Services\Telegram\TelegramNotice;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class DeleteTelegramNoticeJob implements ShouldQueue
{
    use InteractsWithQueue, Queueable;

    public int $tries = 4;
    public int $timeout = 10;
    public int $backoff = 3;

    public function __construct(public int $chatId, public int $messageId, public string $bot)
    {
        // The sync driver ignores delays. Horizon already serves this Redis queue.
        $this->onConnection('redis')->onQueue('send_telegram');
    }

    public function handle(): void
    {
        $key = TelegramNotice::key($this->bot, $this->chatId, $this->messageId);
        $token = (string) config('v2board.telegram_bot_token');
        if (!hash_equals($this->bot, hash('sha256', $token)) || !Cache::has($key)) {
            Cache::forget($key . ':queued');
            return;
        }

        try {
            $response = Http::timeout(5)->post("https://api.telegram.org/bot{$token}/deleteMessage", [
                'chat_id' => $this->chatId,
                'message_id' => $this->messageId,
            ]);
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            throw new RuntimeException('Telegram notice deletion unavailable.');
        }

        if ($response->status() === 429) {
            $this->release(max(1, (int) $response->json('parameters.retry_after', 3)));
            return;
        }
        if ($response->serverError()) {
            throw new RuntimeException('Telegram notice deletion temporarily rejected.');
        }
        if (!$response->json('ok')) {
            Log::warning('Telegram notice deletion rejected', ['status' => $response->status()]);
        }
        // Deleted (or already gone): it no longer pushes the menu up from below.
        if ($response->json('ok') || stripos((string) $response->json('description'), 'not found') !== false) {
            TelegramChatTail::forget($this->bot, $this->chatId, $this->messageId);
        }
        Cache::forget($key);
        Cache::forget($key . ':queued');
    }

    public function failed(): void
    {
        Cache::forget(TelegramNotice::key($this->bot, $this->chatId, $this->messageId) . ':queued');
    }
}
