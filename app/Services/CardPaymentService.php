<?php

namespace App\Services;

use App\Models\CardPayment;
use App\Models\Order;
use App\Models\User;
use App\Models\Payment;
use App\Services\Telegram\TelegramChatTail;
use App\Services\Telegram\TelegramNotice;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\DB;

class CardPaymentService
{
    protected $telegramToken;
    protected $adminChatId;

    public function __construct()
    {
        $this->telegramToken = config('v2board.telegram_bot_token');
        
        // دریافت chat_id ادمین از تنظیمات gateway
        $payment = Payment::where('payment', 'Card2Card')
            ->where('enable', 1)
            ->first();
        
        if ($payment && isset($payment->config['telegram_admin_id'])) {
            $this->adminChatId = $payment->config['telegram_admin_id'];
        }
    }

    /**
     * ارسال نوتیفیکیشن به ادمین
     */
    private function getAdminChatIds(): array
    {
        if (\App\Models\BotSetting::getBool('notify_all_admins', false)) {
            return \App\Models\User::where('is_admin', 1)
                ->whereNotNull('telegram_id')
                ->pluck('telegram_id')
                ->map(function ($v) { return (string) $v; })
                ->filter()
                ->unique()
                ->values()
                ->all();
        }
        return $this->adminChatId ? [$this->adminChatId] : [];
    }

    public function sendAdminNotification(CardPayment $cardPayment): bool
    {
        $targets = $this->getAdminChatIds();
        if (empty($this->telegramToken) || empty($targets)) {
            Log::channel('payment')->warning('Telegram config missing for card payment notification');
            return false;
        }

        $user = User::find($cardPayment->user_id);
        $order = Order::find($cardPayment->order_id);

        $amountToman = number_format($cardPayment->expected_amount);
        $claimedAt = date('Y-m-d H:i:s', $cardPayment->claimed_at);
        $createdAt = date('Y-m-d H:i:s', $cardPayment->created_at);
        
        // محاسبه فاصله زمانی
        $diffSeconds = $cardPayment->claimed_at - $cardPayment->created_at;
        $diffMinutes = floor($diffSeconds / 60);
        $diffSecondsRem = $diffSeconds % 60;

        // هشدارها
        $warnings = [];
        if ($cardPayment->duplicate_warning) {
            $warnings[] = "⚠️ واریز مشابه در 10 دقیقه اخیر وجود دارد!";
        }

        $warningText = empty($warnings) ? "✅ بدون هشدار" : implode("\n", $warnings);

        $text = "💳 *درخواست تأیید پرداخت کارت به کارت*\n";
        $text .= "━━━━━━━━━━━━━━━━━━━━━\n\n";
        $text .= "🔢 شماره سفارش: `{$cardPayment->trade_no}`\n";
        $text .= "👤 کاربر: `" . ($user->email ?? 'نامشخص') . "`\n";
        $text .= "📱 شناسه کاربر: `{$cardPayment->user_id}`\n\n";
        $text .= "💰 مبلغ سفارش: *{$amountToman} تومان*\n";
        $text .= $cardPayment->tracking_number
            ? "🏦 شماره پیگیری: `{$cardPayment->tracking_number}`\n"
            : "🏦 شماره پیگیری: — (در تصویر رسید)\n";
        if (!empty($cardPayment->receipt_file_id)) {
            $text .= "🧾 تصویر رسید: پیوست شد\n";
        }
        $text .= "\n";
        $text .= "⏰ زمان سفارش: {$createdAt}\n";
        $text .= "⏰ زمان ادعا: {$claimedAt}\n";
        $text .= "⏳ فاصله: {$diffMinutes} دقیقه و {$diffSecondsRem} ثانیه\n\n";
        $text .= "📋 وضعیت:\n{$warningText}\n";
        $text .= "━━━━━━━━━━━━━━━━━━━━━\n";

        $keyboard = [
            'inline_keyboard' => [
                [
                    [
                        'text' => '✅ تأیید کامل',
                        'callback_data' => "card_verify_full_{$cardPayment->id}"
                    ]
                ],
                [
                    [
                        'text' => '💰 تأیید با مبلغ متفاوت',
                        'callback_data' => "card_verify_diff_{$cardPayment->id}"
                    ]
                ],
                [
                    [
                        'text' => '❌ رد کردن',
                        'callback_data' => "card_reject_{$cardPayment->id}"
                    ]
                ]
            ]
        ];

        $sentAny = false;
        $firstMsg = null;
        $firstChat = null;
        foreach ($targets as $cid) {
            try {
                $response = $this->postMarkdown('sendMessage', [
                    'chat_id' => $cid,
                    'text' => $text,
                    'reply_markup' => json_encode($keyboard)
                ]);
                $result = $response->json();
                if ($response->successful() && isset($result['result']['message_id'])) {
                    TelegramChatTail::note(TelegramChatTail::bot((string) $this->telegramToken), (int) $cid, (int) $result['result']['message_id']);
                    if ($firstMsg === null) {
                        $firstMsg = $result['result']['message_id'];
                        $firstChat = $cid;
                    }
                    $sentAny = true;
                    // The receipt under the request it belongs to.
                    $this->sendReceiptPhoto($cardPayment, $cid, $result['result']['message_id']);
                } else {
                    Log::channel('payment')->error('Failed to send admin notification', [
                        'payment_id' => $cardPayment->id,
                        'chat_id' => $cid,
                        'response' => $result
                    ]);
                }
            } catch (\Exception $e) {
                Log::channel('payment')->error('Telegram API error', [
                    'payment_id' => $cardPayment->id,
                    'chat_id' => $cid,
                    'error' => $e->getMessage()
                ]);
            }
        }
        if ($sentAny) {
            $cardPayment->telegram_message_id = $firstMsg;
            $cardPayment->telegram_chat_id = $firstChat;
            $cardPayment->save();
            Log::channel('payment')->info('Admin notification sent', [
                'payment_id' => $cardPayment->id,
                'message_id' => $firstMsg
            ]);
            return true;
        }
        return false;
    }

    /**
     * A receipt the user sent from the app or the site, as a photo to [chatId]
     * (under [replyTo] when given). Receipts sent through the bot are already
     * in the admins' chat, so only stored ones are sent.
     */
    private function sendReceiptPhoto(CardPayment $cardPayment, $chatId, $replyTo = null): bool
    {
        if (!CardReceiptStore::isLocal($cardPayment->receipt_file_id)) {
            return false;
        }
        $image = CardReceiptStore::read($cardPayment->receipt_file_id);
        if ($image === null) {
            return false;
        }
        [$bytes, $mime] = $image;
        $ext = $mime === 'image/png' ? 'png' : ($mime === 'image/webp' ? 'webp' : 'jpg');
        try {
            $fields = [
                'chat_id' => $chatId,
                'caption' => "🧾 رسید سفارش {$cardPayment->trade_no}",
            ];
            if ($replyTo) {
                $fields['reply_to_message_id'] = $replyTo;
            }
            $response = Http::attach('photo', $bytes, "receipt.{$ext}")
                ->post("https://api.telegram.org/bot{$this->telegramToken}/sendPhoto", $fields);
            if ($response->json('ok') === true) {
                TelegramChatTail::note(TelegramChatTail::bot((string) $this->telegramToken), (int) $chatId, (int) $response->json('result.message_id'));
            }
            if (!$response->successful()) {
                Log::channel('payment')->warning('Receipt photo not sent', [
                    'payment_id' => $cardPayment->id,
                    'chat_id' => $chatId,
                    'response' => $response->json(),
                ]);
                return false;
            }
            return true;
        } catch (\Throwable $e) {
            Log::channel('payment')->warning('Receipt photo not sent', [
                'payment_id' => $cardPayment->id,
                'chat_id' => $chatId,
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * A receipt attached after the claim: to every admin chat, under the
     * request message where that chat has it.
     */
    public function sendReceiptToAdmins(CardPayment $cardPayment): bool
    {
        $targets = $this->getAdminChatIds();
        if (empty($this->telegramToken) || empty($targets)) {
            return false;
        }
        $sent = false;
        foreach ($targets as $cid) {
            $replyTo = (string)$cid === (string)$cardPayment->telegram_chat_id ? $cardPayment->telegram_message_id : null;
            $sent = $this->sendReceiptPhoto($cardPayment, $cid, $replyTo) || $sent;
        }
        return $sent;
    }

    /**
     * تأیید کامل پرداخت
     */
    public function verifyFull(CardPayment $cardPayment, int $adminId): array
    {
        return $this->verify($cardPayment, null, $adminId);
    }

    /**
     * تأیید با مبلغ متفاوت
     */
    public function verifyWithDifferentAmount(CardPayment $cardPayment, int $actualAmount, int $adminId): array
    {
        if ($actualAmount <= 0) {
            return ['success' => false, 'message' => 'مبلغ نامعتبر است'];
        }
        return $this->verify($cardPayment, $actualAmount, $adminId);
    }

    /** @param int|null $actualAmount what arrived; null for the amount of the order */
    private function verify(CardPayment $cardPayment, ?int $actualAmount, int $adminId): array
    {
        if (!in_array($cardPayment->status, [CardPayment::STATUS_CLAIMED, CardPayment::STATUS_EXPIRED])) {
            return ['success' => false, 'message' => 'وضعیت پرداخت نامعتبر است'];
        }

        DB::beginTransaction();
        try {
            // Decided again on the locked row: two admins (or one double tap)
            // acting on the same payment both passed the check above, and the
            // second one credited the wallet a second time.
            if (!$this->lockPending($cardPayment)) {
                DB::rollBack();
                return ['success' => false, 'message' => 'این پرداخت قبلاً پردازش شده است'];
            }
            $now = time();
            $expected = (int)$cardPayment->expected_amount;
            $arrived = $actualAmount ?? $expected;

            $outcome = $this->useTransfer($cardPayment, $arrived);

            $cardPayment->status = $arrived < $expected ? CardPayment::STATUS_VERIFIED_PARTIAL
                : ($arrived > $expected ? CardPayment::STATUS_VERIFIED_EXCESS : CardPayment::STATUS_VERIFIED_FULL);
            $cardPayment->actual_amount = $arrived;
            $cardPayment->verified_at = $now;
            $cardPayment->verified_by = $adminId;
            $cardPayment->updated_at = $now;
            $cardPayment->save();

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            Log::channel('payment')->error('Card payment verification failed', [
                'payment_id' => $cardPayment->id,
                'error' => $e->getMessage()
            ]);
            return ['success' => false, 'message' => 'خطا در تأیید: ' . $e->getMessage()];
        }

        Log::channel('payment')->info('Card payment verified', [
            'payment_id' => $cardPayment->id,
            'expected' => $expected,
            'actual' => $arrived,
            'outcome' => $outcome,
            'admin_id' => $adminId
        ]);

        [$message, $statusText] = $this->outcomeTexts($cardPayment, $outcome);

        // بروزرسانی پیام تلگرام
        $this->updateTelegramMessage($cardPayment, $statusText, $adminId);

        // اطلاع به کاربر
        $this->notifyUser($cardPayment, $outcome);

        return ['success' => true, 'message' => $message];
    }

    /**
     * Pay for the order with what arrived, in the transaction that settles the
     * transfer, and put the rest in the wallet. Returns what it came to:
     *
     * verified    - the order is open.
     * excess      - the order is open; what was over is in the wallet.
     * partial     - too little for the order, which is cancelled; it is in the
     *               wallet.
     * credited    - the order had been cancelled before and what it had taken
     *               given back, so paid() put its amount in the wallet instead
     *               of opening it (status 4).
     * paid_before - the order had been paid another way while the transfer
     *               waited for an admin. paid() answers true for such an order
     *               and does nothing: the customer had paid twice and had
     *               nothing for the second time. All of it is in the wallet.
     */
    private function useTransfer(CardPayment $cardPayment, int $arrived): string
    {
        $over = $arrived - (int)$cardPayment->expected_amount;
        // Locked before the user: CardPayment -> Order -> User, as everywhere.
        $order = Order::lockForUpdate()->find($cardPayment->order_id);
        $settled = $order && !in_array((int)$order->status, [0, 2], true);
        $wallet = $arrived;

        // An admin who opened the order by hand did so for this very transfer,
        // unless too little of it came.
        if ($settled && ($order->callback_no !== 'manual_operation' || $over < 0)) {
            $outcome = 'paid_before';
        } elseif ($over < 0) {
            // مبلغ کمتر → به کیف پول اضافه کن، سفارش کنسل
            // Through OrderService, which also gives back the part of the
            // order paid from the wallet (a no-op if it is already
            // cancelled - the expiry job may have done it).
            if ($order && (int)$order->status === 0) {
                (new OrderService($order))->cancel(true);
            }
            $outcome = 'partial';
        } else {
            // مبلغ بیشتر → سفارش فعال + مابقی به کیف پول
            if ($order && !(new OrderService($order))->paid($order->trade_no)) {
                throw new \RuntimeException('order could not be marked paid');
            }
            $wallet = $over;
            $outcome = $over > 0 ? 'excess' : 'verified';
            if ($order && !$settled && (int)$order->status === 4) {
                $outcome = 'credited';
            }
        }

        if ($wallet > 0) {
            if (!(new UserService())->addBalance((int)$cardPayment->user_id, $wallet)) {
                throw new \RuntimeException('wallet credit failed');
            }
            $cardPayment->wallet_amount = $wallet;
        }
        return $outcome;
    }

    /** What the admin who confirmed a transfer is told, and what the request in the admins' chat then says. */
    private function outcomeTexts(CardPayment $cardPayment, string $outcome): array
    {
        $wallet = $this->formatAmount((int)$cardPayment->wallet_amount);
        switch ($outcome) {
            case 'partial':
                return ["مبلغ {$wallet} به کیف پول اضافه شد. سفارش لغو شد.", "💰 واریز ناقص ({$wallet})"];
            case 'excess':
                return ["سفارش فعال شد. مبلغ اضافی {$wallet} به کیف پول اضافه شد.", '✅ تأیید + مابقی به کیف پول'];
            case 'credited':
                return [
                    'پرداخت تأیید شد. سفارش پیش از آن لغو شده بود؛ مبلغ به کیف پول کاربر اضافه شد.',
                    '✅ تأیید شد؛ سفارش لغو شده بود و مبلغ به کیف پول رفت',
                ];
            case 'paid_before':
                return [
                    'پرداخت تأیید شد. سفارش پیش از آن از راه دیگری پرداخت شده بود؛ مبلغ به کیف پول کاربر اضافه شد.',
                    '✅ تأیید شد؛ سفارش قبلاً پرداخت شده بود و مبلغ به کیف پول رفت',
                ];
            default:
                return ['پرداخت تأیید شد', '✅ تأیید شد'];
        }
    }

    /**
     * رد پرداخت
     */
    public function reject(CardPayment $cardPayment, int $adminId, string $reason = ''): array
    {
        if (!in_array($cardPayment->status, [CardPayment::STATUS_CLAIMED, CardPayment::STATUS_EXPIRED])) {
            return ['success' => false, 'message' => 'وضعیت پرداخت نامعتبر است'];
        }

        $now = time();

        DB::beginTransaction();
        try {
            if (!$this->lockPending($cardPayment)) {
                DB::rollBack();
                return ['success' => false, 'message' => 'این پرداخت قبلاً پردازش شده است'];
            }
            $cardPayment->status = CardPayment::STATUS_REJECTED;
            $cardPayment->verified_at = $now;
            $cardPayment->verified_by = $adminId;
            $cardPayment->reject_reason = $reason ?: 'واریز تأیید نشد';
            $cardPayment->updated_at = $now;
            $cardPayment->save();

            // کنسل کردن سفارش
            // Through OrderService, which gives back the wallet part of the
            // order; the bare status write kept it.
            $order = Order::find($cardPayment->order_id);
            if ($order && (int)$order->status === 0) {
                (new OrderService($order))->cancel();
            }
            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            Log::channel('payment')->error('Card payment reject failed', [
                'payment_id' => $cardPayment->id,
                'error' => $e->getMessage()
            ]);
            return ['success' => false, 'message' => 'خطا در رد پرداخت: ' . $e->getMessage()];
        }

        // بروزرسانی پیام تلگرام
        $this->updateTelegramMessage($cardPayment, '❌ رد شد: ' . ($reason ?: 'بدون دلیل'), $adminId);

        // اطلاع به کاربر
        $this->notifyUser($cardPayment, 'rejected');

        Log::channel('payment')->info('Card payment rejected', [
            'payment_id' => $cardPayment->id,
            'reason' => $reason,
            'admin_id' => $adminId
        ]);

        return ['success' => true, 'message' => 'پرداخت رد شد'];
    }

    /**
     * Lock the payment row inside the caller's transaction and confirm it is
     * still waiting for a decision. Refreshes the caller's model from it.
     */
    private function lockPending(CardPayment $cardPayment): bool
    {
        $locked = CardPayment::lockForUpdate()->find($cardPayment->id);
        if (!$locked || !in_array($locked->status, [CardPayment::STATUS_CLAIMED, CardPayment::STATUS_EXPIRED], true)) {
            return false;
        }
        $cardPayment->setRawAttributes($locked->getAttributes(), true);
        return true;
    }

    /**
     * بروزرسانی پیام تلگرام
     */
    protected function updateTelegramMessage(CardPayment $cardPayment, string $statusText, int $adminId): void
    {
        if (empty($cardPayment->telegram_message_id) || empty($cardPayment->telegram_chat_id)) {
            return;
        }

        $amountToman = number_format($cardPayment->expected_amount);
        
        $text = "💳 *پرداخت کارت به کارت*\n";
        $text .= "━━━━━━━━━━━━━━━━━━━━━\n\n";
        $text .= "🔢 سفارش: `{$cardPayment->trade_no}`\n";
        $text .= "💰 مبلغ: {$amountToman} تومان\n";
        $text .= "🏦 پیگیری: `{$cardPayment->tracking_number}`\n\n";
        $text .= "📋 نتیجه: {$statusText}\n";
        $text .= "👤 توسط: ادمین #{$adminId}\n";
        $text .= "⏰ زمان: " . date('Y-m-d H:i:s') . "\n";

        try {
            $this->postMarkdown('editMessageText', [
                'chat_id' => $cardPayment->telegram_chat_id,
                'message_id' => $cardPayment->telegram_message_id,
                'text' => $text
            ]);
        } catch (\Exception $e) {
            Log::channel('payment')->error('Failed to update telegram message', [
                'error' => $e->getMessage()
            ]);
        }
    }

    /**
     * Send a text written in Markdown. Telegram refuses all of it when one
     * _ * ` or [ in it is left open, as in an address like ali_reza@...; it is
     * sent as plain text then, because a request for a decision must arrive.
     */
    private function postMarkdown(string $method, array $payload): Response
    {
        $url = "https://api.telegram.org/bot{$this->telegramToken}/{$method}";
        $response = Http::post($url, $payload + ['parse_mode' => 'Markdown']);
        if ($response->status() === 400 && stripos((string)$response->json('description'), 'parse entities') !== false) {
            $response = Http::post($url, $payload);
        }
        return $response;
    }

    /**
     * اطلاع‌رسانی به کاربر
     */
    protected function notifyUser(CardPayment $cardPayment, string $type): void
    {
        $user = User::find($cardPayment->user_id);
        if (!$user || empty($user->telegram_id) || !$this->telegramToken) {
            return;
        }

        $amountToman = number_format($cardPayment->expected_amount);

        switch ($type) {
            case 'verified':
                $text = "✅ پرداخت شما تأیید شد!\n\n";
                $text .= "💰 مبلغ: {$amountToman} تومان\n";
                $text .= "🔢 سفارش: {$cardPayment->trade_no}\n\n";
                $text .= "سفارش شما فعال شد. 🎉";
                break;

            case 'partial':
                $actualToman = number_format($cardPayment->actual_amount);
                $text = "💰 واریز شما ثبت شد\n\n";
                $text .= "مبلغ واریزی ({$actualToman} تومان) کمتر از مبلغ سفارش ({$amountToman} تومان) بود.\n";
                $text .= "مبلغ واریزی به کیف پول شما اضافه شد.\n";
                $text .= "می‌توانید سفارش جدید ثبت کنید.";
                break;

            case 'excess':
                $excessToman = number_format($cardPayment->wallet_amount);
                $text = "✅ پرداخت شما تأیید شد!\n\n";
                $text .= "سفارش فعال شد.\n";
                $text .= "مبلغ اضافی ({$excessToman} تومان) به کیف پول شما اضافه شد. 🎉";
                break;

            case 'credited':
            case 'paid_before':
                $text = "✅ پرداخت شما تأیید شد\n\n";
                $text .= "💰 مبلغ: " . $this->formatAmount((int)$cardPayment->actual_amount) . "\n";
                $text .= "🔢 سفارش: {$cardPayment->trade_no}\n\n";
                $text .= $type === 'credited'
                    ? "این سفارش پیش از تأیید لغو شده بود؛ مبلغ به کیف پول شما اضافه شد و می‌توانید سفارش جدید ثبت کنید."
                    : "این سفارش پیش از تأیید از راه دیگری پرداخت شده بود؛ مبلغ به کیف پول شما اضافه شد.";
                break;

            case 'rejected':
                $text = "❌ پرداخت تأیید نشد\n\n";
                $text .= "🔢 سفارش: {$cardPayment->trade_no}\n";
                $text .= "📋 دلیل: {$cardPayment->reject_reason}\n\n";
                $text .= "در صورت نیاز با پشتیبانی تماس بگیرید.";
                break;

            default:
                return;
        }

        try {
            TelegramNotice::send((int) $user->telegram_id, $text, 'Markdown', [], $this->telegramToken);
        } catch (\Throwable $e) {
            Log::channel('payment')->warning('Telegram card payment notice unavailable', [
                'user_id' => $user->id,
                'exception' => get_class($e),
            ]);
        }
    }

    /**
     * فرمت کردن مبلغ
     */
    protected function formatAmount(int $amount): string
    {
        return number_format($amount) . ' تومان';
    }
}
