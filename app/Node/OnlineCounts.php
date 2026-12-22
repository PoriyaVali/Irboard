<?php

namespace App\Node;

use App\Services\UserService;
use Illuminate\Cache\RedisStore;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Support\Facades\Cache;

/**
 * How many devices each account has online, over all nodes.
 *
 * UniProxyController::alive() keeps one record per account: which node saw
 * which addresses, and when. Every node asks for the resulting counts each
 * pull interval, and collecting them meant a query over all accounts and one
 * key per account with a device limit, again after every report of any node.
 * Now the count is noted in one Redis hash in the same step that stores the
 * record, and the answer is that hash.
 *
 * A field is "count:until"; `until` is when the record itself expires. The
 * hash only speaks for everyone once each record from before it has expired,
 * so it says from when on that is (COMPLETE). Until then, and with a cache
 * other than phpredis, the records are read as before.
 *
 * fromHash() is also what FastLane uses, without Laravel.
 */
final class OnlineCounts
{
    public const HASH = 'NODE_ONLINE_COUNTS';
    /** The accounts nodes need counts for: {ids: [id => true], versions, until}. */
    public const LIMITED = 'NODE_ONLINE_LIMITED';
    private const COMPLETE = 'complete';

    /**
     * Notes counts through a pipeline of the connection that stores the
     * records, while the accounts' locks are held.
     *
     * @param \Redis         $pipe
     * @param array<int,int> $counts account id => devices
     * @param int            $keepFor seconds the records are kept
     */
    public static function note($pipe, string $prefix, array $counts, int $keepFor): void
    {
        $until = time() + $keepFor;
        $fields = [];
        foreach ($counts as $id => $count) {
            $fields[$id] = $count . ':' . $until;
        }
        if ($fields) {
            $pipe->hMSet($prefix . self::HASH, $fields);
            $pipe->hSetNx($prefix . self::HASH, self::COMPLETE, $until + 1);
            $pipe->expire($prefix . self::HASH, 86400);
        }
    }

    /** The same for a single record that was stored through the cache. */
    public static function noteOne(int $id, int $count, int $keepFor): void
    {
        $connection = self::connection();
        if ($connection !== null) {
            $connection->pipeline(function ($pipe) use ($id, $count, $keepFor) {
                self::note($pipe, Cache::getStore()->getPrefix(), [$id => $count], $keepFor);
            });
        }
    }

    /**
     * Devices per account with a device limit that may connect right now.
     *
     * @return array<int,int>|null null while the hash cannot answer
     */
    public static function all(): ?array
    {
        $connection = self::connection();
        if ($connection === null) {
            return null;
        }
        $hash = $connection->hgetall(Cache::getStore()->getPrefix() . self::HASH);
        $counts = self::fromHash(is_array($hash) ? $hash : [], time());
        return $counts === null ? null : array_intersect_key($counts, self::limited());
    }

    /** Whether all() answers, so that nothing has to be collected from the records. */
    public static function answers(): bool
    {
        $connection = self::connection();
        $complete = $connection === null ? null : $connection->hget(Cache::getStore()->getPrefix() . self::HASH, self::COMPLETE);
        return is_numeric($complete) && $complete <= time();
    }

    /**
     * @param array<int|string,string> $hash as Redis has it
     * @return array<int,int>|null
     */
    public static function fromHash(array $hash, int $now): ?array
    {
        if (!is_numeric($hash[self::COMPLETE] ?? null) || $hash[self::COMPLETE] > $now) {
            return null;
        }
        unset($hash[self::COMPLETE]);
        $counts = [];
        foreach ($hash as $id => $value) {
            $split = strpos($value, ':');
            if ((int)substr($value, $split + 1) > $now) {
                $counts[$id] = (int)substr($value, 0, $split);
            }
        }
        return $counts;
    }

    /**
     * Drops accounts that went offline, now and then. Only fields that still
     * hold what was read: a node may report one of them at this very moment.
     */
    public static function sweep(): void
    {
        $connection = self::connection();
        if ($connection === null || !Cache::add(self::HASH . '_SWEPT', 1, 300)) {
            return;
        }
        $key = Cache::getStore()->getPrefix() . self::HASH;
        $gone = [];
        foreach ($connection->hgetall($key) ?: [] as $id => $value) {
            if ($id !== self::COMPLETE && (int)substr($value, strpos($value, ':') + 1) <= time()) {
                array_push($gone, $id, $value);
            }
        }
        foreach (array_chunk($gone, 2000) as $fields) {
            $connection->eval(<<<'LUA'
for i = 1, #ARGV, 2 do
    if redis.call('hget', KEYS[1], ARGV[i]) == ARGV[i + 1] then
        redis.call('hdel', KEYS[1], ARGV[i])
    end
end
LUA
            , 1, $key, ...$fields);
        }
    }

    /** @return array<int,bool> by account id */
    private static function limited(): array
    {
        $limited = Cache::get(self::LIMITED);
        if (!is_array($limited) || time() > $limited['until'] || !Changes::current($limited['versions'])) {
            $versions = Changes::versions([Changes::USERS]);
            $ids = array_map('intval', (new UserService())->getDeviceLimitedUsers(true));
            // Expires as the list of counts always did; what the panel itself
            // changes is seen at once.
            $limited = ['ids' => array_fill_keys($ids, true), 'versions' => $versions, 'until' => time() + 60];
            Cache::put(self::LIMITED, $limited, 86400);
        }
        return $limited['ids'];
    }

    private static function connection(): ?PhpRedisConnection
    {
        $store = Cache::getStore();
        $connection = $store instanceof RedisStore ? $store->connection() : null;
        return $connection instanceof PhpRedisConnection ? $connection : null;
    }
}
