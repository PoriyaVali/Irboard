<?php

namespace Tests\Feature;

use App\Models\CardPayment;
use App\Services\CardPaymentService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Concerns\PanelFixtures;
use Tests\TestCase;

class TelegramPaymentNoticeTest extends TestCase
{
    use PanelFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPanel();
        config(['v2board.telegram_bot_token' => 'payment-notice-test-token']);
        Cache::put('telegram_bot_username', 'IrboardTestBot', 60);
    }

    /** @dataProvider gatewayOutcomes */
    public function testTheGatewayResultPageAlsoSendsADismissibleTelegramNotice(int $status, string $title): void
    {
        Http::fake(['*' => Http::response(['ok' => true, 'result' => ['message_id' => 100]])]);
        $user = $this->makeUser(['telegram_id' => 47001]);
        $order = $this->makeOrder($user, ['status' => $status, 'source' => 'telegram']);

        $this->post('/payment/notify/Card2Card/' . $order->trade_no)
            ->assertOk()->assertSee($title);

        $this->assertDismissibleNotice(47001, $title, $order->trade_no);
    }

    public function gatewayOutcomes(): array
    {
        return [
            'confirmed' => [3, 'پرداخت موفق'],
            'cancelled' => [2, 'پرداخت ناموفق'],
        ];
    }

    public function testTheGatewayResultRemainsAvailableIfTelegramRejectsTheNotice(): void
    {
        Http::fake(['*' => Http::response(['ok' => false], 403)]);
        $user = $this->makeUser(['telegram_id' => 47002]);
        $order = $this->makeOrder($user, ['status' => 3, 'source' => 'telegram']);

        $this->post('/payment/notify/Card2Card/' . $order->trade_no)
            ->assertOk()->assertSee('پرداخت موفق');

        $this->assertSame(3, (int) $order->fresh()->status);
    }

    public function testTheCardPaymentDecisionSendsADismissibleCustomerNotice(): void
    {
        Http::fake(['*' => Http::response(['ok' => true, 'result' => ['message_id' => 100]])]);
        $user = $this->makeUser(['telegram_id' => 47003]);
        $admin = $this->makeUser(['is_admin' => 1]);
        $order = $this->makeOrder($user);
        $payment = CardPayment::create([
            'user_id' => $user->id,
            'order_id' => $order->id,
            'trade_no' => $order->trade_no,
            'status' => CardPayment::STATUS_CLAIMED,
            'expected_amount' => 100000,
            'card_number' => '6037000000000000',
            'card_holder' => 'نمونه',
            'amount_fingerprint' => 'test',
            'expires_at' => time() + 1800,
        ]);

        $result = (new CardPaymentService())->reject($payment, $admin->id, 'مبلغ اشتباه است');

        $this->assertTrue($result['success']);
        $this->assertSame(CardPayment::STATUS_REJECTED, $payment->fresh()->status);
        $this->assertDismissibleNotice(47003, 'پرداخت تأیید نشد', 'مبلغ اشتباه است');
    }

    /** Telegram refuses a whole message when an entity of its (old) Markdown is left open. */
    private function strictTelegram(): void
    {
        Http::fake(['*' => function (Request $request) {
            $text = preg_replace('/\\\\[_*`\[]/', '', $request['text'] ?? '');
            $open = preg_replace('/`[^`]*`|\*[^*]*\*|_[^_]*_/', '', $text);
            return ($request['parse_mode'] ?? '') === 'Markdown' && strpbrk($open, '_*`') !== false
                ? Http::response(['ok' => false, 'error_code' => 400, 'description' =>
                    "Bad Request: can't parse entities: Can't find end of the entity starting at byte offset 208"], 400)
                : Http::response(['ok' => true, 'result' => ['message_id' => 100]]);
        }]);
    }

    /** @dataProvider addresses */
    public function testTheAdminHearsOfATransferWhateverTheAddressOfItsCustomer(string $email): void
    {
        $this->strictTelegram();
        \App\Models\BotSetting::set('notify_all_admins', '1');
        $this->makeUser(['is_admin' => 1, 'telegram_id' => 47010]);
        $user = $this->makeUser(['email' => $email]);
        $payment = $this->claimed($user);

        $this->assertTrue((new CardPaymentService())->sendAdminNotification($payment));

        $this->assertSame([100, 47010], [(int)$payment->fresh()->telegram_message_id, (int)$payment->fresh()->telegram_chat_id]);
        [$request, $response] = Http::recorded()->last();
        $this->assertTrue($response->json('ok'));
        $this->assertStringContainsString($email, $request['text']);
        $this->assertStringContainsString('card_verify_full_' . $payment->id, $request['reply_markup']);
    }

    public function addresses(): array
    {
        return [['plain@example.com'], ['ali_reza@example.com'], ['a_b_c@example.com'], ['odd`one_x*y@example.com']];
    }

    public function testARejectionIsWrittenIntoTheRequestWhateverTheAdminTyped(): void
    {
        $this->strictTelegram();
        foreach (['واریزی مشاهده نشد', 'شماره_پیگیری غلط بود', '*مبلغ* [کمتر', 'کد `x'] as $reason) {
            $payment = $this->claimed($this->makeUser());
            $payment->update(['telegram_message_id' => 100, 'telegram_chat_id' => 47010]);

            $this->assertTrue((new CardPaymentService())->reject($payment, 1, $reason)['success']);

            [$request, $response] = Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/editMessageText'))->last();
            $this->assertTrue($response->json('ok'), $reason);
            $this->assertStringContainsString($reason, $request['text']);
        }
    }

    private function claimed(\App\Models\User $user): CardPayment
    {
        $order = $this->makeOrder($user);
        return CardPayment::create([
            'user_id' => $user->id, 'order_id' => $order->id, 'trade_no' => $order->trade_no,
            'status' => CardPayment::STATUS_CLAIMED, 'expected_amount' => 100000, 'claimed_at' => time(),
            'card_number' => '6037000000000000', 'card_holder' => 'نمونه', 'amount_fingerprint' => 'test',
            'expires_at' => time() + 1800,
        ]);
    }

    private function assertDismissibleNotice(int $chatId, string $title, string $detail): void
    {
        Http::assertSent(function (Request $request) use ($chatId, $title, $detail): bool {
            if (!str_ends_with($request->url(), '/sendMessage')
                || (int) $request['chat_id'] !== $chatId
                || !str_contains($request['text'], $title)
                || !str_contains($request['text'], $detail)) {
                return false;
            }
            $markup = json_decode($request['reply_markup'] ?? '{}', true);
            return in_array('notice_seen', array_column(array_merge(...($markup['inline_keyboard'] ?? [])), 'callback_data'), true);
        });
        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/deleteMessage'));
    }
}
