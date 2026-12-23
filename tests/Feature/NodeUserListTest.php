<?php

namespace Tests\Feature;

use App\Models\User;
use App\Node\Changes;
use App\Node\UserList;
use App\Services\AddonBillingService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use MessagePack\BufferUnpacker;
use Tests\Feature\Concerns\PanelFixtures;
use Tests\TestCase;

/** The list of users that all nodes with the same groups share. */
class NodeUserListTest extends TestCase
{
    use PanelFixtures;

    private $reads = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->forgetPrices();
        $this->setUpPanel();
        $this->createInstallTables(['v2_server_shadowsocks', 'v2_server_vless', 'v2_server_route']);
        foreach ([1, 2, 3] as $id) DB::table('v2_server_group')->insert(['id' => $id, 'name' => 'group ' . $id, 'created_at' => time(), 'updated_at' => time()]);
        config(['app.key' => 'base64:' . base64_encode(str_repeat('t', 32)), 'v2board.server_token' => 'user-list-token']);
        DB::listen(function ($query) {
            if (strncmp($query->sql, 'select', 6) === 0 && strpos($query->sql, 'transfer_enable') !== false) $this->reads++;
        });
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

    /** @return array<int,array> the users a node with these groups is given, by id */
    private function users(array $groups = ['1']): array
    {
        [, $body] = (new UserList($groups))->whole('json');
        return array_column(json_decode($body, true)['users'], null, 'id');
    }

    /** What the text V2bX hashes looks like for the users it has. */
    private static function hash(array $users): string
    {
        ksort($users);
        return sha1(implode("\n", array_map(function ($user) {
            return $user['id'] . ',' . ($user['speed_limit'] ?? 0) . ',' . ($user['device_limit'] ?? 0) . ',' . $user['uuid'];
        }, $users)));
    }

    /** Applies the changes since $etag to $users as V2bX does. */
    private function follow(array $users, string $etag): array
    {
        $changes = (new UserList(['1']))->changesSince('"' . $etag . '"');
        $this->assertNotNull($changes);
        $changes = (new BufferUnpacker($changes))->unpack();
        $this->assertSame($etag, $changes['base']);
        // May name one that came and went since: nothing to remove then.
        foreach ($changes['del'] as $id) unset($users[$id]);
        foreach ($changes['set'] as $user) $users[$user['id']] = $user;
        ksort($users);
        $this->assertSame($changes['hash'], self::hash($users));
        return $users;
    }

    public function testTheDatabaseIsReadOnceForAllNodesUntilSomethingChanges(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeActiveUser($plan, ['speed_limit' => 5]);
        $other = $this->makeActiveUser($plan);
        $this->reads = 0;
        $this->assertSame([$user->id, $other->id], array_keys($this->users()));
        $read = $this->reads;
        $this->assertGreaterThan(0, $read);
        for ($node = 0; $node < 5; $node++) {
            (new UserList(['1']))->whole('msgpack');
            $this->users();
        }
        // What an account does all day long is no change.
        $user->last_login_at = time();
        $user->save();
        DB::table('v2_user')->where('id', $user->id)->update(['balance' => 5000]);
        $this->users();
        $this->assertSame($read, $this->reads);

        $user->banned = 1;
        $user->save();
        $this->assertSame([$other->id], array_keys($this->users()));
        DB::table('v2_user')->where('id', $other->id)->update(['device_limit' => 3]);
        $this->assertSame(3, $this->users()[$other->id]['device_limit']);
        DB::table('v2_user')->where('id', $user->id)->delete();
        DB::update('update v2_user set banned = 1');
        $this->assertSame([], $this->users());
        // As v2board:update runs its statements.
        DB::select(DB::raw('UPDATE v2_user SET banned = 0'));
        $this->assertSame([$other->id], array_keys($this->users()));
        DB::unprepared('DELETE FROM v2_user');
        $this->assertSame([], $this->users());
        $this->assertSame('{"users":[]}', (new UserList(['1']))->whole('json')[1]);
    }

    public function testEveryWayIntoAGroupIsFollowed(): void
    {
        $plan = $this->makePlan();
        $member = $this->makeActiveUser($plan);
        $guest = $this->makeActiveUser($plan, ['group_id' => 2]);
        $this->assertSame([$member->id], array_keys($this->users()));
        $grant = DB::table('v2_user_group')->insertGetId(['user_id' => $guest->id, 'group_id' => 1, 'created_at' => time(), 'updated_at' => time()]);
        $this->assertSame([$member->id, $guest->id], array_keys($this->users()));
        $this->assertSame([$guest->id], array_keys($this->users(['2'])));
        $this->assertSame([$member->id, $guest->id], array_keys($this->users(['2', '1', '1'])));
        DB::table('v2_user_group')->where('id', $grant)->update(['expired_at' => time() - 1]);
        $this->assertSame([$member->id], array_keys($this->users()));
    }

    public function testATransactionCountsOnceItIsCommitted(): void
    {
        $user = $this->makeActiveUser($this->makePlan());
        $etag = (new UserList(['1']))->etag();
        $version = Changes::versions([Changes::USERS]);
        DB::transaction(function () use ($user, $version) {
            DB::transaction(function () use ($user) {
                DB::table('v2_user')->where('id', $user->id)->update(['speed_limit' => 9]);
            });
            // Renewed here, the version would be given to a list another
            // process reads from the rows as they still are for everyone else.
            $this->assertSame($version, Changes::versions([Changes::USERS]));
        });
        $this->assertNotSame($version, $committed = Changes::versions([Changes::USERS]));
        $this->assertNotSame($etag, (new UserList(['1']))->etag());

        try {
            DB::transaction(function () use ($user) {
                DB::table('v2_user')->where('id', $user->id)->update(['speed_limit' => 10]);
                throw new \RuntimeException('changed its mind');
            });
        } catch (\RuntimeException $e) {
        }
        DB::transaction(function () {
            DB::table('v2_plan')->update(['name' => 'nothing a node knows about']);
        });
        $this->assertSame($committed, Changes::versions([Changes::USERS]));
        $this->assertSame(9, $this->users()[$user->id]['speed_limit']);
    }

    public function testTheListIsPreparedAgainWhenTheFirstAccountRunsOut(): void
    {
        $plan = $this->makePlan();
        $this->makeActiveUser($plan, ['expired_at' => null]);
        $until = function () {
            $list = new UserList(['1']);
            $list->etag();
            return Cache::get($list->key())['until'] - time();
        };
        // Nothing to wait for: edits made outside the panel decide.
        $this->assertEqualsWithDelta(Changes::maxAge(60), $until(), 1);
        $user = $this->makeActiveUser($plan, ['expired_at' => time() + 7]);
        $this->assertEqualsWithDelta(7, $until(), 1);
        DB::table('v2_user')->where('id', $user->id)->update(['expired_at' => null, 'group_id' => 2]);
        $this->assertEqualsWithDelta(Changes::maxAge(60), $until(), 1);
        // A grant ends with its last second, an account one second later.
        DB::table('v2_user_group')->insert(['user_id' => $user->id, 'group_id' => 1, 'expired_at' => $end = time() + 5, 'created_at' => time(), 'updated_at' => time()]);
        $until();
        $this->assertSame($end - 1, Cache::get((new UserList(['1']))->key())['until']);
        $this->assertCount(2, $this->users());
        $head = Cache::get($key = (new UserList(['1']))->key());
        Cache::put($key, ['until' => time() - 1] + $head, 60);
        DB::table('v2_user_group')->getConnection()->getPdo()->exec('UPDATE v2_user_group SET expired_at = ' . (time() - 1)); // unseen, as time passes unseen
        $this->assertCount(1, $this->users());
    }

    public function testAWalletOnlyMattersWhereAGroupHasAPrice(): void
    {
        DB::table('v2_server_group')->where('id', 3)->update(['addon_enabled' => 1, 'price_per_gb' => 5000]);
        $user = $this->makeActiveUser($this->makePlan(), ['balance' => 0]);
        DB::table('v2_user_group')->insert(['user_id' => $user->id, 'group_id' => 3, 'is_paid' => 1, 'created_at' => time(), 'updated_at' => time()]);
        $this->assertSame([], $this->users(['3']));
        $this->users(['1']);
        DB::table('v2_user')->where('id', $user->id)->update(['balance' => 100000]);
        $this->reads = 0;
        $this->users(['1']);
        $this->assertSame(0, $this->reads, 'a deposit made every node read all users');
        $this->assertSame([$user->id], array_keys($this->users(['3'])));
        DB::table('v2_user')->where('id', $user->id)->update(['balance' => 0]);
        $this->assertSame([], $this->users(['3']));
        // The group stops costing anything: the grant is good without money.
        DB::table('v2_server_group')->where('id', 3)->update(['addon_enabled' => 0]);
        $this->assertSame([$user->id], array_keys($this->users(['3'])));
    }

    public function testChangesLeadFromEveryEarlierListToTheCurrentOne(): void
    {
        $plan = $this->makePlan();
        $ids = [];
        for ($i = 0; $i < 60; $i++) $ids[] = $this->makeActiveUser($plan, ['speed_limit' => $i % 3 ?: null])->id;
        mt_srand(7);
        $had = [];
        for ($step = 0; $step < 25; $step++) {
            $had[(new UserList(['1']))->etag()] = $this->users();
            $id = $ids[mt_rand(0, count($ids) - 1)];
            switch ($step % 5) {
                case 0: DB::table('v2_user')->where('id', $id)->update(['banned' => mt_rand(0, 1)]); break;
                case 1: DB::table('v2_user')->where('id', $id)->update(['speed_limit' => [null, 0, 7][mt_rand(0, 2)], 'device_limit' => [null, 0, 2][mt_rand(0, 2)]]); break;
                case 2: $ids[] = $this->makeActiveUser($plan)->id; break;
                case 3: DB::table('v2_user')->where('id', $id)->update(['uuid' => 'odd, but, possible-' . $step]); break;
                case 4: DB::table('v2_user')->where('id', $id)->delete(); DB::table('v2_user')->update(['banned' => 0]); break;
            }
        }
        $now = $this->users();
        foreach ($had as $etag => $users) {
            if ($etag !== (new UserList(['1']))->etag()) {
                $this->assertEquals($now, $this->follow($users, $etag));
            }
        }
    }

    /** One such account kept the Xray and Mihomo cores of V2bX, and so everybody on the node, down. */
    public function testAUuidIsListedOnce(): void
    {
        $plan = $this->makePlan();
        $first = $this->makeActiveUser($plan, ['uuid' => '11111111-1111-4111-8111-111111111111']);
        $second = $this->makeActiveUser($plan, ['uuid' => '22222222-2222-4222-8222-222222222222']);
        $same = $this->makeActiveUser($plan, ['uuid' => $first->uuid]);
        $without = $this->makeActiveUser($plan, ['uuid' => '']);
        Log::spy();
        [$etag] = (new UserList(['1']))->whole('json');
        $users = $this->users();
        $this->assertSame([$first->id, $second->id], array_keys($users));
        // Prepared again because of another user: nothing new to say about these.
        DB::table('v2_user')->where('id', $second->id)->update(['speed_limit' => 7]);
        $users = $this->follow($users, $etag);
        $this->assertSame(7, $users[$second->id]['speed_limit']);
        Log::shouldHaveReceived('warning')->once()->with(\Mockery::on(function ($message) use ($same, $without) {
            return strpos($message, ": {$same->id}, {$without->id}") !== false;
        }));

        // The first owner leaves, and the uuid is the other account's.
        [$etag] = (new UserList(['1']))->whole('json');
        DB::table('v2_user')->where('id', $first->id)->update(['banned' => 1]);
        $users = $this->follow($users, $etag);
        $this->assertSame([$second->id, $same->id], array_keys($users));
        $this->assertSame($first->uuid, $users[$same->id]['uuid']);
        // And both have their own again.
        [$etag] = (new UserList(['1']))->whole('json');
        DB::table('v2_user')->where('id', $first->id)->update(['banned' => 0, 'uuid' => '33333333-3333-4333-8333-333333333333']);
        $this->assertSame([$first->id, $second->id, $same->id], array_keys($this->follow($users, $etag)));
    }

    public function testTheWholeListIsSentWhenChangesAreUnknownOrNotWorthIt(): void
    {
        $plan = $this->makePlan();
        $rows = [];
        for ($i = 0; $i < 300; $i++) $rows[] = ['email' => $i . '@example.com', 'password' => 'x', 'uuid' => 'uuid-' . $i, 'token' => md5($i), 'group_id' => 1, 'transfer_enable' => 1, 'expired_at' => null, 'created_at' => 1, 'updated_at' => 1];
        foreach (array_chunk($rows, 50) as $chunk) DB::table('v2_user')->insert($chunk);
        $first = (new UserList(['1']))->etag();
        $this->assertNull((new UserList(['1']))->changesSince(''));
        $this->assertNull((new UserList(['1']))->changesSince('"' . str_repeat('a', 40) . '"'));
        $this->assertCount(300, $before = $this->users());
        DB::table('v2_user')->where('id', '<=', 100)->update(['speed_limit' => 1]);
        $this->follow($before, $first);
        DB::table('v2_user')->where('id', '<=', 200)->update(['speed_limit' => 2]);
        $second = (new UserList(['1']))->etag();
        $this->assertNull((new UserList(['1']))->changesSince($first), 'two thirds of the list as changes');

        // The memory of earlier changes got lost, or belongs to another list.
        DB::table('v2_user')->where('id', 1)->update(['speed_limit' => 3]);
        $this->assertNotNull((new UserList(['1']))->changesSince($second));
        Cache::forget((new UserList(['1']))->key() . '_STEPS');
        $this->assertNull((new UserList(['1']))->changesSince($second));
        $third = (new UserList(['1']))->etag();
        DB::table('v2_user')->where('id', 1)->update(['speed_limit' => 4]);
        $this->assertNotNull((new UserList(['1']))->changesSince($third));
        $this->assertNull((new UserList(['1']))->changesSince($second));
        // The list itself was pushed out of the cache.
        Cache::forget((new UserList(['1']))->key() . '_CONTENT');
        Cache::forget((new UserList(['1']))->key() . '_JSON');
        $this->assertCount(300, $this->users());
        Cache::flush();
        $this->assertCount(300, $this->users());
        $this->assertNull((new UserList(['1']))->changesSince($third));
    }

    public function testANodeGetsWhatItAsksFor(): void
    {
        DB::table('v2_server_shadowsocks')->insert(['id' => 1, 'name' => 'node', 'group_id' => '["1"]', 'host' => 'a.example.test', 'port' => 443, 'server_port' => 443, 'rate' => '1', 'cipher' => 'aes-128-gcm', 'created_at' => 1, 'updated_at' => 1]);
        $user = $this->makeActiveUser($this->makePlan(), ['speed_limit' => 4]);
        $url = '/api/v1/server/UniProxy/user?node_type=shadowsocks&node_id=1&token=user-list-token';
        $old = ['X-Response-Format' => 'msgpack'];
        $new = $old + ['X-User-Delta' => '1'];

        $first = $this->get($url, $new)->assertOk()->assertHeaderMissing('X-User-Delta');
        $etag = $first->headers->get('ETag');
        $this->assertSame([['id' => $user->id, 'uuid' => $user->uuid, 'speed_limit' => 4]], (new BufferUnpacker($first->getContent()))->unpack()['users']);
        foreach ([$new, $old, []] as $headers) {
            $this->get($url, $headers + ['If-None-Match' => $etag])->assertStatus(304)->assertHeader('ETag', $etag);
            $this->get($url, $headers + ['If-None-Match' => 'W/' . $etag])->assertStatus(304);
        }

        DB::table('v2_user')->where('id', $user->id)->update(['speed_limit' => 6]);
        $changed = $this->get($url, $new + ['If-None-Match' => $etag])->assertOk()->assertHeader('X-User-Delta', '1')->assertHeader('Content-Type', 'application/x-msgpack');
        $this->assertNotSame($etag, $changed->headers->get('ETag'));
        $body = (new BufferUnpacker($changed->getContent()))->unpack();
        $this->assertSame([trim($etag, '"'), [['id' => $user->id, 'uuid' => $user->uuid, 'speed_limit' => 6]], []], [$body['base'], $body['set'], $body['del']]);
        // Everyone who did not ask for changes gets the whole list.
        $whole = $this->get($url, $old + ['If-None-Match' => $etag])->assertOk()->assertHeaderMissing('X-User-Delta');
        $this->assertSame($changed->headers->get('ETag'), $whole->headers->get('ETag'));
        $this->assertSame(['users'], array_keys((new BufferUnpacker($whole->getContent()))->unpack()));
        $this->get($url, ['X-User-Delta' => '1', 'If-None-Match' => $etag])->assertOk()->assertHeaderMissing('X-User-Delta')->assertJsonPath('users.0.speed_limit', 6);
    }
}
