<?php

namespace App\Plugins\Telegram\Commands;

use App\Models\User;
use App\Plugins\Telegram\Telegram;
use App\Services\Telegram\TelegramAccountBinding;

class UnBind extends Telegram {
    public $command = '/unbind';
    public $description = 'جداسازی حساب تلگرام از وب‌سایت';

    public function handle($message, $match = []) {
        if (!$message->is_private) return;
        $user = TelegramAccountBinding::userForChat($message->chat_id);
        $telegramService = $this->telegramService;
        if (!$user || strcasecmp($user->email, TelegramAccountBinding::generatedEmail($message->chat_id)) === 0) {
            $telegramService->sendMessage($message->chat_id, 'هنوز حساب سایت را متصل نکرده‌اید. برای اتصال از /bind استفاده کنید.');
            return;
        }
        if (!User::whereKey($user->id)->where('telegram_id', $message->chat_id)
            ->update(['telegram_id' => null, 'bot_step' => null, 'bot_data' => null])) {
            abort(500, 'جداسازی ناموفق بود');
        }
        $telegramService->sendMessage($message->chat_id, '✅ اتصال حساب سایت قطع شد.');
    }
}

?>
