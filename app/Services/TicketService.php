<?php
namespace App\Services;


use App\Jobs\SendEmailJob;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class TicketService {
    public function reply($ticketId, string $message, int $userId): Ticket
    {
        return DB::transaction(function () use ($ticketId, $message, $userId) {
            // Check whose turn it is under the same lock as the reply write.
            $ticket = Ticket::where('id', $ticketId)->where('user_id', $userId)->lockForUpdate()->first();
            if (!$ticket) abort(500, __('Ticket does not exist'));
            if ($ticket->status) abort(500, __('The ticket is closed and cannot be replied'));
            $last = TicketMessage::where('ticket_id', $ticket->id)->latest('id')->first();
            if ($last && (int)$last->user_id === $userId) {
                abort(500, __('Please wait for the technical enginneer to reply'));
            }
            $reply = new TicketMessage([
                'user_id' => $userId,
                'ticket_id' => $ticket->id,
                'message' => $message,
            ]);
            $ticket->reply_status = 0;
            if (!$reply->save() || !$ticket->save()) abort(500, __('Ticket reply failed'));
            return $ticket;
        });
    }

    public function replyByAdmin($ticketId, $message, $userId):void
    {
        $ticket = Ticket::where('id', $ticketId)
            ->first();
        if (!$ticket) {
            abort(500, 'تیکت یافت نشد');
        }
        
        DB::beginTransaction();
        $ticketMessage = TicketMessage::create([
            'user_id' => $userId,
            'ticket_id' => $ticket->id,
            'message' => $message
        ]);
        $ticket->status = 0;
        if ($userId !== $ticket->user_id) {
            $ticket->reply_status = 1;
        } else {
            $ticket->reply_status = 0;
        }
        $ticket->touch();
        if (!$ticketMessage || !$ticket->save()) {
            DB::rollback();
            abort(500, 'ثبت پاسخ تیکت ناموفق بود');
        }
        DB::commit();
        $this->sendEmailNotify($ticket, $ticketMessage);
        if ($userId !== $ticket->user_id) {
            $this->sendTelegramNotify($ticket, $ticketMessage);
        }
    }

    // 半小时内不再重复通知
    private function sendTelegramNotify(Ticket $ticket, TicketMessage $ticketMessage)
    {
        try {
            if (!config('v2board.telegram_bot_enable', 0)) return;
            $user = User::find($ticket->user_id);
            if (!$user || !$user->telegram_id) return;
            $text = "💬 پاسخ جدید به تیکت شما\n"
                  . "———————————————\n"
                  . "🎫 تیکت #{$ticket->id}\n"
                  . "📋 موضوع: {$ticket->subject}\n"
                  . "———————————————\n"
                  . "{$ticketMessage->message}\n\n"
                  . "برای دیدن و ادامه‌ی گفت‌وگو، در ربات وارد بخش پشتیبانی و تیکت‌های من شوید.";
            \App\Jobs\SendTelegramJob::dispatch($user->telegram_id, $text);
        } catch (\Throwable $e) {
            \Log::error('Ticket telegram notify failed: ' . $e->getMessage());
        }
    }

    private function sendEmailNotify(Ticket $ticket, TicketMessage $ticketMessage)
    {
        $user = User::find($ticket->user_id);
        $cacheKey = 'ticket_sendEmailNotify_' . $ticket->user_id;
        if (!Cache::get($cacheKey)) {
            Cache::put($cacheKey, 1, 1800);
            SendEmailJob::dispatch([
                'email' => $user->email,
                'subject' => 'تیکت شما در ' . config('v2board.app_name', 'V2Board') . ' پاسخ داده شد',
                'template_name' => 'notify',
                'template_value' => [
                    'name' => config('v2board.app_name', 'V2Board'),
                    'url' => config('v2board.app_url'),
                    'content' => "موضوع: {$ticket->subject}\r\nمتن پاسخ: {$ticketMessage->message}"
                ]
            ]);
        }
    }
}
