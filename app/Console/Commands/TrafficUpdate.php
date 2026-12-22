<?php

namespace App\Console\Commands;

use App\Jobs\StatServerJob;
use App\Jobs\StatUserJob;
use App\Node\TrafficLedger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

class TrafficUpdate extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'traffic:update';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Write the traffic nodes reported to accounts and statistics';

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
        ini_set('memory_limit', -1);
        if (Redis::exists('traffic_reset_lock')) {
            return 0;
        }
        $failed = 0;
        foreach (['writeAccounts' => 'addToAccounts', 'writeStatistics' => 'addToStatistics'] as $from => $to) {
            try {
                TrafficLedger::$from(function (array $first, array $second) use ($to) {
                    $this->$to($first, $second);
                });
            } catch (\Throwable $e) {
                // The reports stay in Redis and the next run writes them.
                \Log::error("Traffic update failed ({$from}): " . $e->getMessage());
                $failed = 1;
            }
        }
        return $failed;
    }

    /** Adds the bytes to each account's usage. */
    private function addToAccounts(array $uploads, array $downloads): void
    {
        $userIds = array_map('intval', array_keys($uploads + $downloads));
        sort($userIds, SORT_NUMERIC);
        $time = time();

        // Add inside SQL instead of writing a previously read counter value.
        // Sorted numeric chunks avoid max_allowed_packet limits and reduce lock deadlocks.
        foreach (array_chunk($userIds, 250) as $batchIds) {
            $casesU = [];
            $casesD = [];
            foreach ($batchIds as $uid) {
                $casesU[] = "WHEN {$uid} THEN " . (int)($uploads[$uid] ?? 0);
                $casesD[] = "WHEN {$uid} THEN " . (int)($downloads[$uid] ?? 0);
            }
            $idListStr = implode(',', $batchIds);
            $casesUStr = implode(' ', $casesU);
            $casesDStr = implode(' ', $casesD);
            DB::statement("UPDATE v2_user SET u = u + CASE id {$casesUStr} ELSE 0 END, d = d + CASE id {$casesDStr} ELSE 0 END, t = {$time}, updated_at = {$time} WHERE id IN ({$idListStr})");
        }
    }

    /** Adds the bytes to the day's row of each account and of each node. */
    private function addToStatistics(array $users, array $servers): void
    {
        StatUserJob::store($users);
        StatServerJob::store($servers);
    }
}
