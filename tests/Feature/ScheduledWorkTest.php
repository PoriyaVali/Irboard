<?php

namespace Tests\Feature;

use App\Console\Commands\FixLogsPermissionsCommand;
use App\Http\Controllers\V1\User\TelegramController;
use App\Jobs\OrderHandleJob;
use App\Protocols\Mihomo\ProtocolRegistry as Registry;
use App\Services\ServerService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\PanelFixtures;
use Tests\TestCase;

/** What the scheduler runs every minute or hour, and how much of it it reads. */
class ScheduledWorkTest extends TestCase
{
    use PanelFixtures;

    protected function setUp(): void
    {
        parent::setUp(); $this->setUpPanel();
        $this->createInstallTables(array_merge(array_map(function ($type) { return 'v2_server_' . $type; }, array_merge([
            'shadowsocks', 'vmess', 'vless', 'trojan', 'hysteria', 'tuic', 'anytls', 'v2node', 'mdns', 'trusttunnel', 'route',
        ], Registry::types())), ['v2_mirror_export', 'v2_notice', 'v2_knowledge', 'v2_plan_prices']));
        foreach ([1, 2] as $id) DB::table('v2_server_group')->insert(['id' => $id, 'name' => 'group ' . $id, 'created_at' => time(), 'updated_at' => time()]);
        config(['app.key' => 'base64:' . base64_encode(str_repeat('s', 32)), 'v2board.telegram_bot_token' => 'scheduled-work-token']);
    }

    private function node(string $table, array $attrs): int
    {
        return DB::table($table)->insertGetId(array_merge([
            'group_id' => json_encode(['1']), 'name' => 'node ' . uniqid(), 'rate' => '1', 'host' => uniqid('h') . '.example.test',
            'port' => 443, 'server_port' => 443, 'show' => 1, 'sort' => 1, 'created_at' => time(), 'updated_at' => time(),
        ], $attrs));
    }

    private function countQueries(callable $run, string $like = ''): int
    {
        $count = 0;
        DB::listen(function ($query) use (&$count, $like) {
            if ($like === '' || stripos($query->sql, $like) !== false) $count++;
        });
        $run();
        return $count;
    }

    public function testCheckOrderQueuesOnlyTheOrdersTheJobActsOn(): void
    {
        $user = $this->makeUser();
        $old = time() - OrderHandleJob::CANCEL_UNPAID_AFTER - 60;
        $young = $this->makeOrder($user, ['status' => 0, 'created_at' => time() - 600]);
        $expired = $this->makeOrder($user, ['status' => 0, 'created_at' => $old]);
        $paid = $this->makeOrder($user, ['status' => 1, 'created_at' => time() - 30]);
        $this->makeOrder($user, ['status' => 2, 'created_at' => $old]);
        $this->makeOrder($user, ['status' => 3, 'created_at' => $old]);

        Bus::fake([OrderHandleJob::class]);
        Artisan::call('check:order');

        $queued = [];
        Bus::assertDispatched(OrderHandleJob::class, function ($job) use (&$queued) {
            $queued[] = (function () { return $this->tradeNo; })->call($job);
            return true;
        });
        // Oldest first, as before.
        $this->assertSame([$expired->trade_no, $paid->trade_no], $queued);

        // The job leaves a young unpaid order alone, which is why it is no
        // longer queued at all.
        (new OrderHandleJob($young->trade_no))->handle();
        $this->assertSame(0, (int)DB::table('v2_order')->where('id', $young->id)->value('status'));
    }

    public function testLogPermissionsAreOnlyFixedWhenSomethingIsOff(): void
    {
        $dir = sys_get_temp_dir() . '/irb-logs-' . uniqid();
        mkdir($dir . '/sub', 0775, true);
        chmod($dir, 0775);
        chmod($dir . '/sub', 0775);
        file_put_contents($dir . '/sub/laravel.log', 'x');
        chmod($dir . '/sub/laravel.log', 0775);
        $uid = fileowner($dir);
        $gid = filegroup($dir);
        try {
            $this->assertFalse(FixLogsPermissionsCommand::needsFixing($dir, $uid, $gid));
            // Owned by someone else (a log root wrote first).
            $this->assertTrue(FixLogsPermissionsCommand::needsFixing($dir, $uid + 1, $gid));
            $this->assertTrue(FixLogsPermissionsCommand::needsFixing($dir, $uid, $gid + 1));
            // A new day's file, created 0644.
            file_put_contents($dir . '/sub/laravel-new.log', 'x');
            chmod($dir . '/sub/laravel-new.log', 0644);
            $this->assertTrue(FixLogsPermissionsCommand::needsFixing($dir, $uid, $gid));
            chmod($dir . '/sub/laravel-new.log', 0775);
            $this->assertFalse(FixLogsPermissionsCommand::needsFixing($dir, $uid, $gid));
            $this->assertTrue(FixLogsPermissionsCommand::needsFixing($dir . '/missing', $uid, $gid));
        } finally {
            @unlink($dir . '/sub/laravel.log');
            @unlink($dir . '/sub/laravel-new.log');
            @rmdir($dir . '/sub');
            @rmdir($dir);
        }
    }

    public function testANodeSnapshotListsTheSameNodes(): void
    {
        $this->node('v2_server_vless', ['tls' => 0, 'network' => 'tcp']);
        $this->node('v2_server_trojan', ['group_id' => json_encode(['2'])]);
        $this->node('v2_server_vmess', ['tls' => 0, 'network' => 'tcp', 'group_id' => json_encode(['1', '2'])]);
        $plan = $this->makePlan();
        $one = $this->makeActiveUser($plan, ['group_id' => 1]);
        $two = $this->makeActiveUser($plan, ['group_id' => 2]);
        Cache::put(\App\Utils\CacheKey::get('SERVER_VLESS_LAST_CHECK_AT', 1), time(), 600);

        $live = [];
        foreach ([$one, $two] as $user) {
            $live[$user->id] = (new ServerService())->getAvailableServers($user);
        }
        $this->assertCount(2, $live[$one->id]);
        $this->assertCount(2, $live[$two->id]);

        $snap = [];
        $nodeReads = $this->countQueries(function () use ($one, $two, &$snap) {
            ServerService::snapshot(function () use ($one, $two, &$snap) {
                foreach ([$one, $two, $one] as $user) {
                    $snap[$user->id] = (new ServerService())->getAvailableServers($user);
                }
            });
        }, 'from "v2_server_vless"');
        // The lists above left the nodes prepared.
        $this->assertSame(0, $nodeReads);
        foreach ([$one, $two] as $user) {
            $this->assertSame(json_encode($live[$user->id]), json_encode($snap[$user->id]));
        }
    }

    public function testAnEditedNodeIsInTheNextSubscription(): void
    {
        $this->node('v2_server_vless', ['tls' => 0, 'network' => 'tcp']);
        $plan = $this->makePlan();
        $users = [$this->makeActiveUser($plan, ['group_id' => 1]), $this->makeActiveUser($plan, ['group_id' => 1])];
        $names = function () use ($users) {
            $lists = array_map(function ($user) {
                return array_column((new ServerService())->getAvailableServers($user), 'name');
            }, $users);
            $this->assertSame($lists[0], $lists[1]);
            return $lists[0];
        };
        $reads = function (callable $change) use ($names, &$listed) {
            $change();
            return $this->countQueries(function () use ($names, &$listed) {
                $listed = [$names(), $names()];
                $this->assertSame($listed[0], $listed[1]);
                $listed = $listed[0];
            }, 'from "v2_server_vless"');
        };
        $before = $names();
        $this->assertCount(1, $before);
        $this->assertSame(0, $reads(function () {}), 'the tables were read although nothing changed');

        // By a model, by a query, in a transaction, or a node of another type.
        $this->assertSame(1, $reads(function () { \App\Models\ServerVless::find(1)->update(['name' => 'renamed']); }));
        $this->assertSame(['renamed'], $listed);
        $this->assertSame(1, $reads(function () { DB::table('v2_server_vless')->where('id', 1)->update(['show' => 0]); }));
        $this->assertSame([], $listed);
        $this->assertSame(1, $reads(function () {
            DB::transaction(function () { DB::table('v2_server_vless')->where('id', 1)->update(['show' => 1]); });
        }));
        $this->assertSame(['renamed'], $listed);
        $this->assertSame(1, $reads(function () { $this->node('v2_server_trojan', ['name' => 'second']); }));
        $this->assertCount(2, $listed);
        // A heartbeat is no edit, and still shows at once.
        $online = function () use ($users) {
            return array_column((new ServerService())->getAvailableServers($users[0]), 'is_online', 'type');
        };
        $this->assertEquals(['vless' => 0, 'trojan' => 0], $online());
        $this->assertSame(0, $reads(function () { Cache::put(\App\Utils\CacheKey::get('SERVER_VLESS_LAST_CHECK_AT', 1), time(), 600); }));
        $this->assertEquals(['vless' => 1, 'trojan' => 0], $online());
    }

    public function testANodeSnapshotIsReadAgainOnceItIsAMinuteOld(): void
    {
        $this->node('v2_server_vless', ['tls' => 0, 'network' => 'tcp']);
        $user = $this->makeActiveUser($this->makePlan(), ['group_id' => 1]);
        ServerService::snapshot(function () use ($user) {
            $this->assertCount(1, (new ServerService())->getAvailableServers($user));
            $this->node('v2_server_vless', ['tls' => 0, 'network' => 'tcp']);
            $this->assertCount(1, (new ServerService())->getAvailableServers($user), 'read once');

            $property = new \ReflectionProperty(ServerService::class, 'snapshot');
            $property->setAccessible(true);
            $snapshot = $property->getValue();
            $snapshot['at'] -= 60;
            $property->setValue(null, $snapshot);
            $this->assertCount(2, (new ServerService())->getAvailableServers($user), 'read again');
        });
        $property = new \ReflectionProperty(ServerService::class, 'snapshot');
        $property->setAccessible(true);
        $this->assertNull($property->getValue(), 'closed after the build');
    }

    public function testTheBotUsernameIsKeptPerToken(): void
    {
        // Kept from an earlier call: no request leaves for Telegram (none
        // could here), and the answer is the same as it was.
        Cache::put('TELEGRAM_BOT_USERNAME_' . sha1('scheduled-work-token'), 'panel_bot', TelegramController::USERNAME_TTL);
        $response = (new TelegramController())->getBotInfo();
        $this->assertSame(['data' => ['username' => 'panel_bot']], json_decode($response->getContent(), true));
        $this->assertSame('panel_bot', TelegramController::botUsername());

        // Another token is another bot, asked about afresh.
        config(['v2board.telegram_bot_token' => 'another-token']);
        $this->assertNull(Cache::get('TELEGRAM_BOT_USERNAME_' . sha1('another-token')));
    }

    /** @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testTheMirrorBuildRendersWhatEveryAccountShares(): void
    {
        config(['mirror.flags' => ['general' => 'doctormobile']]);
        Cache::put('TELEGRAM_BOT_USERNAME_' . sha1('scheduled-work-token'), 'panel_bot', TelegramController::USERNAME_TTL);
        $this->node('v2_server_vless', ['tls' => 0, 'network' => 'tcp']);
        $plan = $this->makePlan(['capacity_limit' => 10]);
        $users = [$this->makeActiveUser($plan), $this->makeActiveUser($plan), $this->makeActiveUser($plan)];

        $counts = $this->countQueries(function () {
            $this->assertSame(0, Artisan::call('mirror:build'));
        }, 'count(*) as count');
        // PlanService::countActiveUsers, once for the build instead of once per account.
        $this->assertSame(1, $counts);

        $payloads = DB::table('v2_mirror_export')->orderBy('user_id')->pluck('payload', 'user_id')->all();
        $this->assertSame(array_map(function ($u) { return $u->id; }, $users), array_keys($payloads));
        $plans = [];
        foreach ($payloads as $id => $json) {
            $payload = json_decode($json, true);
            $this->assertSame('{"data":{"username":"panel_bot"}}', $payload['telegramBot']);
            $this->assertArrayHasKey('knowledge', $payload);
            $plans[] = $payload['plan'];
            // Still the account's own node list and file.
            $this->assertCount(1, json_decode($payload['serverFetch'], true)['data']);
            $this->assertNotSame('', $payload['subscribes'][0]['body']);
            // Same keys, same order as before: the relay and the stored hash
            // see the same document.
            $this->assertSame(['user_id', 'api_subjects', 'subscribes', 'getSubscribe', 'info', 'commConfig', 'notice',
                'knowledge', 'plan', 'telegramBot', 'serverFetch', 'reserved', 'checkLogin'], array_keys($payload));
        }
        $this->assertCount(1, array_unique($plans));
        $this->assertSame(
            (new \App\Http\Controllers\V1\User\PlanController())->fetch(
                tap(\Illuminate\Http\Request::create('/'), function ($r) use ($users) { $r->merge(['user' => ['id' => $users[0]->id]]); })
            )->getContent(),
            $plans[0]
        );
    }
}
