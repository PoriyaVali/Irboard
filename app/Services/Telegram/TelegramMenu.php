<?php

namespace App\Services\Telegram;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/** One editable message and a bounded history of views, never a history of actions. */
class TelegramMenu
{
    private const TTL = 14400;
    private string $key;
    private string $pinKey;
    private string $api;
    private string $bot;
    private int $chatId;
    private array $state;
    private bool $stale = false;
    private bool $recoveredPin = false;

    public function __construct(User $user, string $token, ?array $source = null)
    {
        $this->chatId = (int) $user->telegram_id;
        $this->api = "https://api.telegram.org/bot{$token}/";
        $this->bot = TelegramChatTail::bot($token);
        $this->key = 'telegram:menu:v1:' . hash('sha256', $token . '|' . $user->id . '|' . $user->telegram_id);
        $this->pinKey = 'telegram:menu-pin:' . hash('sha256', $token . '|' . $this->chatId);
        $this->state = Cache::get($this->key, ['current' => ['name' => 'home', 'args' => []], 'history' => []]);
        if (!isset($this->state['message_id'])) {
            $pinned = Cache::get($this->pinKey, [])['message_id'] ?? null;
            if ($pinned) {
                $this->state['message_id'] = $pinned;
                $this->recoveredPin = true;
            }
        }
        // Photo/document notifications cannot be edited as a text menu.
        if (isset($source['text'], $source['message_id'])) {
            $sourceId = (int) $source['message_id'];
            $this->stale = isset($this->state['message_id']) && $this->state['message_id'] !== $sourceId;
            if (!isset($this->state['message_id'])
                && !Cache::has(TelegramNotice::key(hash('sha256', $token), $this->chatId, $sourceId))) {
                $this->state['message_id'] = $sourceId;
            }
        }
    }

    public function isStale(): bool
    {
        return $this->stale;
    }

    public function forAccount(User $user, string $token): self
    {
        $menu = new self($user, $token);
        if (isset($this->state['message_id'])) {
            $menu->state['message_id'] = $this->state['message_id'];
        }
        return $menu;
    }

    public function claimAction(string $data): bool
    {
        // Legacy messages without a session still pass through the business validators.
        if (!isset($this->state['actions'], $this->state['revision'])) return !$this->recoveredPin;
        if (!in_array($data, $this->state['actions'], true)) return false;
        // Reserve before any money operation, including the gap before the UI is updated.
        return Cache::add($this->key . ':action:' . hash('sha256', $this->state['revision'] . '|' . $data), true, self::TTL);
    }

    public function visit(string $name, array $args = [], bool $replace = false): void
    {
        $next = ['name' => $name, 'args' => $args];
        if ($name === 'home') {
            $this->state['history'] = [];
        } elseif ($next !== $this->state['current']) {
            $current = $this->state['current'];
            $sameList = $current['name'] === $name && in_array($name, ['plans', 'orders', 'tickets', 'loyalty_history'], true);
            $sameThread = $name === 'ticket' && $current['name'] === 'ticket'
                && ($args['id'] ?? null) === ($current['args']['id'] ?? null);
            if (!$replace && !$sameList && !$sameThread) {
                $this->state['history'][] = $current;
                $this->state['history'] = array_slice($this->state['history'], -16);
            }
        }
        $this->state['current'] = $next;
    }

    public function back(): array
    {
        $target = array_pop($this->state['history']) ?? ['name' => 'home', 'args' => []];
        $this->state['current'] = $target;
        return $target;
    }

    public function render(string $text, array $buttons, string $mode = ''): void
    {
        // Menu content is paged in-place, including very long ticket messages.
        if (mb_strlen($text, 'UTF-8') > 1800) {
            if ($mode === 'HTML') $text = html_entity_decode(strip_tags($text), ENT_QUOTES, 'UTF-8');
            $mode = '';
        }
        $pages = mb_str_split($text, 1800, 'UTF-8');
        $this->state['content'] = count($pages) > 1 ? ['pages' => $pages, 'buttons' => $buttons] : null;
        $this->write($pages[0] ?? ' ', $this->buttons($buttons, 1, count($pages)), $mode);
    }

    public function page(int $page): bool
    {
        $content = $this->state['content'] ?? null;
        if (!$content) return false;
        $pages = $content['pages'];
        $page = max(1, min($page, count($pages)));
        $this->write($pages[$page - 1], $this->buttons($content['buttons'], $page, count($pages)), '');
        return true;
    }

    private function buttons(array $buttons, int $page, int $pages): array
    {
        $rows = [];
        foreach ($buttons as $row) {
            $row = array_values(array_filter($row, function ($button) {
                if (in_array($button['callback_data'] ?? '', ['main_menu', 'cancel_input', 'menu_back'], true)) return false;
                return !preg_match('/^[^\p{L}\p{N}]*(?:بازگشت|برگشت)(?:\s|$)/u', $button['text'] ?? '');
            }));
            if ($row) $rows[] = $row;
        }
        if ($pages > 1) {
            $row = [];
            if ($page > 1) $row[] = ['text' => '→ متن قبلی', 'callback_data' => 'menu_page_' . ($page - 1)];
            $row[] = ['text' => "متن {$page} از {$pages}", 'callback_data' => 'menu_page_' . $page];
            if ($page < $pages) $row[] = ['text' => 'ادامهٔ متن ←', 'callback_data' => 'menu_page_' . ($page + 1)];
            $rows[] = $row;
        }
        if ($this->state['current']['name'] !== 'home') {
            $rows[] = [
                ['text' => '‹ برگشت', 'callback_data' => 'menu_back'],
                ['text' => '🏠 منوی اصلی', 'callback_data' => 'main_menu'],
            ];
        } else {
            $rows[] = [['text' => '🔃 به‌روزرسانی', 'callback_data' => 'main_menu']];
        }
        return $rows;
    }

    private function write(string $text, array $buttons, string $mode): void
    {
        $this->state['actions'] = array_column(array_merge(...$buttons), 'callback_data');
        $this->state['revision'] = bin2hex(random_bytes(12));
        $data = ['chat_id' => $this->chatId, 'text' => $text, 'disable_web_page_preview' => true,
            'reply_markup' => json_encode(['inline_keyboard' => $buttons], JSON_UNESCAPED_UNICODE)];
        if ($mode) $data['parse_mode'] = $mode;
        $oldId = $this->state['message_id'] ?? null;
        // Notices, files and the user's own messages push the menu up. Editing it there
        // looks like no answer at all, so the menu is sent again at the bottom instead.
        $buried = $oldId && TelegramChatTail::hasNewerThan($this->bot, $this->chatId, (int) $oldId);
        $method = $oldId && !$buried ? 'editMessageText' : 'sendMessage';
        if ($method === 'editMessageText') $data['message_id'] = $oldId;
        try {
            $response = Http::timeout(15)->post($this->api . $method, $data);
            $description = (string) $response->json('description');
            if ($response->status() === 400 && $mode && stripos($description, 'parse entities') !== false) {
                unset($data['parse_mode']);
                if ($mode === 'HTML') $data['text'] = html_entity_decode(strip_tags($text), ENT_QUOTES, 'UTF-8');
                $response = Http::timeout(15)->post($this->api . $method, $data);
                $description = (string) $response->json('description');
            }
            $unchanged = $method === 'editMessageText' && $response->status() === 400
                && stripos($description, 'message is not modified') !== false;
            $missing = $response->status() === 400 && preg_match("/message (?:to edit not found|can't be edited|can not be edited)|message_id_invalid/i", $description);
            $gone = $missing && preg_match('/to edit not found|message_id_invalid/i', $description);
            if ($method === 'editMessageText' && $missing) {
                unset($data['message_id']);
                $response = Http::timeout(15)->post($this->api . 'sendMessage', $data);
            }
            if ($response->json('ok') || $unchanged) {
                $newId = (int) $response->json('result.message_id');
                if ($newId > 0) {
                    $this->state['message_id'] = $newId;
                    TelegramChatTail::note($this->bot, $this->chatId, $newId);
                }
                Cache::put($this->key, $this->state, self::TTL);
                $currentId = (int) ($this->state['message_id'] ?? 0);
                if ($oldId && $currentId && (int) $oldId !== $currentId) {
                    $this->retire((int) $oldId, (bool) $gone);
                }
                $this->remember($currentId);
            } else {
                // Rate limits and transient errors must not create duplicate menu messages.
                Log::warning('Telegram menu update rejected', ['status' => $response->status()]);
            }
        } catch (\Throwable $e) {
            Log::warning('Telegram menu unavailable', ['exception' => get_class($e)]);
        }
    }

    /** The replaced menu leaves the chat, or at least loses its buttons and old content. */
    private function retire(int $messageId, bool $gone): void
    {
        if ($gone) return;
        try {
            $response = Http::timeout(8)->post($this->api . 'deleteMessage', [
                'chat_id' => $this->chatId, 'message_id' => $messageId,
            ]);
            if ($response->json('ok')) {
                TelegramChatTail::forget($this->bot, $this->chatId, $messageId);
                return;
            }
            // Telegram deletes only within 48 hours. Older menus are emptied instead.
            Http::timeout(8)->post($this->api . 'editMessageText', [
                'chat_id' => $this->chatId, 'message_id' => $messageId,
                'text' => '⬇️ منوی ربات به پایین گفت‌وگو منتقل شد.',
                'reply_markup' => json_encode(['inline_keyboard' => []]),
            ]);
            // Menus used to be pinned; a pin left on the old menu would lead back to it.
            Http::timeout(5)->post($this->api . 'unpinChatMessage', [
                'chat_id' => $this->chatId, 'message_id' => $messageId,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Telegram old menu cleanup unavailable', ['exception' => get_class($e)]);
        }
    }

    /** The last menu message outlives the 4h history, so the next render can replace it. */
    private function remember(int $messageId): void
    {
        if ($messageId <= 0) return;
        try {
            $anchor = Cache::get($this->pinKey, []);
            if (!empty($anchor['previous_id'])) {
                // Left by the former pinning: an older menu whose unpin had failed.
                Http::timeout(5)->post($this->api . 'unpinChatMessage', [
                    'chat_id' => $this->chatId, 'message_id' => $anchor['previous_id'],
                ]);
            }
            if (($anchor['message_id'] ?? null) !== $messageId || !empty($anchor['previous_id'])) {
                Cache::forever($this->pinKey, ['message_id' => $messageId]);
            }
        } catch (\Throwable $e) {
            Log::warning('Telegram menu anchor unavailable', ['exception' => get_class($e)]);
        }
    }
}
