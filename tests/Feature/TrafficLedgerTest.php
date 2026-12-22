<?php

namespace Tests\Feature;

use App\Node\TrafficLedger;
use App\Services\AddonBillingService;
use App\Services\UserService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Concerns\PanelFixtures;
use Tests\TestCase;

/**
 * From a node's report to the accounts and the statistics: every byte once,
 * wherever a run stops. Needs Redis: IRBOARD_NODE_SIMULATION=1 with a
 * disposable one, like NodeLifecycleSimulationTest.
 */
class TrafficLedgerTest extends TestCase
{
    use PanelFixtures;

    private const ACCOUNTS = 'v2board_traffic_accounts';
    private const STATISTICS = 'v2board_traffic_statistics';

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('IRBOARD_NODE_SIMULATION') !== '1') $this->markTestSkipped('Set IRBOARD_NODE_SIMULATION=1 with a disposable Redis to run node simulations.');
        $prefix = 'irboard-ledger-' . bin2hex(random_bytes(10)) . ':';
        config(['database.redis.options.prefix' => $prefix, 'cache.default' => 'redis', 'cache.prefix' => $prefix, 'v2board.server_token' => 'ledger-token',
            'app.key' => 'base64:' . base64_encode(str_repeat('t', 32))]);
        foreach (['default', 'cache'] as $connection) Redis::purge($connection);
        Cache::purge('redis');
        $this->forgetPrices();
        $this->setUpPanel();
        $this->createInstallTables(['v2_stat_user', 'v2_stat_server', 'v2_server_vless', 'v2_server_trojan', 'v2_server_route']);
        Schema::table('v2_stat_user', function ($t) { $t->unique(['server_rate', 'user_id', 'record_at']); });
        Schema::table('v2_stat_server', function ($t) { $t->unique(['server_id', 'server_type', 'record_at']); });
        DB::table('v2_server_group')->insert(['id' => 1, 'name' => 'group', 'created_at' => 1, 'updated_at' => 1]);
        $node = ['name' => 'node', 'group_id' => '["1"]', 'host' => 'a.example.test', 'port' => 443, 'server_port' => 443, 'network' => 'tcp', 'created_at' => 1, 'updated_at' => 1];
        DB::table('v2_server_vless')->insert([['id' => 1, 'rate' => '1.5', 'tls' => 0] + $node, ['id' => 2, 'rate' => '1', 'tls' => 0] + $node]);
        DB::table('v2_server_trojan')->insert(['id' => 1, 'rate' => '1.5'] + $node);
        Queue::fake();
    }

    protected function tearDown(): void
    {
        $this->forgetPrices();
        parent::tearDown();
    }

    private function forgetPrices(): void
    {
        $prices = new \ReflectionProperty(AddonBillingService::class, 'paidGroups');
        $prices->setAccessible(true);
        $prices->setValue(null, null);
    }

    private function push(array $traffic, ?string $report = null, string $type = 'vless', int $id = 1)
    {
        return $this->postJson("/api/v1/server/UniProxy/push?node_type={$type}&node_id={$id}&token=ledger-token", $traffic, $report === null ? [] : ['X-Report-Id' => $report]);
    }

    private function usage(int $userId): array
    {
        $user = DB::table('v2_user')->where('id', $userId)->first();
        return [(int)$user->u, (int)$user->d];
    }

    /** @return array<string,int[]> [upload, download] by rate, for the accounts together */
    private function userStatistics(): array
    {
        $rows = [];
        foreach (DB::table('v2_stat_user')->get() as $row) {
            $rate = (string)(float)$row->server_rate;
            $rows[$rate] = [($rows[$rate][0] ?? 0) + $row->u, ($rows[$rate][1] ?? 0) + $row->d];
        }
        ksort($rows);
        return $rows;
    }

    public function testReportsOfAllNodesBecomeOneRowEach(): void
    {
        $plan = $this->makePlan();
        [$one, $two] = [$this->makeActiveUser($plan, ['u' => 7])->id, $this->makeActiveUser($plan)->id];
        $this->push([$one => [100, 200], $two => [10, 20]], 'report-00000001')->assertOk();
        $this->push([$one => [100, 200], $two => [10, 20]], 'report-00000001')->assertOk();
        $this->push([$one => [1, 3]], 'report-00000002')->assertOk();
        $this->push([$one => [1000, 0]], 'report-00000001', 'vless', 2)->assertOk();
        $this->push([$one => [5, 5]], 'report-00000001', 'trojan')->assertOk();
        // Two reports without a name are two reports.
        $this->push([$two => [1, 1]])->assertOk();
        $this->push([$two => [1, 1]])->assertOk();
        Queue::assertNothingPushed();
        // The rate is the one the traffic was sent at.
        DB::table('v2_server_vless')->update(['rate' => '9']);
        $this->artisan('traffic:update')->assertExitCode(0);

        $this->assertSame([7 + 150 + 1 + 1000 + 7, 300 + 4 + 0 + 7], $this->usage($one));
        $this->assertSame([15 + 1 + 1, 30 + 1 + 1], $this->usage($two));
        $this->assertSame(['1' => [1000, 0], '1.5' => [100 + 1 + 5 + 10 + 2, 200 + 3 + 5 + 20 + 2]], $this->userStatistics());
        $this->assertSame(3, DB::table('v2_stat_user')->count());
        $servers = DB::table('v2_stat_server')->orderBy('server_type')->orderBy('server_id')->get();
        $this->assertSame([['trojan', 1, 5, 5], ['vless', 1, 113, 225], ['vless', 2, 1000, 0]], $servers->map(function ($row) {
            return [$row->server_type, (int)$row->server_id, (int)$row->u, (int)$row->d];
        })->all());
        foreach (['v2_stat_user', 'v2_stat_server'] as $table) {
            $this->assertSame([strtotime(date('Y-m-d'))], array_map('intval', DB::table($table)->distinct()->pluck('record_at')->all()));
            $this->assertSame(['d'], DB::table($table)->distinct()->pluck('record_type')->all());
            $this->assertSame(0, DB::table($table)->whereNull('created_at')->orWhereNull('updated_at')->count());
        }

        // The next minute adds to the same rows, and a late retry to nothing.
        $this->push([$one => [1, 3]], 'report-00000002')->assertOk();
        $this->push([$one => [1, 1]], 'report-00000003', 'trojan')->assertOk();
        $this->artisan('traffic:update')->assertExitCode(0);
        $this->assertSame([7 + 150 + 1 + 1000 + 7 + 1, 300 + 4 + 0 + 7 + 1], $this->usage($one));
        $this->assertSame([[6, 6], 3, 3], [
            array_map('intval', array_values((array)DB::table('v2_stat_server')->where('server_type', 'trojan')->first(['u', 'd']))),
            DB::table('v2_stat_server')->count(), DB::table('v2_stat_user')->count(),
        ]);
    }

    public function testTheDayIsTheOneTheReportArrivedOn(): void
    {
        $user = $this->makeActiveUser($this->makePlan())->id;
        $yesterday = strtotime(date('Y-m-d')) - 86400;
        $this->push([$user => [10, 20]])->assertOk();
        $this->push([$user => [10, 20]])->assertOk();
        // The first of them came in just before midnight.
        Redis::lset(self::STATISTICS, 0, str_replace((string)strtotime(date('Y-m-d')), (string)$yesterday, Redis::lindex(self::STATISTICS, 0)));
        $this->artisan('traffic:update')->assertExitCode(0);
        $days = DB::table('v2_stat_server')->orderBy('record_at')->pluck('record_at')->map(function ($day) { return (int)$day; })->all();
        $this->assertSame([$yesterday, $yesterday + 86400], $days);
        $this->assertSame(2, DB::table('v2_stat_user')->count());
    }

    public static function interruptions(): array
    {
        $on = function (string $start) {
            return function (callable $stop) use ($start) {
                DB::listen(function ($query) use ($start, $stop) {
                    if (stripos($query->sql, $start) === 0) $stop();
                });
            };
        };
        return [
            'after the accounts were written' => [$on('update v2_user set')],
            'after the batch was noted' => [$on('insert into "settings"')],
            'after the accounts were committed' => [function (callable $stop) { Event::listen(TransactionCommitted::class, $stop); }],
            'in the middle of the statistics' => [$on('insert into "v2_stat_user"')],
            'at the end of the statistics' => [$on('insert into "v2_stat_server"')],
        ];
    }

    /** @dataProvider interruptions */
    public function testAnInterruptedRunIsFinishedByTheNextOne(callable $interrupt): void
    {
        $plan = $this->makePlan();
        [$one, $two] = [$this->makeActiveUser($plan)->id, $this->makeActiveUser($plan)->id];
        $this->push([$one => [100, 200], $two => [10, 20]], 'report-00000001')->assertOk();
        $times = 0;
        $interrupt(function () use (&$times, $two) {
            if (++$times === 1) {
                $this->pushQuietly([$two => [1000, 2000]]);
                throw new \RuntimeException('the process ends here');
            }
        });
        $this->artisan('traffic:update')->assertExitCode(1);
        $this->assertSame(1, min(1, $times));
        $this->artisan('traffic:update')->assertExitCode(0);
        $this->artisan('traffic:update')->assertExitCode(0);
        $this->assertSame([[150, 300], [1515, 3030]], [$this->usage($one), $this->usage($two)]);
        $this->assertSame(['1.5' => [1110, 2220]], $this->userStatistics());
        $this->assertSame([1110, 2220], array_map('intval', array_values((array)DB::table('v2_stat_server')->first(['u', 'd']))));
        $this->assertNothingWaits();
    }

    private function assertNothingWaits(): void
    {
        foreach ([self::ACCOUNTS, self::STATISTICS, 'v2board_upload_traffic', 'v2board_download_traffic'] as $key) {
            $this->assertSame([0, 0], [(int)Redis::exists($key), (int)Redis::exists($key . ':writing')], $key);
        }
    }

    /** A report that arrives while the previous ones are being written. */
    private function pushQuietly(array $traffic): void
    {
        TrafficLedger::add(['id' => 1, 'rate' => '1.5'], 'vless', $traffic, 'report-meanwhile');
        TrafficLedger::add(['id' => 1, 'rate' => '1.5'], 'vless', $traffic, 'report-meanwhile');
    }

    public function testASlowRunDoesNotWriteWhatAnotherOneHasFinished(): void
    {
        $user = $this->makeActiveUser($this->makePlan())->id;
        $this->push([$user => [10, 20]])->assertOk();
        $others = 0;
        DB::listen(function ($query) use (&$others, $user) {
            // This run holds its batch and is about to write it: another one
            // finishes that batch and the reports that came after it.
            if (++$others === 1 && stripos($query->sql, 'select "value" from "settings"') === 0) {
                $this->pushQuietly([$user => [100, 200]]);
                $this->artisan('traffic:update')->assertExitCode(0);
            }
        });
        $this->artisan('traffic:update')->assertExitCode(0);
        $this->assertGreaterThan(1, $others);
        $this->assertSame([[165, 330], ['1.5' => [110, 220]]], [$this->usage($user), $this->userStatistics()]);
    }

    /** The scheduler starts traffic:update only when this says so. */
    public function testTheSchedulerIsToldWhenThereIsTrafficToWrite(): void
    {
        $user = $this->makeActiveUser($this->makePlan())->id;
        $event = collect($this->app->make(Schedule::class)->events())->first(function ($event) { return strpos($event->command, 'traffic:update') !== false; });
        $this->assertFalse($event->filtersPass($this->app));
        $this->pushQuietly([$user => [1, 2]]);
        $this->assertTrue($event->filtersPass($this->app));
        $this->artisan('traffic:update')->assertExitCode(0);
        $this->assertFalse($event->filtersPass($this->app));

        // What a run that died set aside, for either list.
        foreach (['v2board_traffic_accounts', 'v2board_traffic_statistics'] as $list) {
            Redis::rpush($list . ':writing', 'batch-that-was-never-finished', json_encode(['vless', 1, '1', strtotime('today'), [$user => [1, 2]]]));
            $this->assertTrue($event->filtersPass($this->app));
            $this->artisan('traffic:update')->assertExitCode(0);
            $this->assertFalse($event->filtersPass($this->app));
        }
        // Counters of the queue jobs, one direction alone too.
        Redis::hincrby('v2board_download_traffic', $user, 5);
        $this->assertTrue($event->filtersPass($this->app));
        $this->artisan('traffic:update')->assertExitCode(0);
        $this->assertFalse($event->filtersPass($this->app));
        // The first report was sent at a rate of 1.5.
        $this->assertSame([1 + 1, 3 + 2 + 5], $this->usage($user));
    }

    public function testBrokenStatisticsDoNotHoldUpTheAccounts(): void
    {
        $user = $this->makeActiveUser($this->makePlan())->id;
        Schema::rename('v2_stat_server', 'away');
        for ($minute = 1; $minute <= 3; $minute++) {
            $this->push([$user => [10, 20]])->assertOk();
            $this->artisan('traffic:update')->assertExitCode(1);
            $this->assertSame([15 * $minute, 30 * $minute], $this->usage($user));
            $this->assertSame(0, DB::table('v2_stat_user')->count());
        }
        Schema::rename('away', 'v2_stat_server');
        $this->artisan('traffic:update')->assertExitCode(0);
        $this->assertSame([[45, 90], ['1.5' => [30, 60]]], [$this->usage($user), $this->userStatistics()]);
        $this->assertSame(30, (int)DB::table('v2_stat_server')->sum('u'));
    }

    public function testTheTrafficResetComesFirst(): void
    {
        $user = $this->makeActiveUser($this->makePlan())->id;
        $this->push([$user => [10, 20]])->assertOk();
        Redis::setex('traffic_reset_lock', 300, 1);
        $this->artisan('traffic:update')->assertExitCode(0);
        $this->assertSame([[0, 0], 0], [$this->usage($user), DB::table('v2_stat_user')->count()]);
        Redis::del('traffic_reset_lock');
        $this->artisan('traffic:update')->assertExitCode(0);
        $this->assertSame([[15, 30], 1], [$this->usage($user), DB::table('v2_stat_user')->count()]);
    }

    public function testOnlyTrafficThatNobodyPaysForIsCountedHere(): void
    {
        $server = ['id' => 1, 'rate' => '1', 'group_id' => ['1', '2']];
        $this->assertTrue(TrafficLedger::takes($server));
        $this->assertTrue(TrafficLedger::takes(['group_id' => '["1"]'] + $server));
        DB::table('v2_server_group')->insert(['id' => 2, 'name' => 'by the gigabyte', 'addon_enabled' => 1, 'price_per_gb' => 100, 'created_at' => 1, 'updated_at' => 1]);
        $this->forgetPrices();
        $this->assertFalse(TrafficLedger::takes($server));
        $this->assertFalse(TrafficLedger::takes(['group_id' => '["2"]'] + $server));
        $this->assertTrue(TrafficLedger::takes(['group_id' => ['1']] + $server));

        // The queue then, with its own receipt.
        $user = $this->makeActiveUser($this->makePlan())->id;
        DB::table('v2_server_vless')->where('id', 1)->update(['group_id' => '["1","2"]']);
        for ($try = 0; $try < 2; $try++) $this->push([$user => [10, 20]], 'report-00000001')->assertOk();
        Queue::assertPushed(\App\Jobs\TrafficFetchJob::class, 1);
        $this->assertSame(0, (int)Redis::llen(self::ACCOUNTS));
        // The price is taken away while half of the jobs are queued.
        DB::table('v2_server_group')->where('id', 2)->update(['addon_enabled' => 0]);
        $this->forgetPrices();
        Cache::put('SERVER_PUSH_SEEN_VLESS_1_report-00000002', ['queued' => 1], 60);
        $this->push([$user => [10, 20]], 'report-00000002')->assertOk();
        Queue::assertPushed(\App\Jobs\TrafficFetchJob::class, 1);
        Queue::assertPushed(\App\Jobs\StatUserJob::class, 2);
        $this->assertSame(0, (int)Redis::llen(self::ACCOUNTS));
        $this->push([$user => [10, 20]], 'report-00000003')->assertOk();
        $this->assertSame(1, (int)Redis::llen(self::ACCOUNTS));
    }

    public function testCountersOfTheQueueJobsAreWrittenInTheSameStep(): void
    {
        $plan = $this->makePlan();
        [$one, $two] = [$this->makeActiveUser($plan)->id, $this->makeActiveUser($plan)->id];
        $this->push([$one => [100, 200]])->assertOk();
        // From nodes with a price, or queued before the panel was updated.
        Redis::hset('v2board_upload_traffic', $one, 7);
        Redis::hset('v2board_download_traffic', $two, 9);
        $this->artisan('traffic:update')->assertExitCode(0);
        $this->assertSame([[157, 300], [0, 9]], [$this->usage($one), $this->usage($two)]);
        Redis::hset('v2board_download_traffic', $two, 9);
        $this->artisan('traffic:update')->assertExitCode(0);
        $this->assertSame([[157, 300], [0, 18]], [$this->usage($one), $this->usage($two)]);
        $this->assertNothingWaits();
    }

    public function testManyReportsAreWrittenWithoutTheScheduler(): void
    {
        $user = $this->makeActiveUser($this->makePlan())->id;
        for ($i = 0; $i < 2499; $i++) TrafficLedger::add(['id' => 1, 'rate' => '1'], 'vless', [$user => [1, 2]]);
        Queue::assertPushedOn('traffic_fetch', \Illuminate\Foundation\Console\QueuedCommand::class);
        Queue::assertPushed(\Illuminate\Foundation\Console\QueuedCommand::class, 1);
        Queue::pushedJobs()[\Illuminate\Foundation\Console\QueuedCommand::class][0]['job']->handle(app(\Illuminate\Contracts\Console\Kernel::class));
        $this->assertSame([2499, 4998], $this->usage($user));
        $this->assertSame(['1' => [2499, 4998]], $this->userStatistics());
        $this->assertNothingWaits();
    }

    public function testTheOlderNodeInterfacesAreCountedToo(): void
    {
        $user = $this->makeActiveUser($this->makePlan())->id;
        // As TrojanTidalabController passes them on: whatever the node sent.
        (new UserService())->trafficFetch(['id' => 1, 'rate' => '1.5', 'group_id' => ['1']], 'trojan', [(string)$user => ['10', 20.0]]);
        (new UserService())->trafficFetch(['id' => 1, 'rate' => '1.5', 'group_id' => ['1']], 'trojan', []);
        // Nothing a node can send holds up the traffic of the others.
        (new UserService())->trafficFetch(['id' => 1, 'rate' => '1.5', 'group_id' => ['1']], 'trojan', [(string)$user => [INF, null], '' => ["\xff", 'x'], 9 => []]);
        $this->artisan('traffic:update')->assertExitCode(0);
        $this->assertSame([[15, 30], ['1.5' => [10, 20]]], [$this->usage($user), $this->userStatistics()]);
    }

    public function testAnIdleNodeLeavesNoReceipts(): void
    {
        $this->push([], 'report-00000001')->assertOk();
        $this->assertNull(Cache::get('SERVER_PUSH_SEEN_VLESS_1_report-00000001'));
        $this->assertNotNull(Cache::get('SERVER_VLESS_LAST_PUSH_AT_1'));
        $this->assertSame(0, (int)Cache::get('SERVER_VLESS_ONLINE_USER_1'));
    }
}
