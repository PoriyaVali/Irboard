<?php

namespace Tests\Feature;

use App\Jobs\DeleteTelegramNoticeJob;
use App\Jobs\SendTelegramJob;
use App\Services\Telegram\TelegramNotice;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TelegramNoticeTest extends TestCase
{
    private const TOKEN = '123456:test-token';
    private const CHAT_ID = 64011;
    private const NOTICE_ID = 82;

    protected function setUp(): void
    {
        parent::setUp();
        config(['v2board.telegram_bot_token' => self::TOKEN]);
        Http::fake([
            'https://api.telegram.org/*/sendMessage' => Http::response([
                'ok' => true, 'result' => ['message_id' => self::NOTICE_ID],
            ]),
            'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => true]),
        ]);
        Bus::fake([DeleteTelegramNoticeJob::class]);
    }

    public function testTheNoticeRemainsUntilItsOwnerAcknowledgesItAndOnlyThatMessageIsDeleted(): void
    {
        (new SendTelegramJob(self::CHAT_ID, 'وضعیت پرداخت به‌روز شد.'))->handle();
        Http::assertSent(function (Request $request) {
            $keyboard = json_decode($request['reply_markup'], true)['inline_keyboard'];
            return str_ends_with($request->url(), '/sendMessage')
                && $keyboard[0][0] === ['text' => 'دیدم', 'callback_data' => TelegramNotice::CALLBACK];
        });
        Bus::assertNotDispatched(DeleteTelegramNoticeJob::class);
        $this->assertCount(0, $this->deletions());

        $acknowledgedAt = now()->startOfSecond()->addMilliseconds(250);
        $this->travelTo($acknowledgedAt);
        $this->acknowledge();
        $this->acknowledge();
        Bus::assertDispatchedTimes(DeleteTelegramNoticeJob::class, 1);
        $job = Bus::dispatched(DeleteTelegramNoticeJob::class)->sole();
        $this->assertEquals($acknowledgedAt->copy()->addSeconds(2)->ceilSecond(), $job->delay);
        $this->assertSame('redis', $job->connection);
        $this->assertSame('send_telegram', $job->queue);
        $this->assertCount(0, $this->deletions());

        $job->handle();
        $deletions = $this->deletions();
        $this->assertCount(1, $deletions);
        $this->assertSame(['chat_id' => self::CHAT_ID, 'message_id' => self::NOTICE_ID], $deletions[0][0]->data());
        $job->handle();
        $this->assertCount(1, $this->deletions());
    }

    public function testAnotherChatAnUnknownMessageAndGroupCallbacksCannotQueueDeletion(): void
    {
        TelegramNotice::send(self::CHAT_ID, 'اعلان');
        $this->acknowledge(self::CHAT_ID + 1);
        $this->acknowledge(self::CHAT_ID, self::NOTICE_ID - 1);
        $this->acknowledge(self::CHAT_ID, self::NOTICE_ID, 'group');
        Bus::assertNotDispatched(DeleteTelegramNoticeJob::class);
        $this->assertCount(0, $this->deletions());
    }

    public function testAnUnviewedNoticeIsKeptWhenTheDeletionWindowExpires(): void
    {
        TelegramNotice::send(self::CHAT_ID, 'اعلان قدیمی');
        $this->travel(49)->hours();
        $this->acknowledge();
        Bus::assertNotDispatched(DeleteTelegramNoticeJob::class);
        $this->assertCount(0, $this->deletions());
    }

    public function testTheWorkerDoesNotUseAReplacementBotsToken(): void
    {
        TelegramNotice::send(self::CHAT_ID, 'اعلان');
        $this->acknowledge();
        $job = Bus::dispatched(DeleteTelegramNoticeJob::class)->sole();
        config(['v2board.telegram_bot_token' => '765432:test-token']);
        $job->handle();
        $this->assertCount(0, $this->deletions());
    }

    private function acknowledge(int $chatId = self::CHAT_ID, int $messageId = self::NOTICE_ID, string $chatType = 'private'): void
    {
        $this->postJson('/api/v1/guest/telegram/webhook?access_token=' . md5(self::TOKEN), [
            'callback_query' => [
                'id' => uniqid('notice-'),
                'from' => ['id' => $chatId],
                'data' => TelegramNotice::CALLBACK,
                'message' => [
                    'chat' => ['type' => $chatType, 'id' => $chatId],
                    'message_id' => $messageId,
                    'text' => 'اعلان',
                ],
            ],
        ], ['User-Agent' => 'TelegramBot'])->assertOk();
    }

    private function deletions(): Collection
    {
        return Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/deleteMessage'))->values();
    }
}
