<?php

namespace App\Console\Commands;

use App\Services\MailService;
use Illuminate\Console\Command;
use App\Models\User;

class SendRemindMail extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'send:remindMail';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Send subscription expiry reminders';

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Execute the console command.
     *
     * @return mixed
     */
    public function handle()
    {
        $mailService = new MailService();
        $now = time();
        User::select(['id', 'email', 'u', 'd', 'transfer_enable', 'expired_at', 'remind_expire', 'remind_traffic'])
            ->where(function ($q) {
                $q->where('remind_expire', 1)->orWhere('remind_traffic', 1);
            })
            ->where(function ($q) use ($now) {
                $q->whereNull('expired_at')->orWhere('expired_at', '>=', $now - 86400);
            })
            ->orderBy('id')
            ->chunkById(500, function ($users) use ($mailService, $now) {
                foreach ($users as $user) {
                    if ($user->remind_expire) {
                        $mailService->remindExpire($user);
                    }
                    if (!($user->expired_at !== NULL && $user->expired_at < $now) && $user->remind_traffic) {
                        $mailService->remindTraffic($user);
                    }
                }
            });
    }
}
