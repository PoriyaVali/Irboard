<?php

namespace Tests\Feature;

use App\Models\CardPayment;
use App\Models\Order;
use App\Models\User;
use App\Services\CardPaymentService;
use App\Services\OrderService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Concerns\PanelFixtures;
use Tests\TestCase;

/** What an admin's decision on a card transfer does with the money, and what it tells both sides. */
class CardPaymentDecisionTest extends TestCase
{
    use PanelFixtures;

    private const CUSTOMER = 5101;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPanel();
        config(['v2board.telegram_bot_token' => 'decision-test-token']);
        Http::fake(['*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
    }

    /** An order of 100,000 whose customer says the money was sent from card to card. */
    private function claimed(array $order = [], array $user = []): CardPayment
    {
        $user = $this->makeUser($user + ['telegram_id' => self::CUSTOMER]);
        $order = $this->makeOrder($user, $order + ['plan_id' => $this->makePlan()->id]);
        return CardPayment::create([
            'order_id' => $order->id, 'trade_no' => $order->trade_no, 'user_id' => $user->id,
            'expected_amount' => $order->total_amount, 'status' => CardPayment::STATUS_CLAIMED,
            'card_number' => '6037000000000000', 'card_holder' => 'نمونه', 'amount_fingerprint' => 'test',
            'expires_at' => time() + 1800, 'claimed_at' => time(),
        ]);
    }

    private function verify(CardPayment $payment, ?int $arrived): array
    {
        $service = new CardPaymentService();
        return $arrived === null ? $service->verifyFull($payment, 1) : $service->verifyWithDifferentAmount($payment, $arrived, 1);
    }

    private function balance(CardPayment $payment): int
    {
        return (int)User::find($payment->user_id)->balance;
    }

    /** The last text the bot sent to the customer. */
    private function told(): string
    {
        return Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/sendMessage')
            && (int)$request['chat_id'] === self::CUSTOMER)->last()[0]['text'];
    }

    /** @dataProvider amounts */
    public function testATransferForAnOrderPaidAnotherWayGoesToTheWalletOnce(?int $arrived, string $status, int $orderStatus = 3): void
    {
        $payment = $this->claimed();
        $stale = CardPayment::find($payment->id);
        // The customer paid at the bank as well, while the transfer waited for its admin.
        $this->assertTrue((new OrderService(Order::find($payment->order_id)))->paid('314159265'));
        $order = Order::find($payment->order_id);
        $this->assertSame(3, (int)$order->status);
        $order->update(['status' => $orderStatus]);

        $result = $this->verify($payment, $arrived);

        $this->assertTrue($result['success'], $result['message']);
        $money = $arrived ?? 100000;
        $this->assertSame($money, $this->balance($payment));
        $payment->refresh();
        $this->assertSame([$status, $money, $money], [$payment->status, (int)$payment->actual_amount, (int)$payment->wallet_amount]);
        $this->assertSame([$orderStatus, '314159265'], [(int)$order->fresh()->status, $order->fresh()->callback_no]);
        foreach ([$result['message'], $this->told()] as $text) {
            $this->assertStringContainsString('از راه دیگری پرداخت شده بود', $text);
            $this->assertStringContainsString('کیف پول', $text);
        }
        $this->assertStringContainsString(number_format($money) . ' تومان', $this->told());
        foreach ([null, 900000] as $again) {
            $this->assertFalse($this->verify(clone $stale, $again)['success']);
        }
        $this->assertSame($money, $this->balance($payment), 'credited once');
    }

    public function amounts(): array
    {
        return [
            'all of it' => [null, CardPayment::STATUS_VERIFIED_FULL],
            'all of it, typed' => [100000, CardPayment::STATUS_VERIFIED_FULL],
            'the plan it bought was changed since' => [null, CardPayment::STATUS_VERIFIED_FULL, 4],
            'more' => [130000, CardPayment::STATUS_VERIFIED_EXCESS],
            'less' => [60000, CardPayment::STATUS_VERIFIED_PARTIAL],
        ];
    }

    public function testAnOrderAnAdminOpenedByHandWasOpenedForThisTransfer(): void
    {
        foreach ([[null, 0], [130000, 30000]] as [$arrived, $balance]) {
            $payment = $this->claimed();
            $this->assertTrue((new OrderService(Order::find($payment->order_id)))->paid('manual_operation'));

            $result = $this->verify($payment, $arrived);

            $this->assertTrue($result['success']);
            $this->assertSame($balance, $this->balance($payment));
            $this->assertStringContainsString('فعال شد', $this->told());
        }
    }

    public function testATransferForAnOrderCancelledBeforeIsNotCalledAnOpenedOrder(): void
    {
        foreach ([[null, 100000], [130000, 130000]] as [$arrived, $money]) {
            $payment = $this->claimed(['balance_amount' => 25000]);
            $this->assertTrue((new OrderService(Order::find($payment->order_id)))->cancel(true));

            $result = $this->verify($payment, $arrived);

            $this->assertTrue($result['success']);
            $this->assertSame(4, (int)Order::find($payment->order_id)->status);
            $this->assertSame(25000 + $money, $this->balance($payment));
            foreach ([$result['message'], $this->told()] as $text) {
                $this->assertStringContainsString('لغو شده بود', $text);
                $this->assertStringContainsString('کیف پول', $text);
                $this->assertStringNotContainsString('فعال شد', $text);
            }
            $this->assertStringContainsString(number_format($money) . ' تومان', $this->told());
        }
    }

    public function testTheBotTellsTheAdminWhatBecameOfTheMoney(): void
    {
        $this->createInstallTables(['v2_bot_texts']);
        $admin = $this->makeUser(['telegram_id' => 5102, 'is_admin' => 1]);
        $payment = $this->claimed();
        $this->assertTrue((new OrderService(Order::find($payment->order_id)))->paid('314159265'));

        $this->postJson('/api/v1/guest/telegram/webhook?access_token=' . md5('decision-test-token'), ['callback_query' => [
            'id' => 'tap', 'data' => 'card_verify_full_' . $payment->id, 'from' => ['id' => $admin->telegram_id],
            'message' => ['chat' => ['id' => $admin->telegram_id, 'type' => 'private'], 'message_id' => 200, 'text' => 'رسید'],
        ]])->assertOk();

        $this->assertSame(100000, $this->balance($payment));
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/answerCallbackQuery')
            && str_contains($request['text'], 'کیف پول') && mb_strlen($request['text']) <= 200);
    }
}
