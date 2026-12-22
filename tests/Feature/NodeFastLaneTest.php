<?php

namespace Tests\Feature;

use App\Http\Middleware\TrustProxies;
use App\Models\User;
use App\Node\Changes;
use App\Node\FastLane;
use App\Node\OnlineCounts;
use App\Support\Application;
use App\Utils\CacheKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Tests\Feature\Concerns\PanelFixtures;
use Tests\TestCase;

/**
 * App\Node\FastLane answers for Laravel, so it has to say what Laravel says
 * or nothing. The tests that need Redis run like NodeLifecycleSimulationTest:
 * IRBOARD_NODE_SIMULATION=1 with a disposable Redis.
 */
class NodeFastLaneTest extends TestCase
{
    use PanelFixtures;

    private const BOOT = 'the settings of this test';

    protected function tearDown(): void
    {
        Request::setTrustedProxies([], -1);
        parent::tearDown();
    }

    public function testTheClientAddressIsTheOneLaravelSees(): void
    {
        $remotes = ['127.0.0.1', '10.0.0.5', '203.0.113.9', '::1', '2001:db8::1'];
        $forwarded = [
            null, '', '198.51.100.7', '198.51.100.7, 10.0.0.9', '198.51.100.7,127.0.0.1', '10.0.0.9, 198.51.100.7, 10.1.1.1',
            '198.51.100.7:4711', '[2001:db8::7]:4711, 10.0.0.9', '2001:db8::7', 'unknown, 198.51.100.7', 'unknown', 'garbage, 10.0.0.9',
            '10.0.0.8, 10.0.0.9', ' 198.51.100.7 ,, 10.0.0.9 ', '198.51.100.7, ::1', '127.0.0.1', '[::1]', '1.2.3, 10.0.0.9', "198.51.100.7\t, 10.0.0.9",
        ];
        $trusted = ['', '*', ' * ', '127.0.0.1', '127.0.0.1,10.0.0.0/8', ' 127.0.0.1 , ::1 ', ',', '0.0.0.0/0,::/0', '2001:db8::/32,127.0.0.1', '198.51.100.7'];
        foreach ($trusted as $setting) {
            config(['app.trusted_proxies' => $setting]);
            foreach ($remotes as $remote) {
                foreach ($forwarded as $header) {
                    $server = ['REMOTE_ADDR' => $remote] + ($header === null ? [] : ['HTTP_X_FORWARDED_FOR' => $header]);
                    $request = Request::create('/api/v1/server/UniProxy/user', 'GET', [], [], [], $server);
                    (new TrustProxies(app('config')))->handle($request, function () {});
                    $this->assertSame((string)$request->ip(), FastLane::clientIp($server, $setting, base_path()), json_encode([$setting, $server]));
                }
            }
        }
    }

    private function useRedis(): void
    {
        if (getenv('IRBOARD_NODE_SIMULATION') !== '1') $this->markTestSkipped('Set IRBOARD_NODE_SIMULATION=1 with a disposable Redis to run node simulations.');
        $prefix = 'irboard-lane-' . bin2hex(random_bytes(10)) . ':';
        config(['database.redis.options.prefix' => $prefix, 'cache.default' => 'redis', 'cache.prefix' => $prefix, 'v2board.server_token' => 'lane-token',
            'app.key' => 'base64:' . base64_encode(str_repeat('t', 32))]);
        foreach (['default', 'cache'] as $connection) Redis::purge($connection);
        Cache::purge('redis');
        $this->setUpPanel();
        $this->createInstallTables(['v2_server_vless', 'v2_server_hysteria', 'v2_server_vmess', 'v2_server_route']);
        DB::table('v2_server_group')->insert(['id' => 1, 'name' => 'group', 'created_at' => 1, 'updated_at' => 1]);
        $node = ['id' => 7, 'name' => 'node', 'group_id' => '["1"]', 'host' => 'a.example.test', 'port' => 443, 'server_port' => 443, 'rate' => '1', 'created_at' => 1, 'updated_at' => 1];
        DB::table('v2_server_vless')->insert($node + ['tls' => 0, 'network' => 'tcp']);
        DB::table('v2_server_hysteria')->insert($node + ['version' => 2, 'up_mbps' => 0, 'down_mbps' => 0]);
        DB::table('v2_server_vmess')->insert($node + ['network' => 'tcp', 'tls' => 0]);
        // As under php-fpm with a boot cache.
        $boot = new \ReflectionProperty(Application::class, 'bootId');
        $boot->setAccessible(true);
        $boot->setValue($this->app, self::BOOT);
    }

    private function lane(string $question, array $server = [], array $query = [], string $boot = self::BOOT): ?array
    {
        $query += ['node_type' => 'vless', 'node_id' => '7', 'token' => 'lane-token'];
        return (new FastLane(config()->all(), $boot, base_path()))
            ->answer($question, $query, $server + ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => 'V2bX/v1.17.0']);
    }

    private function laravel(string $question, array $headers = [], array $query = [])
    {
        return $this->get('/api/v1/server/UniProxy/' . $question . '?' . http_build_query($query + ['node_type' => 'vless', 'node_id' => 7, 'token' => 'lane-token']), $headers);
    }

    /** The online counts speak for everyone two minutes after the first report. */
    private function completeCounts(): void
    {
        Redis::connection('cache')->hset(Cache::getStore()->getPrefix() . OnlineCounts::HASH, 'complete', time() - 1);
    }

    public function testItRepeatsWhatLaravelSaid(): void
    {
        $this->useRedis();
        $user = $this->makeActiveUser($this->makePlan(), ['device_limit' => 3]);
        $free = $this->makeActiveUser($this->makePlan());
        foreach (['user', 'config', 'alivelist'] as $question) $this->assertNull($this->lane($question, ['HTTP_IF_NONE_MATCH' => '"' . str_repeat('a', 40) . '"']), 'before Laravel said anything');

        $users = $this->laravel('user', ['X-Response-Format' => 'msgpack'])->assertOk()->headers->get('ETag');
        $config = $this->laravel('config')->assertOk();
        $this->assertSame([304, ['ETag' => $users], ''], $this->lane('user', ['HTTP_IF_NONE_MATCH' => $users]));
        $this->assertNull($this->lane('user'), 'the list itself comes from Laravel');
        $this->assertNull($this->lane('user', ['HTTP_IF_NONE_MATCH' => $config->headers->get('ETag')]));
        $this->assertSame([304, ['ETag' => $config->headers->get('ETag')], ''], $this->lane('config', ['HTTP_IF_NONE_MATCH' => 'W/' . $config->headers->get('ETag')]));
        $this->assertSame([200, ['Content-Type' => $config->headers->get('Content-Type'), 'ETag' => $config->headers->get('ETag')], $config->getContent()], $this->lane('config'));

        // Online counts: from the records until the hash knows all of them.
        $this->postJson('/api/v1/server/UniProxy/alive?node_type=vless&node_id=7&token=lane-token', [$user->id => ['192.0.2.1_7', '192.0.2.2_7'], $free->id => ['192.0.2.3_7']])->assertOk();
        $this->assertSame([$user->id => 2], $this->laravel('alivelist')->assertOk()->json('alive'));
        $this->assertNull($this->lane('alivelist'));
        $this->completeCounts();
        $this->assertNull($this->lane('alivelist'), 'nobody has said yet who has a device limit');
        foreach ([[$user->id => ['192.0.2.1_7']], [$user->id => []], [$free->id => ['192.0.2.4_7'], $user->id => ['192.0.2.1_7', '192.0.2.5_7']]] as $report) {
            $this->postJson('/api/v1/server/UniProxy/alive?node_type=vless&node_id=7&token=lane-token', $report)->assertOk();
            $laravel = $this->laravel('alivelist')->assertOk();
            $this->assertSame([$user->id => count($report[$user->id])], $laravel->json('alive'));
            $this->assertSame([200, ['Content-Type' => $laravel->headers->get('Content-Type')], $laravel->getContent()], $this->lane('alivelist'));
        }
        DB::table('v2_user')->update(['device_limit' => 0]);
        $this->assertSame('{"alive":{}}', $this->laravel('alivelist')->getContent());
        $this->assertSame('{"alive":{}}', $this->lane('alivelist')[2]);
    }

    public function testItLeavesTheSameTraces(): void
    {
        $this->useRedis();
        $this->makeActiveUser($this->makePlan());
        foreach (['vless' => 'vless', 'v2ray' => 'vmess', 'hysteria2' => 'hysteria'] as $asked => $type) {
            $checked = CacheKey::get('SERVER_' . strtoupper($type) . '_LAST_CHECK_AT', 7);
            $reporter = CacheKey::get('NODE_REPORTER_IP', $type . '#7');
            $etag = $this->laravel('user', ['X-Forwarded-For' => '203.0.113.50'], ['node_type' => $asked])->assertOk()->headers->get('ETag');
            $laravel = [Cache::get($reporter), gettype(Cache::get($checked))];
            $this->assertSame('203.0.113.50', $laravel[0]);
            Cache::forget($checked);
            Cache::forget($reporter);
            $this->assertSame(304, $this->lane('user', ['HTTP_IF_NONE_MATCH' => $etag, 'HTTP_X_FORWARDED_FOR' => '203.0.113.50'], ['node_type' => $asked])[0]);
            $this->assertSame($laravel, [Cache::get($reporter), gettype(Cache::get($checked))]);
            $this->assertEqualsWithDelta(time(), Cache::get($checked), 2);
            $redis = Redis::connection('cache');
            $this->assertEqualsWithDelta(3600, $redis->ttl(Cache::getStore()->getPrefix() . $checked), 2);
            $this->assertEqualsWithDelta(86400, $redis->ttl(Cache::getStore()->getPrefix() . $reporter), 2);
        }
    }

    public function testEveryChangeSendsTheNodeBackToLaravel(): void
    {
        $this->useRedis();
        $plan = $this->makePlan();
        $user = $this->makeActiveUser($plan, ['device_limit' => 2]);
        $this->postJson('/api/v1/server/UniProxy/alive?node_type=vless&node_id=7&token=lane-token', [$user->id => ['192.0.2.1_7'], 999 => ['192.0.2.1_7']])->assertOk();
        $this->completeCounts();
        $route = DB::table('v2_server_route')->insertGetId(['remarks' => 'route', 'match' => '["a.test"]', 'action' => 'block', 'created_at' => 1, 'updated_at' => 1]);
        $settle = function () {
            $users = $this->laravel('user')->assertOk()->headers->get('ETag');
            $config = $this->laravel('config')->assertOk()->headers->get('ETag');
            $this->laravel('alivelist')->assertOk();
            return function (string $boot = self::BOOT) use ($users, $config) {
                return array_map(function ($answer) { return $answer !== null; }, [
                    'user' => $this->lane('user', ['HTTP_IF_NONE_MATCH' => $users], [], $boot),
                    'config' => $this->lane('config', ['HTTP_IF_NONE_MATCH' => $config], [], $boot),
                    'alivelist' => $this->lane('alivelist', [], [], $boot),
                ]);
            };
        };
        $all = ['user' => true, 'config' => true, 'alivelist' => true];
        $none = ['user' => false, 'config' => false, 'alivelist' => false];
        $this->assertSame($all, $settle()());
        $this->assertSame($none, $settle()('other settings'));

        $usersOnly = ['user' => false, 'config' => true, 'alivelist' => false];
        foreach ([
            'ban' => [$usersOnly, function () use ($user) { $user->banned = 1; $user->save(); }],
            'new account' => [$usersOnly, function () use ($plan) { $this->makeActiveUser($plan); }],
            'grant' => [$usersOnly, function () use ($user) { DB::table('v2_user_group')->insert(['user_id' => $user->id, 'group_id' => 1, 'created_at' => 1, 'updated_at' => 1]); }],
            'node' => [$none, function () { DB::table('v2_server_vless')->where('id', 7)->update(['server_port' => 8443]); }],
            'another node' => [$none, function () { DB::table('v2_server_hysteria')->where('id', 7)->update(['server_port' => 8443]); }],
            'route' => [$none, function () use ($route) { DB::table('v2_server_route')->where('id', $route)->update(['match' => '["b.test"]']); }],
            'group' => [$none, function () { DB::table('v2_server_group')->where('id', 1)->update(['addon_enabled' => 1, 'price_per_gb' => 10]); }],
            'login' => [$all, function () use ($user) { DB::table('v2_user')->where('id', $user->id)->update(['last_login_at' => time()]); }],
            'the look at the node tables is due' => [$none, function () { Cache::forget(Changes::NODES_CHECKED); }],
            'an account ran out' => [['user' => false, 'config' => true, 'alivelist' => true], function () {
                $key = (new \App\Node\UserList(['1']))->key();
                Cache::put($key, ['until' => time() - 1] + Cache::get($key), 60);
            }],
            'said five minutes ago' => [['user' => true, 'config' => false, 'alivelist' => true], function () {
                $note = Cache::get(FastLane::CONFIG_OF . 'vless#7');
                $this->assertEqualsWithDelta(time() + FastLane::NOTE_AGE, $note['until'], 2);
                Cache::put(FastLane::CONFIG_OF . 'vless#7', ['until' => time() - 1] + $note, 60);
            }],
            'cache cleared' => [$none, function () { Cache::flush(); $this->completeCounts(); }],
        ] as $what => [$answers, $change]) {
            $asked = $settle();
            $this->assertSame($all, $asked(), 'before: ' . $what);
            $change();
            $this->assertSame($answers, $asked(), $what);
        }
    }

    public function testWhateverIsUnusualIsLeftToLaravel(): void
    {
        $this->useRedis();
        $this->makeActiveUser($this->makePlan());
        $etag = ['HTTP_IF_NONE_MATCH' => $this->laravel('user')->assertOk()->headers->get('ETag')];
        $this->assertNotNull($this->lane('user', $etag));
        foreach ([
            ['token' => 'wrong'], ['token' => ''], ['token' => ['lane-token']], ['token' => 'lane-token '], ['node_id' => '07'], ['node_id' => '7 '], ['node_id' => '-7'], ['node_id' => ['7']],
            ['node_id' => '8'], ['node_id' => ''], ['node_type' => 'VLESS'], ['node_type' => 'vless#7'], ['node_type' => ''], ['node_type' => ['vless']], ['node_type' => 'trojan'],
        ] as $query) {
            $this->assertNull($this->lane('user', $etag, $query), json_encode($query));
        }
        foreach ([
            ['CONTENT_TYPE' => 'application/json'], ['HTTP_ORIGIN' => 'https://panel.test'], ['HTTP_REFERER' => 'https://panel.test/'], ['HTTP_USER_AGENT' => 'python-requests/2.31'], ['HTTP_USER_AGENT' => 'x QQ/1'],
            ['HTTP_IF_NONE_MATCH' => '*'],
        ] as $server) {
            $this->assertNull($this->lane('user', $server + $etag), json_encode($server));
        }
        foreach ([
            ['v2board.server_token' => null], ['cache.default' => 'array'], ['database.redis.client' => 'predis'], ['database.redis.cache.url' => 'redis://localhost'],
            ['database.redis.cache.scheme' => 'tls'], ['database.redis.options.serializer' => 1], ['database.redis.cache.port' => 1],
        ] as $setting) {
            $before = [key($setting) => config(key($setting))];
            config($setting);
            try {
                $this->assertNull(@$this->lane('user', $etag), json_encode($setting));
            } catch (\RedisException $e) {
                $this->assertSame(['database.redis.cache.port' => 1], $setting);
            }
            $config = config()->all();
            \Illuminate\Support\Arr::forget($config, key($setting));
            if (reset($before) !== null) \Illuminate\Support\Arr::set($config, key($setting), reset($before));
            config()->set($config);
        }
        $this->assertNotNull($this->lane('user', $etag));
    }

    public function testOnlineCountsForgetWhoIsGone(): void
    {
        $this->useRedis();
        $user = $this->makeActiveUser($this->makePlan(), ['device_limit' => 2]);
        $redis = Redis::connection('cache');
        $hash = Cache::getStore()->getPrefix() . OnlineCounts::HASH;
        $report = function (array $online) { $this->postJson('/api/v1/server/UniProxy/alive?node_type=vless&node_id=7&token=lane-token', $online)->assertOk(); };
        $report([$user->id => ['192.0.2.1_7'], 555 => ['192.0.2.2_7']]);
        $this->assertGreaterThan(time() + 100, (int)$redis->hget($hash, 'complete'), 'records from before may live that long');
        $this->completeCounts();
        // The record of 555 and its count run out together.
        $this->assertSame('1:', substr($redis->hget($hash, 555), 0, 2));
        $this->assertEqualsWithDelta($redis->ttl(Cache::getStore()->getPrefix() . 'ALIVE_IP_USER_555'), (int)substr($redis->hget($hash, 555), 2) - time(), 1);
        $redis->hset($hash, 555, '1:' . (time() - 1));
        $redis->hset($hash, $user->id, '4:' . (time() - 1));
        $this->assertSame([], $this->laravel('alivelist')->json('alive'));
        Cache::forget(OnlineCounts::HASH . '_SWEPT');
        $report([$user->id => ['192.0.2.1_7']]);
        $this->assertFalse((bool)$redis->hexists($hash, 555));
        $this->assertSame([$user->id => 1], $this->laravel('alivelist')->json('alive'));
    }
}
