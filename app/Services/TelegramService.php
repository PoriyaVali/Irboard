<?php

namespace App\Services;

use App\Jobs\SendTelegramJob;
use App\Models\User;
use App\Services\Telegram\TelegramNotice;
use \Curl\Curl;
use Illuminate\Mail\Markdown;

class TelegramService
{
    protected $api;
    protected string $token;

    public function __construct($token = '')
    {
        $this->token = (string) config('v2board.telegram_bot_token', $token);
        $this->api = 'https://api.telegram.org/bot' . $this->token . '/';
    }

    public function sendMessage(int $chatId, string $text, string $parseMode = '')
    {
        if ($parseMode === 'markdown') {
            $text = str_replace('_', '\_', $text);
        }
        TelegramNotice::send($chatId, $text, $parseMode, [], $this->token);
    }

    public function sendMessageWithKeyboard(int $chatId, string $text, array $keyboard, string $parseMode = '')
    {
        if ($parseMode === 'markdown') {
            $text = str_replace('_', '\_', $text);
        }
        
        $this->request('sendMessage', [
            'chat_id' => $chatId,
            'text' => $text,
            'parse_mode' => $parseMode,
            'reply_markup' => json_encode([
                'keyboard' => $keyboard,
                'resize_keyboard' => true,
                'one_time_keyboard' => false
            ])
        ]);
    }

    public function approveChatJoinRequest(int $chatId, int $userId)
    {
        $this->request('approveChatJoinRequest', [
            'chat_id' => $chatId,
            'user_id' => $userId
        ]);
    }

    public function declineChatJoinRequest(int $chatId, int $userId)
    {
        $this->request('declineChatJoinRequest', [
            'chat_id' => $chatId,
            'user_id' => $userId
        ]);
    }

    public function getMe()
    {
        return $this->request('getMe');
    }

    public function setWebhook(string $url)
    {
        $this->setMyCommands($this->menuCommands());
        return $this->request('setWebhook', [
            'url' => $url
        ]);
    }

    public function menuCommands(): array
    {
        return [
            ['command' => 'start', 'description' => 'شروع کار با ربات'],
            ['command' => 'menu', 'description' => 'باز کردن منوی اصلی'],
        ];
    }
    
    public function setMyCommands(array $commands)
    {
        $this->request('setMyCommands', [
            'commands' => json_encode($commands),
        ]);
    }

    private function request(string $method, array $params = [])
    {
        $curl = new Curl();
        $curl->get($this->api . $method . '?' . http_build_query($params));
        $response = $curl->response;
        $curl->close();
        if (!isset($response->ok)) abort(500, 'درخواست ناموفق بود');
        if (!$response->ok) {
            abort(500, 'خطا از تلگرام: ' . $response->description);
        }
        return $response;
    }

    public function sendMessageWithAdmin($message, $isStaff = false)
    {
        if (!config('v2board.telegram_bot_enable', 0)) return;
        $users = User::where(function ($query) use ($isStaff) {
            $query->where('is_admin', 1);
            if ($isStaff) {
                $query->orWhere('is_staff', 1);
            }
        })
            ->where('telegram_id', '!=', NULL)
            ->get();
        foreach ($users as $user) {
            SendTelegramJob::dispatch($user->telegram_id, $message);
        }
    }

    public function sendMessageToAdminsBySwitch($message)
    {
        if (!config('v2board.telegram_bot_enable', 0)) return;
        $query = User::where('is_admin', 1)->where('telegram_id', '!=', NULL);
        if (!\App\Models\BotSetting::getBool('notify_all_admins', false)) {
            $query->orderBy('id')->limit(1);
        }
        foreach ($query->get() as $user) {
            SendTelegramJob::dispatch($user->telegram_id, $message);
        }
    }
}
