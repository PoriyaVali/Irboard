<?php

namespace Tests\Feature;

use App\Models\User;
use App\Protocols\Mihomo\ProtocolRegistry as Registry;
use App\Services\ServerService;
use App\Services\UserService;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\PanelFixtures;
use Tests\TestCase;

/** What every node and every subscription asks the panel each minute. */
class NodeHotPathTest extends TestCase
{
    use PanelFixtures;

    protected function setUp(): void
    {
        parent::setUp(); $this->setUpPanel();
        $this->createInstallTables(array_map(function ($type) { return 'v2_server_' . $type; }, array_merge([
            'shadowsocks', 'vmess', 'vless', 'trojan', 'hysteria', 'tuic', 'anytls', 'v2node', 'mdns', 'trusttunnel', 'route',
        ], Registry::types())));
        foreach ([1, 2] as $id) DB::table('v2_server_group')->insert(['id' => $id, 'name' => 'group ' . $id, 'created_at' => time(), 'updated_at' => time()]);
        config(['app.key' => 'base64:' . base64_encode(str_repeat('t', 32)), 'v2board.server_token' => 'hot-path-token']);
    }

    private function schemaQueries(callable $run): int
    {
        $count = 0;
        DB::listen(function ($query) use (&$count) {
            if (stripos($query->sql, 'sqlite_master') !== false || stripos($query->sql, 'information_schema') !== false) $count++;
        });
        $run();
        return $count;
    }

    public function testSubscriptionsAskForEachProtocolTableOnlyUntilItIsFound(): void
    {
        $user = $this->makeActiveUser($this->makePlan());
        $first = $this->schemaQueries(function () use ($user) { (new ServerService())->getAvailableServers($user); });
        $this->assertGreaterThan(0, $first);
        $this->assertSame(0, $this->schemaQueries(function () use ($user) { (new ServerService())->getAvailableServers($user); }));

        // On a database without the table (a new connection here, as in a
        // worker started before the update), it is asked about again until
        // the update adds it.
        $table = Registry::table('socks5');
        $create = DB::select('select sql from sqlite_master where name = ?', [$table])[0]->sql;
        DB::purge();
        $this->assertFalse((new ServerService())->getServer(1, 'socks5'));
        $this->assertFalse((new ServerService())->getServer(1, 'socks5'));
        DB::statement($create);
        $this->assertNull((new ServerService())->getServer(1, 'socks5'));
    }

    public function testTheNodeUserListIsTheSameWithoutUserModels(): void
    {
        $plan = $this->makePlan();
        $users = [
            $this->makeActiveUser($plan, ['speed_limit' => 23, 'device_limit' => 2]),
            $this->makeActiveUser($plan),
            $this->makeActiveUser($plan, ['banned' => 1]),
        ];
        $service = new ServerService();
        $models = $service->getAvailableUsers([(string)$plan->group_id])->map(function ($user) {
            return array_filter($user->toArray(), function ($v) { return !is_null($v); });
        })->all();
        $rows = array_map(function ($row) {
            return array_filter((array)$row, function ($v) { return !is_null($v); });
        }, $service->getAvailableUsers([(string)$plan->group_id], true)->all());
        $this->assertCount(2, $rows);
        $this->assertSame(json_encode($models), json_encode($rows));
        $this->assertSame($users[0]->id, $rows[0]['id']);
        $this->assertSame(23, (int)$rows[0]['speed_limit']);
    }

    public function testDeviceLimitedUsersCanBeListedAsIds(): void
    {
        $plan = $this->makePlan();
        $limited = $this->makeActiveUser($plan, ['device_limit' => 2]);
        $this->makeActiveUser($plan, ['device_limit' => 0]);
        $this->makeActiveUser($plan, ['device_limit' => 2, 'banned' => 1]);
        $service = new UserService();
        $this->assertSame([$limited->id], array_map('intval', $service->getDeviceLimitedUsers(true)));
        $this->assertSame([$limited->id], $service->getDeviceLimitedUsers()->pluck('id')->all());
        $this->assertInstanceOf(User::class, $service->getDeviceLimitedUsers()->first());
    }
}
