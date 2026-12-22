<?php

namespace Tests\Unit;

use App\Http\Controllers\V1\Admin\SystemController;
use App\Queue\PooledSupervisor;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Laravel\Horizon\AutoScaler;
use Laravel\Horizon\Contracts\HorizonCommandQueue;
use Laravel\Horizon\Contracts\MetricsRepository;
use Laravel\Horizon\Contracts\WorkloadRepository;
use Laravel\Horizon\ProvisioningPlan;
use Laravel\Horizon\SupervisorFactory;
use Laravel\Horizon\SupervisorOptions;
use Tests\TestCase;

/** Queues that share workers: config/horizon.php, App\Queue. */
class QueuePoolsTest extends TestCase
{
    /** @return array<string,int> pool => workers, after the scaler looked at these waiting jobs $rounds times */
    private function scaled(array $waiting, array $runtimes, int $rounds = 1): array
    {
        $this->mock(HorizonCommandQueue::class)->shouldReceive('flush');
        $this->mock(QueueFactory::class)->shouldReceive('connection')->andReturn(new class($waiting) {
            private array $waiting;
            public function __construct(array $waiting) { $this->waiting = $waiting; }
            public function readyNow($queue) { return $this->waiting[$queue] ?? 0; }
        });
        $this->mock(MetricsRepository::class)->shouldReceive('runtimeForQueue')->andReturnUsing(function ($queue) use ($runtimes) { return $runtimes[$queue] ?? 0; });
        $this->app->forgetInstance(AutoScaler::class);

        $supervisor = $this->app->make(SupervisorFactory::class)->make(SupervisorOptions::fromArray(['name' => 'name', 'connection' => 'redis', 'queue' => 'orders+traffic,mail+bulk', 'balance' => 'auto', 'maxProcesses' => 8, 'minProcesses' => 1]));
        $this->assertInstanceOf(PooledSupervisor::class, $supervisor);
        // Counts instead of processes.
        $supervisor->processPools = $supervisor->processPools->map(function ($pool) {
            return new class($pool->queue()) {
                public string $queue;
                public int $workers = 1;
                public function __construct(string $queue) { $this->queue = $queue; }
                public function queue() { return $this->queue; }
                public function scale($workers) { $this->workers = max(0, (int)$workers); }
                public function totalProcessCount() { return $this->workers; }
                public function pruneTerminatingProcesses() {}
            };
        });
        for ($i = 0; $i < $rounds; $i++) $this->app->make(AutoScaler::class)->scale($supervisor);
        return $supervisor->processPools->mapWithKeys(function ($pool) { return [$pool->queue() => $pool->workers]; })->all();
    }

    public function testQueuesJoinedInTheSettingsShareTheirWorkers(): void
    {
        $this->assertSame(['orders,traffic' => 1, 'mail,bulk' => 1], $this->scaled([], [], 5));
    }

    public function testAPoolGrowsWithTheJobsOfAnyOfItsQueues(): void
    {
        // The second queue of a pool, which Horizon itself would not see.
        $this->assertSame(['orders,traffic' => 1, 'mail,bulk' => 7], $this->scaled(['bulk' => 500], ['bulk' => 300], 20));
        $this->assertSame(['orders,traffic' => 7, 'mail,bulk' => 1], $this->scaled(['traffic' => 500], [], 20));
        // One more at a time.
        $this->assertSame(['orders,traffic' => 1, 'mail,bulk' => 2], $this->scaled(['bulk' => 500], ['bulk' => 300]));
        // By the time the jobs take, not by their number.
        $this->assertSame(['orders,traffic' => 2, 'mail,bulk' => 6], $this->scaled(['orders' => 100, 'bulk' => 100], ['orders' => 100, 'bulk' => 300], 20));
    }

    /** Jobs on a queue that no worker serves wait forever, and nothing says so. */
    public function testEveryQueueOfTheJobsHasWorkers(): void
    {
        $used = ['send_email_mass'];
        foreach (glob(app_path('{Jobs,Node}/*.php'), GLOB_BRACE) as $file) {
            preg_match_all('/onQueue\(\'([a-z_]+)\'\)/', file_get_contents($file), $found);
            $used = array_merge($used, $found[1]);
        }
        $used[] = 'send_email'; // SendEmailJob: the default of its second argument
        $this->assertGreaterThan(5, count(array_unique($used)));

        foreach (['local', 'production'] as $environment) {
            $supervisors = (new ProvisioningPlan('master', config('horizon.environments'), config('horizon.defaults')))->toSupervisorOptions()[$environment];
            $supervisors = collect($supervisors)->all();
            $this->assertSame(['V2board'], array_keys($supervisors), 'and nothing starts workers for other queues');
            $served = preg_split('/[,+]/', $supervisors['V2board']->queue);
            sort($served);
            $used = array_values(array_unique($used));
            sort($used);
            $this->assertSame($used, $served);
            $this->assertSame('auto', $supervisors['V2board']->balance);
        }
    }

    public function testTheAdminPageShowsEachQueue(): void
    {
        $this->mock(WorkloadRepository::class)->shouldReceive('get')->andReturn([
            ['name' => 'orders,traffic', 'length' => 7, 'wait' => 9, 'processes' => 2, 'split_queues' => collect([
                'orders' => ['name' => 'orders', 'length' => 3, 'wait' => 4], 'traffic' => ['name' => 'traffic', 'length' => 4, 'wait' => 9]])],
            ['name' => 'mail', 'length' => 1, 'wait' => 0, 'processes' => 1, 'split_queues' => null],
        ]);
        $rows = $this->app->call([new SystemController(), 'getQueueWorkload'])->getOriginalContent()['data'];
        $this->assertSame([['mail', 1, 0, 1], ['orders', 3, 4, 2], ['traffic', 4, 9, 2]], array_map(function ($row) {
            return [$row['name'], $row['length'], $row['wait'], $row['processes']];
        }, $rows));
    }
}
