<?php

namespace App\Jobs;

use App\Models\StatServer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

class StatServerJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;
    //protected $u;
    //protected $d;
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
    public function __construct(array $data,array $server, $protocol, $recordType = 'd')
    {
        $this->onQueue('stat');
        //$this->u = $u;
        //$this->d = $d;
        $this->data = $data;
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
        $u = 0;
        $d = 0;
        foreach ($this->data as $traffic) {
            $u += (int)($traffic[0] ?? 0);
            $d += (int)($traffic[1] ?? 0);
        }

        try {
            DB::beginTransaction();
            self::store([[
                'server_id' => $this->server['id'],
                'server_type' => $this->protocol,
                'u' => $u,
                'd' => $d,
                'record_type' => $this->recordType,
                'record_at' => $recordAt,
            ]]);
            DB::commit();
        } catch (\Exception $e) {
            DB::rollback();
            abort(500, '节点统计数据 ناموفق بود'. $e->getMessage());
        }
    }

    /** Adds to the day's rows, which are made where there are none yet. */
    public static function store(array $rows): void
    {
        $now = time();
        $update = StatUserJob::addToStored(['u', 'd']);
        $update['updated_at'] = $now;
        foreach (array_chunk($rows, 500) as $chunk) {
            StatServer::upsert(array_map(static function ($row) use ($now) {
                return $row + ['created_at' => $now, 'updated_at' => $now];
            }, $chunk), ['server_id', 'server_type', 'record_at'], $update);
        }
    }
}
