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
