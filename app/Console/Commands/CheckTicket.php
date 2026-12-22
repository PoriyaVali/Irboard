<?php

namespace App\Console\Commands;

use App\Models\Ticket;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

class CheckTicket extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'check:ticket';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Check for unanswered support tickets';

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
        self::due()->update([
            'status' => 1,
            'updated_at' => time(),
        ]);
    }

    /** Open tickets whose last answer the customer has left alone for a day. */
    public static function due(): Builder
    {
        return Ticket::where('status', 0)
            ->where('reply_status', 1)
            ->where('updated_at', '<=', time() - 24 * 3600);
    }
}
