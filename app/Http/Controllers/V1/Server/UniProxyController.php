<?php

namespace App\Http\Controllers\V1\Server;

use App\Http\Controllers\Controller;
use App\Node\Changes;
use App\Node\FastLane;
use App\Node\OnlineCounts;
use App\Node\UserList;
use App\Protocols\Mihomo\Gateway;
use App\Services\NodeIntervals;
use App\Services\ServerService;
use App\Services\UserService;
use App\Utils\CacheKey;
use App\Utils\Helper;
use App\Utils\Xhttp;
use Illuminate\Cache\RedisStore;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class UniProxyController extends Controller
{
    private $nodeType;
    private $nodeInfo;
    private $nodeId;
    private $serverService;
    /** @var string|null version of the node tables nodeInfo was read from; null when nothing is published */
    private $nodesVersion;

    public function __construct(Request $request)
    {
        $token = $request->input('token');
        if (empty($token)) {
            abort(500, 'token is null');
        }
        if ($token !== config('v2board.server_token')) {
            abort(500, 'token is error');
        }
        $this->nodeType = $request->input('node_type');
        if ($this->nodeType === 'v2ray') $this->nodeType = 'vmess';
        if ($this->nodeType === 'hysteria2') $this->nodeType = 'hysteria';
        $this->nodeId = $request->input('node_id');
        $this->serverService = new ServerService();
        if (app()->bootId() !== null) {
            $this->nodesVersion = Changes::nodes(Changes::maxAge(NodeIntervals::pull()));
        }
        $this->nodeInfo = $this->serverService->getServer($this->nodeId, $this->nodeType);
        if (!$this->nodeInfo) abort(500, 'server is not exist');
    }

    /**
     * Leaves what FastLane needs to answer this node's next request without
     * starting Laravel, while neither the nodes nor the settings change.
     */
    private function publish(string $key, array $answer): void
    {
        if ($this->nodesVersion !== null) {
            Cache::put($key . $this->nodeType . '#' . $this->nodeInfo->id, $answer + [
                'boot' => app()->bootId(), 'nodes' => $this->nodesVersion, 'until' => time() + FastLane::NOTE_AGE,
            ], FastLane::NOTE_AGE);
        }
    }

    // node status heartbeat (cpu/mem/uptime...) - V2bX posts this every 60s
    public function status(Request $request)
    {
        Cache::put(CacheKey::get('SERVER_' . strtoupper($this->nodeType) . '_LAST_CHECK_AT', $this->nodeInfo->id), time(), 3600);
        $this->rememberReporter($request);
        // The load itself used to be thrown away, so the admin had no way to
        // see a node running out of CPU, memory or disk until users
        // complained. Kept for five minutes: a node that stops reporting stops
        // showing a load rather than showing a stale one.
        $load = self::nodeLoad($request->json()->all(), $request->userAgent());
        if ($load !== null) {
            Cache::put(CacheKey::get('SERVER_' . strtoupper($this->nodeType) . '_LOAD_STATUS', $this->nodeInfo->id), $load, 300);
        }
        return response([
            'data' => true
        ]);
    }

    /**
     * The parts of V2bX's status report the admin is shown, or null when the
     * report carries none of them.
     *
     * The node's version rides along: V2bX 1.7.2+ names itself in the
     * User-Agent ("V2bX/v1.7.2"). Older builds sent resty's generic one, so
     * after an update there was no way to see which nodes still ran the old
     * build. Null for those, and for anything that is not a plain version.
     *
     * @return array|null
     */
    public static function nodeLoad($status, ?string $userAgent = null): ?array
    {
        if (!is_array($status) || !isset($status['cpu'])) {
            return null;
        }
        $pair = function ($v) {
            if (!is_array($v)) return null;
            return ['total' => (int)($v['total'] ?? 0), 'used' => (int)($v['used'] ?? 0)];
        };
        return [
            'cpu' => round((float)$status['cpu'], 1),
            'mem' => $pair($status['mem'] ?? null),
            'swap' => $pair($status['swap'] ?? null),
            'disk' => $pair($status['disk'] ?? null),
            'version' => self::nodeVersion($userAgent),
            'node' => self::nodeHealth($status['node'] ?? null),
            'updated_at' => time(),
        ];
    }

    /**
     * What V2bX says about the node itself (V2bX 1.12+): whether it serves,
     * how many users it has, and its current problem, such as a port in use
     * or a certificate it cannot get. Null when the report carries none. The
     * problem is shown on the admin page, so it is plain bounded text.
     *
     * @return array|null
     */
    public static function nodeHealth($node): ?array
    {
        if (!is_array($node)) {
            return null;
        }
        $error = is_string($node['error'] ?? null) ? trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $node['error'])) : '';
        return [
            'serving' => (bool)($node['serving'] ?? false),
            'users' => max(0, (int)($node['users'] ?? 0)),
            'error' => $error === '' ? null : mb_substr($error, 0, 300),
        ];
    }

    /**
     * "v1.7.2" from "V2bX/v1.7.2", or null. Strict on purpose: the value ends
     * up in the admin page, and a node's header is not something to echo.
     */
    public static function nodeVersion(?string $userAgent): ?string
    {
        if ($userAgent !== null && preg_match('#^V2bX/(v?\d[0-9A-Za-z.+-]{0,31})$#', trim($userAgent), $m)) {
            return $m[1];
        }
        return null;
    }

    /**
     * Where this node's V2bX reports from. The server-config agent opens the
     * ports of the nodes whose V2bX runs on the panel's own server, and this
     * is how it knows which those are, CDN or relay in front of them or not.
     * A day, so a V2bX restarting or briefly down does not close its port.
     */
    private function rememberReporter(Request $request): void
    {
        $ip = (string)$request->ip();
        if ($ip === '') return;
        Cache::put(CacheKey::get('NODE_REPORTER_IP', $this->nodeType . '#' . $this->nodeInfo->id), $ip, 86400);
    }

    // 后端获取用户
    public function user(Request $request)
    {
        $prevMemoryLimit = ini_get('memory_limit');
        ini_set('memory_limit', '512M');
        try {
            Cache::put(CacheKey::get('SERVER_' . strtoupper($this->nodeType) . '_LAST_CHECK_AT', $this->nodeInfo->id), time(), 3600);
            $this->rememberReporter($request);
            $list = new UserList($this->serverService->nodeUserGroups($this->nodeType, $this->nodeInfo));
            $this->publish(FastLane::USERS_OF, ['list' => $list->key()]);
            $ifNoneMatch = (string)$request->header('If-None-Match', '');
            if ($ifNoneMatch !== '' && strpos($ifNoneMatch, $list->etag()) !== false) {
                return response('', 304, ['ETag' => '"' . $list->etag() . '"']);
            }
            $msgpack = strpos((string)$request->header('X-Response-Format', ''), 'msgpack') !== false;
            // A V2bX that can apply a change to the list it has says so.
            if ($msgpack && $request->header('X-User-Delta') === '1') {
                $changes = $list->changesSince($ifNoneMatch);
                if ($changes !== null) {
                    return response($changes, 200, ['Content-Type' => 'application/x-msgpack', 'X-User-Delta' => '1', 'ETag' => '"' . $list->etag() . '"']);
                }
            }
            [$eTag, $body] = $list->whole($msgpack ? 'msgpack' : 'json');
            return response($body, 200, ['Content-Type' => $msgpack ? 'application/x-msgpack' : 'application/json', 'ETag' => '"' . $eTag . '"']);
        } finally {
            if ($prevMemoryLimit !== false) {
                ini_set('memory_limit', $prevMemoryLimit);
            }
        }
    }

    // 后端提交数据
    public function push(Request $request)
    {
        // Reject malformed reports before counters, heartbeat or dedupe state
        // changes. A rejected batch may be corrected and retried under its id.
        $data = $this->trafficReport($request);
        $reportKey = $this->pushDedupeKey($request);
        $accept = function () use ($reportKey, $data) {
            $receipt = $reportKey === null ? null : Cache::get($reportKey);
            if ($receipt === true || $receipt === 1 || $receipt === '1') {
                return;
            }
            if ($data) {
                $server = $this->nodeInfo->toArray();
                $server['group_id'] = $this->serverService->nodeUserGroups($this->nodeType, $this->nodeInfo);
                $received = (new UserService())->trafficFetch($server, $this->nodeType, $data, $reportKey);
                if ($reportKey !== null && !$received && !Cache::put($reportKey, true, 86400)) {
                    throw new \RuntimeException('Could not save traffic report receipt.');
                }
            }
            Cache::put(CacheKey::get('SERVER_' . strtoupper($this->nodeType) . '_ONLINE_USER', $this->nodeInfo->id), count($data), max(180, 3 * NodeIntervals::push()));
            Cache::put(CacheKey::get('SERVER_' . strtoupper($this->nodeType) . '_LAST_PUSH_AT', $this->nodeInfo->id), time(), 3600);
        };
        if ($reportKey === null || !$data) {
            $accept();
        } else {
            // Concurrent retries wait for the first attempt. After a partial
            // dispatch the next attempt resumes at the first unfinished job.
            try {
                Cache::lock($reportKey . ':lock', 120)->block(3, $accept);
            } catch (LockTimeoutException $e) {
                abort(503, 'Traffic report is still being accepted.');
            }
        }

        return response([
            'data' => true
        ]);
    }

    private function trafficReport(Request $request): array
    {
        if ($request->isJson()) {
            try {
                $data = json_decode($request->getContent(), true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                abort(400, 'Invalid traffic JSON');
            }
        } else {
            $data = $request->request->all();
        }
        if (!is_array($data)) {
            throw ValidationException::withMessages(['traffic' => 'Traffic must map user ids to [upload, download] bytes.']);
        }
        $validated = [];
        $maxBytes = intdiv(PHP_INT_MAX, max(1, (int)ceil((float)$this->nodeInfo->rate)));
        foreach ($data as $uid => $counts) {
            if (filter_var($uid, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false || !is_array($counts) || array_keys($counts) !== [0, 1]) {
                throw ValidationException::withMessages(['traffic' => 'Each positive user id needs exactly [upload, download].']);
            }
            $bytes = [];
            foreach ($counts as $count) {
                $integer = (is_int($count) || (!$request->isJson() && is_string($count)))
                    ? filter_var($count, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) : false;
                if ($integer === false) {
                    throw ValidationException::withMessages(['traffic.' . $uid => 'Byte counts must be non-negative integers.']);
                }
                $bytes[] = $integer;
            }
            if ($bytes[0] > $maxBytes || $bytes[1] > $maxBytes - $bytes[0]) {
                throw ValidationException::withMessages(['traffic.' . $uid => 'Traffic counters exceed the supported integer range.']);
            }
            $validated[(int)$uid] = $bytes;
        }
        return $validated;
    }

    // The cache key for dispatch progress and the final receipt. Legacy nodes
    // without a report ID still submit each request as a separate batch.
    private function pushDedupeKey(Request $request): ?string
    {
        $id = (string)$request->header('X-Report-Id', '');
        if (!preg_match('/^[A-Za-z0-9_-]{8,64}$/', $id)) {
            return null;
        }
        return 'SERVER_PUSH_SEEN_' . strtoupper($this->nodeType) . '_' . $this->nodeInfo->id . '_' . $id;
    }

    // 后端获取在线数据
    public function alivelist(Request $request)
    {
        $alive = OnlineCounts::all();
        try {
            // Not Redis, or counts not complete yet: from the records.
            $alive = $alive ?? Cache::get('ALIVE_LIST');
            if ($alive === null) {
                $alive = Cache::lock('ALIVE_LIST:lock', 30)->block(3, function () {
                    return $this->readAliveList();
                });
            }
        } catch (LockTimeoutException $e) {
            abort(503, 'Online device counts are still being updated.');
        }
        return response()->json(['alive' => (object)$alive]);
    }

    private function readAliveList(): array
    {
        return Cache::remember('ALIVE_LIST', 60, function () {
            // Ids only: a User model for each of thousands of accounts was
            // most of this rebuild's time, and every node's report starts one.
            $ids = (new UserService())->getDeviceLimitedUsers(true);

            if (!$ids) {
                return [];
            }

            $keys = [];
            $idMap = [];
            foreach ($ids as $id) {
                $key = 'ALIVE_IP_USER_' . $id;
                $keys[] = $key;
                $idMap[$key] = (int)$id;
            }

            $results = Cache::many($keys);
            $alive = [];
            foreach ($results as $key => $data) {
                if (is_array($data) && isset($data['alive_ip'])) {
                    $alive[$idMap[$key]] = $data['alive_ip'];
                }
            }
            return $alive;
        });
    }

    // 后端提交在线数据
    public function alive(Request $request)
    {
        $data = $request->json()->all();
        if (empty($data)) {
            $data = $_POST;
        }
        if (empty($data)) {
            return response([
                'data' => true
            ]);
        }
        if (!is_array($data)) {
            return response([
                'error' => 'Invalid online data format'
            ], 400);
        }
        [$staleAfter, $keepFor] = self::aliveWindows(NodeIntervals::push());
        $nodeKey = $this->nodeType . $this->nodeInfo->id;
        $countUniqueIPs = config('v2board.device_limit_mode', 0) == 1;
        $merge = function ($devices, array $ips) use ($nodeKey, $staleAfter, $countUniqueIPs) {
            return self::mergeAliveReport($devices, $nodeKey, $ips, time(), $staleAfter, $countUniqueIPs);
        };
        $reports = [];
        foreach ($data as $uid => $ips) {
            if (filter_var($uid, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false || !is_array($ips)) {
                continue;
            }
            $reports[(int)$uid] = $ips;
        }
        try {
            // Users whose lock another node holds right now, and everything
            // when the cache is not Redis, take the one-by-one path below.
            foreach (self::storeAliveReports($reports, $merge, $keepFor) as $uid => $ips) {
                $key = 'ALIVE_IP_USER_' . $uid;
                Cache::lock($key . ':lock', 30)->block(3, function () use ($uid, $key, $ips, $keepFor, $merge) {
                    $record = $merge(Cache::get($key, []), $ips);
                    Cache::put($key, $record, $keepFor);
                    OnlineCounts::noteOne($uid, $record['alive_ip'], $keepFor);
                });
            }
        } catch (LockTimeoutException $e) {
            abort(503, 'Online report is still being updated.');
        } finally {
            // A retry can resend the full snapshot after a partial update.
            if (!OnlineCounts::answers()) {
                try {
                    // Serialize invalidation with an in-flight snapshot rebuild.
                    Cache::lock('ALIVE_LIST:lock', 30)->block(3, function () {
                        Cache::forget('ALIVE_LIST');
                    });
                } catch (LockTimeoutException $e) {
                    abort(503, 'Online device counts are still being updated.');
                }
            }
        }
        OnlineCounts::sweep();

        return response([
            'data' => true
        ]);
    }

    /**
     * A user's online record after this node's report: the node's addresses
     * replace its previous ones, other nodes' reports older than $staleAfter
     * are dropped, and alive_ip is the device count across what is left.
     */
    public static function mergeAliveReport($devices, string $nodeKey, array $ips, int $now, int $staleAfter, bool $countUniqueIPs): array
    {
        $devices = is_array($devices) ? $devices : [];
        unset($devices['alive_ip']);
        $devices[$nodeKey] = ['aliveips' => $ips, 'lastupdateAt' => $now];
        $unique = [];
        $count = 0;
        foreach ($devices as $node => $report) {
            if (!is_array($report) || $now - ($report['lastupdateAt'] ?? 0) > $staleAfter) {
                unset($devices[$node]);
                continue;
            }
            if ($countUniqueIPs) {
                foreach ($report['aliveips'] as $ip) {
                    $unique[explode('_', $ip, 2)[0]] = true;
                }
            } else {
                $count += count($report['aliveips']);
            }
        }
        $devices['alive_ip'] = $countUniqueIPs ? count($unique) : $count;
        return $devices;
    }

    /**
     * Stores a node's online report in a few Redis round trips: each user's
     * lock (the same key and owner check Cache::lock uses) taken in one
     * pipeline, the records read with one MGET, written and the locks
     * released in two more pipelines. One by one, that was a lock, a read, a
     * write and a release per user: about 6000 round trips for a node with
     * 1500 users online, every minute.
     *
     * Returns the reports it did not store: users whose lock another writer
     * holds, or all of them when the cache is not a phpredis store.
     *
     * @param array<int,array> $reports user id => addresses
     * @return array<int,array>
     */
    private static function storeAliveReports(array $reports, callable $merge, int $keepFor): array
    {
        $store = Cache::getStore();
        if (count($reports) < 2 || !$store instanceof RedisStore) {
            return $reports;
        }
        $data = $store->connection();
        $locks = $store->lockConnection();
        if (!$data instanceof PhpRedisConnection || !$locks instanceof PhpRedisConnection) {
            return $reports;
        }
        $prefix = $store->getPrefix();
        $owner = Str::random(16);
        $left = [];
        foreach (array_chunk($reports, 1000, true) as $chunk) {
            $keys = [];
            foreach (array_keys($chunk) as $uid) {
                $keys[$uid] = $prefix . 'ALIVE_IP_USER_' . $uid;
            }
            $acquired = $locks->pipeline(function ($pipe) use ($keys, $owner) {
                foreach ($keys as $key) {
                    $pipe->set($key . ':lock', $owner, ['nx', 'ex' => 30]);
                }
            });
            $mine = [];
            foreach (array_values(array_keys($keys)) as $i => $uid) {
                if (!empty($acquired[$i])) {
                    $mine[$uid] = $keys[$uid];
                } else {
                    $left[$uid] = $chunk[$uid];
                }
            }
            if (!$mine) {
                continue;
            }
            try {
                $stored = array_combine(array_keys($mine), $data->mget(array_values($mine)));
                $records = $counts = [];
                foreach ($mine as $uid => $key) {
                    $value = $stored[$uid];
                    $previous = $value === null || is_numeric($value) ? [] : @unserialize($value, ['allowed_classes' => false]);
                    $record = $merge($previous, $chunk[$uid]);
                    $records[$key] = serialize($record);
                    $counts[$uid] = $record['alive_ip'];
                }
                $data->pipeline(function ($pipe) use ($records, $counts, $prefix, $keepFor) {
                    foreach ($records as $key => $value) {
                        $pipe->setex($key, max(1, $keepFor), $value);
                    }
                    OnlineCounts::note($pipe, $prefix, $counts, max(1, $keepFor));
                });
            } finally {
                // As LuaScripts::releaseLock(), for all of them in one call.
                $locks->eval(<<<'LUA'
for i = 1, #KEYS do
    if redis.call('get', KEYS[i]) == ARGV[1] then
        redis.call('del', KEYS[i])
    end
end
LUA
                , count($mine), ...array_map(function ($key) { return $key . ':lock'; }, array_values($mine)), ...[$owner]);
            }
        }
        return $left;
    }

    /**
     * How long one node's report of a user's addresses counts, and how long
     * the user's record is kept, for a node reporting every $pushInterval
     * seconds.
     *
     * Both were fixed at 100 s and 120 s while nodes report once per push
     * interval. With that interval set above about 90 s a node's addresses
     * were dropped before its next report arrived: device counts came out
     * low and the device limit stopped holding. A report now counts until
     * the next one is due plus 40 s of slack, which is exactly the old
     * 100 s / 120 s at the default of 60 s.
     *
     * @return int[] [staleAfter, keepFor] in seconds
     */
    public static function aliveWindows(int $pushInterval): array
    {
        $staleAfter = max(100, $pushInterval + 40);
        return [$staleAfter, $staleAfter + 20];
    }

    /**
     * tls_settings as the node reads it: xver and server_port as strings.
     *
     * The admin form saves the REALITY Proxy Protocol choice (xver) as a
     * number, and V2bX up to 1.6.0 decoded the whole config as broken
     * because of it - that node never came up. Newer nodes accept either;
     * this keeps the ones not yet updated working.
     */
    /**
     * The node's network settings as V2bX's Xray core reads them. For XHTTP,
     * values typed as Xray types them and empty objects written as objects:
     * stored as the form sent them, an XHTTP node never came up.
     */
    private static function nodeNetworkSettings($network, $settings)
    {
        return $network === 'xhttp' ? Xhttp::forNode($settings) : $settings;
    }

    public static function nodeTlsSettings($settings)
    {
        if (!is_array($settings)) {
            return $settings;
        }
        foreach (['xver', 'server_port'] as $k) {
            if (isset($settings[$k]) && !is_string($settings[$k]) && is_scalar($settings[$k])) {
                $settings[$k] = (string)$settings[$k];
            }
        }
        return $settings;
    }

    // 后端获取配置
    public function config(Request $request)
    {
        if (\App\Protocols\Mihomo\ProtocolRegistry::has($this->nodeType)) {
            if ($this->nodeInfo->parent_id) {
                return response()->json([
                    'code' => 'node_has_parent',
                    'message' => 'برای نود دارای والد، V2bX را به شناسهٔ نود اصلی متصل کنید.',
                ], 409);
            }
            if (!Gateway::active($this->nodeInfo->toArray()) && (!\App\Protocols\Mihomo\ManagedServer::supports($this->nodeType) || !$this->nodeInfo->managed)) {
                return response()->json([
                    'code' => 'node_unmanaged',
                    'message' => 'این نود در حالت سرویس خارجی است یا هنوز ورودی سرور چندکاربره ندارد.',
                ], 501);
            }
        }
        switch ($this->nodeType) {
            case 'wireguard': case 'gostrelay': case 'ssh': case 'openvpn': case 'tailscale': case 'zerotier': case 'easytier':
                $response = Gateway::config($this->nodeType, $this->nodeInfo->toArray());
                break;
            case 'http': case 'socks5': case 'mieru': case 'shadowquic': case 'sudoku': case 'snell':
                $response = \App\Protocols\Mihomo\ManagedServer::config($this->nodeType, $this->nodeInfo->toArray());
                break;
            case 'mdns':
                $response = [
                    'server_port' => $this->nodeInfo->server_port,
                    'domain' => $this->nodeInfo->domain,
                    'encryption_method' => $this->nodeInfo->encryption_method,
                    'encryption_key' => $this->nodeInfo->encryption_key,
                    'node_secret' => Helper::getServerKey($this->nodeInfo->created_at, 32),
                ];
                break;
            case 'trusttunnel':
                // What V2bX hands the endpoint's setup wizard. hostname falls
                // back to host so a node that serves a certificate for its own
                // address needs nothing extra filled in.
                $response = [
                    'server_port'     => $this->nodeInfo->server_port,
                    'hostname'        => $this->nodeInfo->hostname ?: $this->nodeInfo->host,
                    'cert_type'       => $this->nodeInfo->cert_type ?: 'self-signed',
                    'acme_email'      => $this->nodeInfo->acme_email,
                    'cert_chain_path' => $this->nodeInfo->cert_chain_path,
                    'cert_key_path'   => $this->nodeInfo->cert_key_path,
                    // Sent so the node's own installer can prepare what the
                    // certificate mode needs before the endpoint starts - the
                    // wizard reads exactly these keys.
                    'upstream_protocol' => $this->nodeInfo->upstream_protocol,
                    'has_ipv6'          => (bool)$this->nodeInfo->has_ipv6,
                ];
                // The endpoint refuses a TLS name it was not told about.
                if ($names = $this->nodeInfo->otherServerNames()) {
                    $response['allowed_sni'] = $names;
                }
                break;
            case 'shadowsocks':
                $response = [
                    'server_port' => $this->nodeInfo->server_port,
                    'cipher' => $this->nodeInfo->cipher,
                    'obfs' => $this->nodeInfo->obfs,
                    'obfs_settings' => $this->nodeInfo->obfs_settings
                ];

                if ($this->nodeInfo->cipher === '2022-blake3-aes-128-gcm') {
                    $response['server_key'] = Helper::getServerKey($this->nodeInfo->created_at, 16);
                }
                if ($this->nodeInfo->cipher === '2022-blake3-aes-256-gcm') {
                    $response['server_key'] = Helper::getServerKey($this->nodeInfo->created_at, 32);
                }
                break;
            case 'vmess':
                $response = [
                    'server_port' => $this->nodeInfo->server_port,
                    'network' => $this->nodeInfo->network,
                    'networkSettings' => self::nodeNetworkSettings($this->nodeInfo->network, $this->nodeInfo->networkSettings),
                    'tls' => $this->nodeInfo->tls
                ];
                break;
            case 'vless':
                $response = [
                    'server_port' => $this->nodeInfo->server_port,
                    'network' => $this->nodeInfo->network,
                    'networkSettings' => self::nodeNetworkSettings($this->nodeInfo->network, $this->nodeInfo->network_settings),
                    'tls' => $this->nodeInfo->tls,
                    'flow' => $this->nodeInfo->flow,
                    'tls_settings' => self::nodeTlsSettings($this->nodeInfo->tls_settings),
                    'encryption' => $this->nodeInfo->encryption,
                    'encryption_settings' => $this->nodeInfo->encryption_settings
                ];
                break;
            case 'trojan':
                $response = [
                    'host' => $this->nodeInfo->host,
                    'network' => $this->nodeInfo->network,
                    'networkSettings' => $this->nodeInfo->network_settings,
                    'server_port' => $this->nodeInfo->server_port,
                    'server_name' => $this->nodeInfo->server_name,
                ];
                break;
            case 'tuic':
                $response = [
                    'server_port' => $this->nodeInfo->server_port,
                    'server_name' => $this->nodeInfo->server_name,
                    'congestion_control' => $this->nodeInfo->congestion_control,
                    'zero_rtt_handshake' => $this->nodeInfo->zero_rtt_handshake ? true : false,
                ];
                break;
            case 'hysteria':
                $response = [
                    'version' => $this->nodeInfo->version,
                    'host' => $this->nodeInfo->host,
                    'server_port' => $this->nodeInfo->server_port,
                    'server_name' => $this->nodeInfo->server_name,
                    'up_mbps' => $this->nodeInfo->up_mbps,
                    'down_mbps' => $this->nodeInfo->down_mbps
                ];
                if ($this->nodeInfo->version == 1) {
                    $response['obfs'] = $this->nodeInfo->obfs_password ?? null;
                } elseif ($this->nodeInfo->version == 2) {
                    if ($this->nodeInfo->up_mbps == 0 && $this->nodeInfo->down_mbps == 0) {
                        $response['ignore_client_bandwidth'] = true;
                    } else {
                        $response['ignore_client_bandwidth'] = false;
                    }
                    $response['obfs'] = $this->nodeInfo->obfs ?? null;
                    $response['obfs-password'] = $this->nodeInfo->obfs_password ?? null;
                }
                break;
            case 'anytls':
                $response = [
                    'server_port' => $this->nodeInfo->server_port,
                    'server_name' => $this->nodeInfo->server_name,
                    'padding_scheme' => $this->nodeInfo->padding_scheme,
                    // Until now an anytls node received only the three fields
                    // above, so it could serve nothing but plain TLS however
                    // much the rest of the stack supported. Shaped exactly like
                    // the vless case, because V2bX decodes both into the same
                    // TlsSettings struct - keeping them identical is what makes
                    // the node side a shared code path rather than a second one.
                    // Old nodes ignore the extra keys, so this is safe to ship
                    // before any node is upgraded.
                    'tls' => (int)($this->nodeInfo->tls ?? 1),
                    'tls_settings' => self::nodeTlsSettings($this->nodeInfo->tls_settings),
                ];
                break;
        }
        // Expose the node address separately from client SNI / REALITY target.
        // The wizard may suggest this host for certificates, but must never
        // infer domain ownership from server_name. Do not synthesize SNI here.
        // Older nodes ignore this additional host field.
        if (in_array($this->nodeType, ['vmess', 'vless', 'trojan', 'tuic', 'hysteria', 'anytls'], true)) {
            $response['host'] = $this->nodeInfo->host;
        }
        $response['base_config'] = [
            'push_interval' => NodeIntervals::push(),
            'pull_interval' => NodeIntervals::pull(),
            'node_report_min_traffic' => (int)config('v2board.server_node_report_min_traffic', 0),
            'device_online_min_traffic' => (int)config('v2board.server_device_online_min_traffic', 0)
        ];
        if ($this->nodeInfo['route_id']) {
            $response['routes'] = $this->serverService->getRoutes($this->nodeInfo['route_id']);
        }
        $body = json_encode($response);
        $eTag = sha1($body);
        $this->publish(FastLane::CONFIG_OF, ['etag' => $eTag, 'body' => $body]);
        $ifNoneMatch = (string)$request->header('If-None-Match', '');
        if ($ifNoneMatch !== '' && strpos($ifNoneMatch, $eTag) !== false) {
            return response('', 304, ['ETag' => "\"{$eTag}\""]);
        }

        return response($body, 200, ['Content-Type' => 'application/json'])->header('ETag', "\"{$eTag}\"");
    }
}
