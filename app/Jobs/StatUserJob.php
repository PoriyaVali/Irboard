<?php

namespace App\Jobs;

use App\Models\StatServer;
use App\Models\StatUser;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

class StatUserJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;
    protected $data;
    protected $server;
    protected $protocol;
    protected $recordType;

    public $tries = 3;
    public $timeout = 60;

    /**
     * Create a new job instance.
     *
     * @return void
     */
    public function __construct(array $data, array $server, $protocol, $recordType = 'd')
    {
        $this->onQueue('stat');
        $this->data =$data;
        $this->server = $server;
        $this->protocol = $protocol;
        $this->recordType = $recordType;
    }

    /**
     * Execute the job.
     *
     * @return void
     */
    public function handle()
    {
        $recordAt = strtotime(date('Y-m-d'));
        $rows = [];
        foreach ($this->data as $userId => $trafficData) {
            $rows[(int)$userId] = [
                'user_id' => (int)$userId,
                'server_rate' => $this->server['rate'],
                'u' => $trafficData[0],
                'd' => $trafficData[1],
                'record_type' => $this->recordType,
                'record_at' => $recordAt
            ];
        }
        if (!$rows) return;

        $attempt = 0;
        $maxAttempts = 3;
        while ($attempt < $maxAttempts) {
            try {
                DB::beginTransaction();
                self::store($rows);
                DB::commit();
                return;
            } catch (\Exception $e) {
                DB::rollback();
                if (strpos($e->getMessage(), '40001') !== false || strpos(strtolower($e->getMessage()), 'deadlock') !== false) {
                    $attempt++;
                    if ($attempt < $maxAttempts) {
                        sleep(pow(2, $attempt));
                        continue;
                    }
                }
                abort(500, '用户统计数据 ناموفق بود'. $e->getMessage());
            }
        }
    }

    /**
     * Adds to the day's rows, which are made where there are none yet.
     *
     * One INSERT ... ON DUPLICATE KEY UPDATE per 500 users that adds inside
     * SQL. It was a SELECT and an UPDATE per user: 3000 queries for a node
     * reporting 1500 users, every minute. And the UPDATE wrote back a total
     * read before the transaction, so two nodes reporting one user at the
     * same time could lose one node's bytes.
     */
    public static function store(array $rows): void
    {
        // Whoever writes the same rows at the same time locks them in this
        // order too, that of the unique key.
        usort($rows, static function ($a, $b) {
            return [(float)$a['server_rate'], $a['user_id'], $a['record_at']] <=> [(float)$b['server_rate'], $b['user_id'], $b['record_at']];
        });
        $add = self::addToStored(['u', 'd']);
        foreach (array_chunk($rows, 500) as $chunk) {
            StatUser::upsert($chunk, ['server_rate', 'user_id', 'record_at'], $add);
        }
    }

    /**
     * Upsert update columns that add the new value to the stored one, as the
     * database driver spells the incoming row.
     *
     * @return array<string,\Illuminate\Database\Query\Expression>
     */
    public static function addToStored(array $columns): array
    {
        $grammar = DB::connection()->getQueryGrammar();
        $mysql = in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
        $update = [];
        foreach ($columns as $column) {
            $name = $grammar->wrap($column);
            $update[$column] = DB::raw($name . ' + ' . ($mysql ? 'values(' . $name . ')' : $grammar->wrap('excluded') . '.' . $name));
        }
        return $update;
    }
}
