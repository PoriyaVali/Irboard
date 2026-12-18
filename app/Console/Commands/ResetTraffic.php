<?php

namespace App\Console\Commands;

use App\Models\Plan;
use Illuminate\Console\Command;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use App\Services\TelegramService;
use Illuminate\Support\Facades\Redis;

class ResetTraffic extends Command
{
    protected $builder;
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'reset:traffic';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Reset user traffic counters on their billing cycle';

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
        $this->builder = User::where('expired_at', '!=', NULL)
            ->where('expired_at', '>', time());
    }

    /**
     * Execute the console command.
     *
     * @return mixed
     */
    public function handle()
    {
        ini_set('memory_limit', -1);
        Redis::setex('traffic_reset_lock', 300, 1);
        try {
            $plansByMethod = [];
            foreach (Plan::select(['id', 'reset_traffic_method'])->get() as $plan) {
                $key = $plan->reset_traffic_method === null ? 'null' : (string)(int)$plan->reset_traffic_method;
                $plansByMethod[$key]['method'] = $plan->reset_traffic_method === null ? null : (int)$plan->reset_traffic_method;
                $plansByMethod[$key]['plan_ids'][] = (int)$plan->id;
            }
            foreach ($plansByMethod as $resetMethod) {
                $planIds = $resetMethod['plan_ids'];
                switch (true) {
                    case ($resetMethod['method'] === NULL): {
                        $resetTrafficMethod = config('v2board.reset_traffic_method', 0);
                        $builder = with(clone($this->builder))->whereIn('plan_id', $planIds);
                        switch ((int)$resetTrafficMethod) {
                            // month first day
                            case 0:
                                $this->resetByMonthFirstDay($builder);
                                break;
                            // expire day
                            case 1:
                                $this->resetByExpireDay($builder);
                                break;
                            // no action
                            case 2:
                                break;
                            // year first day
                            case 3:
                                $this->resetByYearFirstDay($builder);
                                break;
                            // year expire day
                            case 4:
                                $this->resetByExpireYear($builder);
                                break;
                        }
                        break;
                    }
                    case ($resetMethod['method'] === 0): {
                        $builder = with(clone($this->builder))->whereIn('plan_id', $planIds);
                        $this->resetByMonthFirstDay($builder);
                        break;
                    }
                    case ($resetMethod['method'] === 1): {
                        $builder = with(clone($this->builder))->whereIn('plan_id', $planIds);
                        $this->resetByExpireDay($builder);
                        break;
                    }
                    case ($resetMethod['method'] === 2): {
                        break;
                    }
                    case ($resetMethod['method'] === 3): {
                        $builder = with(clone($this->builder))->whereIn('plan_id', $planIds);
                        $this->resetByYearFirstDay($builder);
                        break;
                    }
                    case ($resetMethod['method'] === 4): {
                        $builder = with(clone($this->builder))->whereIn('plan_id', $planIds);
                        $this->resetByExpireYear($builder);
                        break;
                    }
                }
            }
        } finally {
            Redis::del('traffic_reset_lock');
        }
    }

    private function resetByExpireYear($builder): void
    {
        $today = date('m-d');
        $users = [];
        $builder->select(['id', 'expired_at'])->orderBy('id')->chunkById(1000, function ($chunk) use ($today, &$users) {
            foreach ($chunk as $item) {
                if ($item->expired_at !== null && date('m-d', (int)$item->expired_at) === $today) {
                    $users[] = (int)$item->id;
                }
            }
        });
        foreach (array_chunk($users, 500) as $batch) {
            $this->retryTransaction(function () use ($batch) {
                User::whereIn('id', $batch)->update([
                    'u' => 0,
                    'd' => 0
                ]);
            });
        }
    }

    private function resetByYearFirstDay($builder): void
    {
        if ((string)date('md') === '0101') {
            $this->retryTransaction(function () use ($builder) {
                $builder->update([
                    'u' => 0,
                    'd' => 0
                ]);
            });
        }
    }

    private function resetByMonthFirstDay($builder): void
    {
        if ((string)date('d') === '01') {
            $this->retryTransaction(function () use ($builder) {
                $builder->update([
                    'u' => 0,
                    'd' => 0
                ]);
            });
        }
    }

    private function resetByExpireDay($builder): void
    {
        $lastDay = date('t');
        $today = date('d');
        $now = time();
        $users = [];
        $builder->select(['id', 'expired_at'])->orderBy('id')->chunkById(1000, function ($chunk) use ($lastDay, $today, $now, &$users) {
            foreach ($chunk as $item) {
                if ($item->expired_at === null) {
                    continue;
                }
                $expireDay = date('d', (int)$item->expired_at);
                if (($expireDay === $today) || (($today === $lastDay) && $expireDay >= $lastDay)) {
                    if ($now < (int)$item->expired_at - 2160000) {
                        $users[] = (int)$item->id;
                    }
                }
            }
        });
        foreach (array_chunk($users, 500) as $batch) {
            $this->retryTransaction(function () use ($batch) {
                User::whereIn('id', $batch)->update([
                    'u' => 0,
                    'd' => 0
                ]);
            });
        }
    }

    private function retryTransaction($callback)
    {
        $attempts = 0;
        $maxAttempts = 3;
        while ($attempts < $maxAttempts) {
            try {
                DB::transaction($callback);
                return;
            } catch (\Exception $e) {
                $attempts++;
                if ($attempts >= $maxAttempts || strpos($e->getMessage(), '40001') === false && strpos(strtolower($e->getMessage()), 'deadlock') === false) {
                    $telegramService = new TelegramService();
                    $message = sprintf(
                        date('Y/m/d H:i:s') . "User traffic reset failed: " . $e->getMessage()
                    );
                    $telegramService->sendMessageWithAdmin($message);
                    abort(500, 'User traffic reset failed: '. $e->getMessage());
                }
                sleep(5);
            }
        }
    }
}
