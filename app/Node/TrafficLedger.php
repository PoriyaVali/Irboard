<?php

namespace App\Node;

use App\Services\AddonBillingService;
use Illuminate\Cache\RedisStore;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

/**
 * Traffic that nodes have reported and the database does not have yet.
 *
 * A report used to become three queue jobs that each carried all of it: one
 * added the bytes to the accounts' counters in Redis, two wrote the day's
 * statistics, a row per account and one for the node. With fifty nodes that
 * was tens of thousands of row updates a minute, mostly of the same rows, and
 * an hour of reports kept by Horizon.
 *
 * Now a report is appended to two lists in one atomic step together with its
 * receipt. Once a minute traffic:update adds up what all nodes sent and writes
 * each row once: from one list the accounts, from the other the statistics,
 * so that a problem with one does not hold up the other.
 *
 * Reports of a node that some accounts pay for by the gigabyte still go
 * through the queue: TrafficFetchJob charges their wallets.
 */
final class TrafficLedger
{
    private const ACCOUNTS = 'v2board_traffic_accounts';
    private const STATISTICS = 'v2board_traffic_statistics';
    /** Counters of TrafficFetchJob, by user id. */
    private const COUNTERS = ['v2board_upload_traffic', 'v2board_download_traffic'];

    /**
     * Reports waiting after which the queue is asked to write them, in case
     * the scheduler does not run. Normally a minute brings far fewer.
     */
    private const TOO_MANY = 2000;

    private const ADD = <<<'LUA'
if ARGV[1] ~= '0' and not redis.call('set', KEYS[1], 1, 'ex', ARGV[1], 'nx') then
    return 0
end
redis.call('rpush', KEYS[3], ARGV[2])
return redis.call('rpush', KEYS[2], ARGV[2])
LUA;

    /**
     * Sets aside what is there now, all of it at the same moment, unless there
     * still is a batch. The first entry of the first list names the batch.
     */
    private const TAKE = <<<'LUA'
local n = #KEYS / 2
if redis.call('exists', KEYS[n + 1]) == 0 then
    local found = false
    for i = 1, n do
        if redis.call('exists', KEYS[i]) == 1 then
            redis.call('rename', KEYS[i], KEYS[n + i])
            found = true
        end
    end
    if not found then
        return false
    end
    redis.call('lpush', KEYS[n + 1], ARGV[1])
end
return redis.call('lindex', KEYS[n + 1], 0)
LUA;

    private const DONE = <<<'LUA'
if redis.call('lindex', KEYS[1], 0) == ARGV[1] then
    redis.call('del', unpack(KEYS))
end
LUA;

    /**
     * Whether a node's traffic is counted here.
     *
     * @param array $server the node, with the groups it serves
     */
    public static function takes(array $server): bool
    {
        if (!Cache::getStore() instanceof RedisStore) {
            return false;
        }
        $groups = $server['group_id'] ?? [];
        if (is_string($groups)) {
            $groups = json_decode($groups, true);
        }
        return !array_intersect(array_map('strval', (array)$groups), array_map('strval', array_keys(AddonBillingService::paidGroups())));
    }

    /**
     * Adds one report, unless it was added before.
     *
     * @param array       $server  the node; its rate counts as it is now
     * @param array       $data    user id => [upload, download]
     * @param string|null $receipt names the report; null when the node does not
     */
    public static function add(array $server, string $type, array $data, ?string $receipt = null): void
    {
        if (!$data) {
            return;
        }
        // The older node interfaces pass on whatever the node sent, and one
        // report that cannot be read would hold up all that come after it.
        foreach ($data as $userId => $bytes) {
            $data[$userId] = [(int)($bytes[0] ?? 0), (int)($bytes[1] ?? 0)];
        }
        $report = json_encode([$type, (int)$server['id'], (string)$server['rate'], strtotime(date('Y-m-d')), $data], JSON_THROW_ON_ERROR);
        $waiting = Redis::eval(self::ADD, 3, 'v2board_traffic_received:' . $receipt, self::ACCOUNTS, self::STATISTICS, $receipt === null ? 0 : 86400, $report);
        if ($waiting >= self::TOO_MANY && $waiting % 500 === 0) {
            Artisan::queue('traffic:update')->onQueue('traffic_fetch');
        }
    }

    /** Whether there is anything to write, a batch left behind included. */
    public static function hasTraffic(): bool
    {
        $sources = [self::ACCOUNTS, self::STATISTICS, ...self::COUNTERS];
        return Redis::exists(...$sources, ...array_map(static function ($source) { return $source . ':writing'; }, $sources)) > 0;
    }

    /**
     * Has $write add to the accounts what they used, each byte once.
     *
     * @param callable $write function (array $uploads, array $downloads): void, bytes by user id
     */
    public static function writeAccounts(callable $write): void
    {
        self::write([self::ACCOUNTS, ...self::COUNTERS], static function (iterable $reports, array $uploads, array $downloads) use ($write) {
            foreach ($reports as [, , $rate, , $data]) {
                foreach ($data as $id => [$upload, $download]) {
                    $uploads[$id] = ($uploads[$id] ?? 0) + (int)($upload * $rate);
                    $downloads[$id] = ($downloads[$id] ?? 0) + (int)($download * $rate);
                }
            }
            $write($uploads, $downloads);
        });
    }

    /**
     * Has $write add the traffic to the statistics, each byte once.
     *
     * @param callable $write function (array $users, array $servers): void, the
     *                        rows of v2_stat_user and v2_stat_server to add to
     */
    public static function writeStatistics(callable $write): void
    {
        self::write([self::STATISTICS], static function (iterable $reports) use ($write) {
            $users = $servers = [];
            foreach ($reports as [$type, $server, $rate, $day, $data]) {
                $servers["{$type}:{$server}:{$day}"] = $servers["{$type}:{$server}:{$day}"]
                    ?? ['server_id' => $server, 'server_type' => $type, 'u' => 0, 'd' => 0, 'record_type' => 'd', 'record_at' => $day];
                $total = &$servers["{$type}:{$server}:{$day}"];
                foreach ($data as $id => [$upload, $download]) {
                    $total['u'] += $upload;
                    $total['d'] += $download;
                    $key = "{$rate}:{$id}:{$day}";
                    if (isset($users[$key])) {
                        $users[$key]['u'] += $upload;
                        $users[$key]['d'] += $download;
                    } else {
                        $users[$key] = ['user_id' => (int)$id, 'server_rate' => $rate, 'u' => $upload, 'd' => $download, 'record_type' => 'd', 'record_at' => $day];
                    }
                }
                unset($total);
            }
            $write(array_values($users), array_values($servers));
        });
    }

    /**
     * The batch is set aside first and deleted after the transaction that
     * writes it, and that transaction notes the batch in `settings`. If the
     * process dies or the database fails before the commit, the next run
     * writes the same batch; if it dies after, the next run finds the note.
     *
     * @param string[] $sources a list of reports, and maybe hashes of counters
     */
    private static function write(array $sources, callable $write): void
    {
        $taken = array_map(static function ($source) { return $source . ':writing'; }, $sources);
        // Twice, so that a batch left behind does not hold up the current one.
        for ($round = 0; $round < 2; $round++) {
            $batch = Redis::eval(self::TAKE, 2 * count($sources), ...$sources, ...$taken, ...[Str::random(20)]);
            if (!$batch) {
                return;
            }
            DB::transaction(static function () use ($sources, $taken, $batch, $write) {
                $note = ['key' => $sources[0] . ':written'];
                $written = DB::table('settings')->where($note)->lockForUpdate()->value('value');
                // Two runs can have taken the same batch. While this one waited
                // for the note, the other may have written it and the next.
                if ($written !== $batch && Redis::lindex($taken[0], 0) === $batch) {
                    $write(self::reports($taken[0]), ...array_map(static function ($hash) {
                        return array_map('intval', Redis::hgetall($hash) ?: []);
                    }, array_slice($taken, 1)));
                    DB::table('settings')->updateOrInsert($note, ['value' => $batch, 'updated_at' => date('Y-m-d H:i:s')]);
                }
            }, 3);
            Redis::eval(self::DONE, count($taken), ...$taken, ...[$batch]);
        }
    }

    /** The reports of a batch, a hundred at a time: there may be a night's worth of them. */
    private static function reports(string $list): \Generator
    {
        for ($from = 1; $reports = Redis::lrange($list, $from, $from + 99); $from += 100) {
            foreach ($reports as $report) {
                yield json_decode($report, true);
            }
        }
    }
}
