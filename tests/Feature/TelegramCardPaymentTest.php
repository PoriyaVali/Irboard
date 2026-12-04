<?php

namespace Tests\Feature;

use App\Models\BotSetting;
use App\Models\CardPayment;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Concerns\PanelFixtures;
use Tests\TestCase;

class TelegramCardPaymentTest extends TestCase
{
    use PanelFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPanel();
        $this->createInstallTables(['v2_bot_texts']);
        config(['v2board.telegram_bot_token' => 'card-test-token']);
    }

    private function payment(User $user, array $attributes = []): CardPayment
    {
        $order = $this->makeOrder($user);

        return CardPayment::create(array_replace([
            'order_id' => $order->id,
            'user_id' => $user->id,
            'trade_no' => $order->trade_no,
            'status' => CardPayment::STATUS_PENDING,
            'expected_amount' => 100000,
            'card_number' => '6037000000000000',
            'card_holder' => 'نمونه',
            'amount_fingerprint' => 'test',
            'expires_at' => time() + 1800,
        ], $attributes));
    }

    private function sendUpdate(array $update): void
    {
        $url = '/api/v1/guest/telegram/webhook?access_token=' . md5('card-test-token');
        $this->postJson($url, $update)->assertOk();
    }

    private function sendPhoto(User $user, CardPayment $payment): void
    {
        $user->update([
            'bot_step' => 'waiting_card_receipt',
            'bot_data' => json_encode(['trade_no' => $payment->trade_no, 'payment_id' => $payment->id]),
        ]);
        $this->sendUpdate(['message' => [
            'chat' => ['id' => $user->telegram_id, 'type' => 'private'],
            'from' => ['id' => $user->telegram_id],
            'photo' => [['file_id' => 'receipt-file-id']],
        ]]);
    }

    private function tapNotification(User $admin, string $action): void
    {
        $this->sendUpdate(['callback_query' => [
            'id' => 'admin-callback',
            'data' => $action,
            'from' => ['id' => $admin->telegram_id],
            'message' => [
                'chat' => ['id' => $admin->telegram_id, 'type' => 'private'],
                'message_id' => 200,
                'caption' => 'رسید پرداخت کارت به کارت',
                'photo' => [['file_id' => 'receipt-file-id']],
            ],
        ]]);
    }

    public function testTheBotRejectsAnExpiredReceiptBeforeTheExpiryJobRuns(): void
    {
        Http::fake(['*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
        $user = $this->makeUser(['telegram_id' => 101]);
        $payment = $this->payment($user, ['expires_at' => time() - 10]);

        $this->sendPhoto($user, $payment);

        $this->assertSame(CardPayment::STATUS_PENDING, $payment->fresh()->status);
        $this->assertNull($payment->fresh()->receipt_file_id);
        $this->assertNull($user->fresh()->bot_step);
        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/sendPhoto'));
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'مهلت پرداخت به پایان رسیده است')
            && str_contains($request['reply_markup'], 'order_view_' . $payment->trade_no));
    }

    public function testAValidReceiptStaysRecordedWhenTelegramCannotNotifyTheAdmin(): void
    {
        Http::fake([
            '*/sendPhoto' => Http::response(['ok' => false, 'description' => 'Too Many Requests'], 429),
            '*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]]),
        ]);
        $this->makeUser(['telegram_id' => 102, 'is_admin' => 1]);
        BotSetting::set('notify_all_admins', '1');
        $user = $this->makeUser(['telegram_id' => 103]);
        $payment = $this->payment($user);

        $this->sendPhoto($user, $payment);

        $this->assertSame(CardPayment::STATUS_CLAIMED, $payment->fresh()->status);
        $this->assertSame('receipt-file-id', $payment->fresh()->receipt_file_id);
        $this->assertCount(1, Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/sendPhoto')));
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'رسید ثبت شد')
            && str_contains($request['reply_markup'], 'order_view_' . $payment->trade_no));
    }

    public function testAnAdminMustEnterAPositiveWholeAmountAndCanUsePersianDigits(): void
    {
        Http::fake(['*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
        $admin = $this->makeUser(['telegram_id' => 104, 'is_admin' => 1]);
        $customer = $this->makeUser();
        $payment = $this->payment($customer, ['status' => CardPayment::STATUS_CLAIMED]);
        $this->tapNotification($admin, 'card_verify_diff_' . $payment->id);

        foreach (['-50000', '5000.0', '50 تومان', '2147483648', '۰'] as $invalid) {
            $this->sendUpdate(['message' => [
                'chat' => ['id' => $admin->telegram_id, 'type' => 'private'],
                'from' => ['id' => $admin->telegram_id], 'text' => $invalid,
            ]]);
            $this->assertSame(CardPayment::STATUS_CLAIMED, $payment->fresh()->status, $invalid);
            $this->assertSame('card_diff_amount', $admin->fresh()->bot_step, $invalid);
        }

        $this->sendUpdate(['message' => [
            'chat' => ['id' => $admin->telegram_id, 'type' => 'private'],
            'from' => ['id' => $admin->telegram_id], 'text' => '۵۰٬۰۰۰',
        ]]);

        $this->assertSame(CardPayment::STATUS_VERIFIED_PARTIAL, $payment->fresh()->status);
        $this->assertSame(50000, (int) $payment->fresh()->actual_amount);
        $this->assertSame(50000, (int) $customer->fresh()->balance);
        $this->assertNull($admin->fresh()->bot_step);
    }

    public function testRejectionEditsTheNotificationForTheAdminWhoTappedIt(): void
    {
        Http::fake(['*' => Http::response(['ok' => true])]);
        $firstAdmin = $this->makeUser(['telegram_id' => 105, 'is_admin' => 1]);
        $secondAdmin = $this->makeUser(['telegram_id' => 106, 'is_admin' => 1]);
        $payment = $this->payment($this->makeUser(), [
            'status' => CardPayment::STATUS_CLAIMED,
            'telegram_chat_id' => $firstAdmin->telegram_id,
            'telegram_message_id' => 100,
        ]);

        $this->tapNotification($secondAdmin, 'card_reject_' . $payment->id);
        $this->tapNotification($secondAdmin, 'card_confirm_reject_' . $payment->id . '_no_deposit');

        $this->assertSame(CardPayment::STATUS_REJECTED, $payment->fresh()->status);
        $edits = Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/editMessageReplyMarkup'));
        $this->assertCount(2, $edits);
        foreach ($edits as [$request]) {
            $this->assertSame(106, $request['chat_id']);
            $this->assertSame(200, $request['message_id']);
        }
    }
}
