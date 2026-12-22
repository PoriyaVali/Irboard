<?php

namespace App\Services;

use App\Models\ServerHysteria;
use App\Models\ServerLog;
use App\Models\ServerRoute;
use App\Models\ServerShadowsocks;
use App\Models\ServerVless;
use App\Models\ServerV2node;
use App\Models\User;
use App\Models\ServerVmess;
use App\Models\ServerTrojan;
use App\Models\ServerTuic;
use App\Models\ServerAnytls;
use App\Models\ServerMdns;
use App\Models\ServerTrusttunnel;
use App\Protocols\Mihomo\Gateway;
use App\Protocols\Mihomo\ManagedServer;
use App\Protocols\Mihomo\ProtocolRegistry;
use App\Protocols\Mihomo\Outbound;
use App\Models\UserGroup;
use App\Node\PublishedNodes;
use App\Services\AddonBillingService;
use App\Utils\CacheKey;
use App\Utils\Helper;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ServerService
{
    /** Memoised: mirror:build asks for the same user's groups four times. */
    private $groupIdsCache = [];

    /**
     * Nodes and heartbeats read once for a whole batch of accounts.
     *
     * Null outside snapshot(). mirror:build renders four node lists for each
     * account (the website's list and three client files). Inside snapshot()
     * the nodes and each heartbeat are fetched once and every account is
     * filtered from that copy. Requests never open one: a node edited in the
     * admin is in the next subscription, and a snapshot older than
     * SNAPSHOT_TTL is read again, so a long build is never more than that
     * behind the nodes or the heartbeats (a node's is_online looks back five
     * minutes).
     *
     * @var array{at: int, nodes: array|null, checks: array<string, mixed>, groups: array<int, array>, servers: array<int, array>}|null
     */
    private static $snapshot = null;

    private const SNAPSHOT_TTL = 60;

    /** Runs $build with nodes and heartbeats read once; see $snapshot. */
    public static function snapshot(callable $build)
    {
        if (self::$snapshot !== null) {
            return $build();
        }
        self::$snapshot = self::freshSnapshot();
        try {
            return $build();
        } finally {
            self::$snapshot = null;
        }
    }

    private static function freshSnapshot(): array
    {
        return ['at' => time(), 'nodes' => null, 'checks' => [], 'groups' => [], 'servers' => []];
    }

    /** True inside snapshot(); starts the snapshot over once it is SNAPSHOT_TTL old. */
    private static function inSnapshot(): bool
    {
        if (self::$snapshot === null) {
            return false;
        }
        if (time() - self::$snapshot['at'] >= self::SNAPSHOT_TTL) {
            self::$snapshot = self::freshSnapshot();
        }
        return true;
    }

    /** The nodes subscriptions are made of; see PublishedNodes. */
    private static function publishedNodes(): array
    {
        if (!self::inSnapshot()) {
            return PublishedNodes::all();
        }
        return self::$snapshot['nodes'] = self::$snapshot['nodes'] ?? PublishedNodes::all();
    }

    /**
     * When each node was last heard from.
     *
     * @param string[] $keys cache keys from CacheKey
     * @return array<string,mixed> by cache key, null for a node not heard from
     */
    private static function heartbeats(array $keys): array
    {
        if (!$keys) {
            return [];
        }
        if (!self::inSnapshot()) {
            return Cache::many($keys);
        }
        $new = array_values(array_diff($keys, array_keys(self::$snapshot['checks'])));
        if ($new) {
            self::$snapshot['checks'] += Cache::many($new);
        }
        return self::$snapshot['checks'];
    }

    /**
     * Every group this user can reach: the one their plan gave them
     * (v2_user.group_id) plus any an admin granted on top of it.
     *
     * Returned as strings because a node stores its own group_id as a JSON
     * array of strings; keeping both sides strings avoids "1" vs 1 surprises
     * in the comparison below.
     */
    public function getUserGroupIds(User $user): array
    {
        if (isset($this->groupIdsCache[$user->id])) {
            return $this->groupIdsCache[$user->id];
        }
        if (self::inSnapshot() && isset(self::$snapshot['groups'][$user->id])) {
            return $this->groupIdsCache[$user->id] = self::$snapshot['groups'][$user->id];
        }
        $ids = [];
        if ($user->group_id !== null) {
            $ids[] = (string)$user->group_id;
        }
        foreach ($this->activeGrants($user) as $grant) {
            $ids[] = (string)$grant->group_id;
        }
        $ids = array_values(array_unique($ids));
        if (self::inSnapshot()) {
            self::$snapshot['groups'][$user->id] = $ids;
        }
        return $this->groupIdsCache[$user->id] = $ids;
    }

    /**
     * Grants that are still in force: not past their end date, and - for the
     * metered ones - still backed by a wallet with something left in it. A tier
     * the user can no longer pay for simply stops being listed, which is also
     * what takes them off its nodes.
     *
     * @return \Illuminate\Support\Collection
     */
    private function activeGrants(User $user)
    {
        $now = time();
        $grants = UserGroup::where('user_id', $user->id)
            ->where(function ($q) use ($now) {
                $q->whereNull('expired_at')->orWhere('expired_at', '>', $now);
            })
            ->get(['group_id', 'is_paid']);

        $paid = AddonBillingService::paidGroups();
        return $grants->filter(function ($grant) use ($user, $paid) {
            // Whether a grant costs money is decided by the GROUP'S CURRENT sale
            // status, not the is_paid flag stored when it was granted. If the
            // group is not a currently-priced tier - it never was, or the admin
            // has since turned its sale off - the grant is free and stays active,
            // which is exactly what "turned the sale off => free/unlimited" means.
            // Keying on the stale is_paid flag here silently revoked access the
            // moment a tier's sale was switched off, so a user the admin had
            // granted it to (now free) vanished from their own subscription while
            // billing had already correctly stopped charging (chargeableGroupId
            // gates on the same live paidGroups).
            if (!isset($paid[$grant->group_id])) return true;
            // The group is on sale, but only a grant that was BOUGHT is metered.
            // An is_paid=0 row is the admin's own doing (a free/test grant, or
            // one created before the group was priced) and billing never touches
            // it - so gating it on the wallet here would strand exactly the
            // account it was meant to serve, while charging it would be a charge
            // nobody agreed to. Bought and priced is the one combination that
            // costs money, the same predicate TrafficFetchJob bills by.
            if (!$grant->is_paid) return true;
            // Bought + priced: serve for as long as ANY credit is left. The
            // customer paid for every rial and charging is proportional per byte,
            // so 50 toman simply buys the last ~50 MB. The one-GB floor is an
            // entry requirement only, enforced when the tier is switched on.
            return (int)$user->balance > 0;
        });
    }

    /**
     * A relay entry (parent_id set) only points clients at its parent: it is
     * the parent's node, reached another way, and nothing serves the entry
     * itself. So what a client authenticates with - the REALITY public key
     * and short id, the VLESS encryption key - has to be the parent's.
     *
     * The save form generates fresh keys for any REALITY or encryption node
     * that has none, so an entry created as a relay (rather than copied from
     * its parent) carried keys the node had never heard of, and every client
     * using it failed the handshake. Returns $row with the parent's keys when
     * both use REALITY (or encryption); otherwise unchanged.
     */
    public static function withParentKeys(array $row, ?array $parent): array
    {
        if (!$parent) {
            return $row;
        }
        if ((int)($row['tls'] ?? 0) === 2 && (int)($parent['tls'] ?? 0) === 2
            && is_array($row['tls_settings'] ?? null) && is_array($parent['tls_settings'] ?? null)) {
            foreach (['public_key', 'short_id'] as $k) {
                if (isset($parent['tls_settings'][$k])) {
                    $row['tls_settings'][$k] = $parent['tls_settings'][$k];
                }
            }
        }
        if (!empty($row['encryption']) && ($row['encryption'] ?? null) === ($parent['encryption'] ?? null)
            && is_array($row['encryption_settings'] ?? null) && isset($parent['encryption_settings']['password'])) {
            $row['encryption_settings']['password'] = $parent['encryption_settings']['password'];
        }
        return $row;
    }

    /** The nodes of the protocols in ProtocolRegistry that this user can use. */
    public function getAvailableProtocolNodes(User $user): array
    {
        return array_values(array_filter($this->reachableNodes($user), static function ($server) {
            return ProtocolRegistry::has($server['type']);
        }));
    }

    /** The published nodes this user's groups reach, as this user gets them. */
    private function reachableNodes(User $user): array
    {
        $groups = $this->getUserGroupIds($user);
        $nodes = array_filter(self::publishedNodes(), static function ($node) use ($groups) {
            return (bool)array_intersect($groups, $node['groups']);
        });
        $heartbeats = self::heartbeats(array_values(array_unique(array_filter(array_column($nodes, 'check')))));
        $servers = [];
        foreach ($nodes as $node) {
            $server = $node['row'];
            if ($node['ports']) {
                $server['port'] = Helper::randomPort($server['port']);
            }
            if (isset($node['source'])) {
                $server['mihomo'] = Outbound::render($node['source'], $user);
            }
            $server['last_check_at'] = $heartbeats[$node['check']] ?? null;
            $servers[] = $server;
        }
        return $servers;
    }

    public function getAvailableServers(User $user)
    {
        if (!self::inSnapshot()) {
            return $this->listAvailableServers($user);
        }
        // mirror:build asks four times in a row for the same account (the
        // website's list and three client files): the list is made once. Only
        // the last account's is kept, so a build of any size holds one list.
        if (!isset(self::$snapshot['servers'][$user->id])) {
            self::$snapshot['servers'] = [$user->id => $this->listAvailableServers($user)];
        }
        return self::$snapshot['servers'][$user->id];
    }

    private function listAvailableServers(User $user): array
    {
        $servers = $this->reachableNodes($user);
        $tmp = array_column($servers, 'sort');
        array_multisort($tmp, SORT_ASC, $servers);
        $servers = $this->dropDuplicateServers($servers);
        return array_map(function ($server) {
            if (ProtocolRegistry::has($server['type'])) {
                // Only nodes served by V2bX have a panel heartbeat.
                $server['is_online'] = $server['managed'] ? (int)($server['last_check_at'] >= time() - 300) : null;
                $server['cache_key'] = $server['type'] . '-' . $server['id'] . '-' . $server['updated_at'] . '-' . $server['is_online'] . '-' . sha1(json_encode($server['mihomo']));
                return $server;
            }
            if (strpos((string)$server['port'], '-') !== false || strpos((string)$server['port'], ',') !== false) {
                $server['mport'] = (string)$server['port'];
            } else {
                $server['port'] = (int)$server['port'];
            }
            // The operator's address, and paths on the node's own disk.
            unset($server['acme_email'], $server['cert_chain_path'], $server['cert_key_path']);
            $server['is_online'] = (time() - 300 > $server['last_check_at']) ? 0 : 1;
            $server['cache_key'] = "{$server['type']}-{$server['id']}-{$server['updated_at']}-{$server['is_online']}";
            return $server;
        }, $servers);
    }

    /**
     * Send each server to the client once.
     *
     * The same machine is often registered as more than one node so it can be
     * tagged into different groups. With one group per user only one of those
     * rows was ever reachable, but a user who now holds several groups would
     * receive the same host and port several times, and clients react badly to
     * that - duplicate entries, duplicate remarks, and connections bouncing
     * between identical targets.
     *
     * Identity is protocol + host + port, so genuinely different endpoints on
     * one machine (a second port, a different protocol) are kept. The list has
     * already been sorted, so the first copy of a duplicate is the one with the
     * lowest sort - the operator's preferred row survives.
     */
    private function dropDuplicateServers(array $servers): array
    {
        $seen = [];
        $unique = [];
        foreach ($servers as $server) {
            if (ProtocolRegistry::has($server['type'] ?? '')) {
                $settings = $server['mihomo'];
                unset($settings['name']);
                $key = $server['type'] . '|' . sha1(json_encode($settings));
            } else {
                $key = strtolower(
                    ($server['type'] ?? '') . '|' .
                    ($server['host'] ?? '') . '|' .
                    ($server['port'] ?? '')
                );
            }
            if (isset($seen[$key])) continue;
            $seen[$key] = true;
            $unique[] = $server;
        }
        return $unique;
    }

    /** A managed root authenticates and meters the traffic of its published relays. */
    public function nodeUserGroups(string $type, $node): array
    {
        $groups = $node->group_id ?? [];
        if (!ManagedServer::supports($type) || !$node->managed || $node->parent_id) {
            return $groups;
        }

        $model = ProtocolRegistry::model($type);
        $children = $model::whereNotNull('parent_id')->get(['id', 'parent_id', 'group_id', 'show'])->groupBy('parent_id');
        $pending = [$node->id];
        while ($pending) {
            foreach ($children->get(array_pop($pending), []) as $relay) {
                $pending[] = $relay->id;
                if ($relay->show) {
                    $groups = array_merge($groups, $relay->group_id ?? []);
                }
            }
        }
        return array_values(array_unique(array_map('strval', $groups)));
    }

    /**
     * @param bool $rows plain rows instead of User models: what the node API
     *                   sends, without building a model per account
     */
    public function getAvailableUsers($groupId, bool $rows = false)
    {
        if (empty($groupId)) {
            return collect();
        }
        if ($rows) {
            return collect(array_values(array_map(static function ($row) {
                unset($row->valid_until);
                return $row;
            }, $this->availableUserRows((array)$groupId, time()))));
        }
        $columns = ['v2_user.id', 'v2_user.uuid', 'v2_user.speed_limit', 'v2_user.device_limit'];
        [$plan, $grants] = $this->availableUserQueries((array)$groupId, time());
        return $plan->select($columns)->union($grants->select($columns))->get();
    }

    /**
     * getAvailableUsers() as plain rows by id, each with the last second it
     * is right for (valid_until, null for ever): an account or a grant that
     * runs out changes the list without anything being written.
     *
     * Two queries merged here instead of one UNION. The database would sort
     * out duplicates by copying every row into a temporary table first, a
     * quarter of the query's time, for the few users who have both.
     *
     * @return array<int,object>
     */
    public function availableUserRows(array $groupIds, int $now): array
    {
        if (!$groupIds) {
            return [];
        }
        [$plan, $grants] = $this->availableUserQueries($groupIds, $now);
        $rows = [];
        $plan->select(['v2_user.id', 'v2_user.uuid', 'v2_user.speed_limit', 'v2_user.device_limit', 'v2_user.expired_at as valid_until'])
            ->toBase()->get()->each(static function ($row) use (&$rows) {
                $rows[(int)$row->id] = $row;
            });
        $grants->select(['v2_user.id', 'v2_user.uuid', 'v2_user.speed_limit', 'v2_user.device_limit', 'v2_user.expired_at as valid_until', 'v2_user_group.expired_at as granted_until'])
            ->toBase()->get()->each(static function ($row) use (&$rows) {
                $granted = $row->granted_until === null ? null : (int)$row->granted_until - 1;
                unset($row->granted_until);
                if ($granted !== null && ($row->valid_until === null || $granted < $row->valid_until)) {
                    $row->valid_until = $granted;
                }
                $rows[(int)$row->id] = $rows[(int)$row->id] ?? $row;
            });
        ksort($rows);
        return $rows;
    }

    /**
     * Who may use these groups right now: the accounts whose plan gives them
     * one, and the accounts holding a grant for one.
     *
     * Two indexable queries instead of a correlated OR IN subquery: the first
     * hits v2_user(banned, group_id, expired_at) directly, the second joins
     * v2_user_group(group_id, expired_at) -> v2_user(id).
     *
     * @return \Illuminate\Database\Eloquent\Builder[]
     */
    private function availableUserQueries(array $groupIds, int $now): array
    {
        // Which of this node's groups are, right now, priced tiers. A grant is
        // free unless its group is on this list - mirrors activeGrants() so the
        // two access directions can never disagree. Keying on the stored is_paid
        // flag instead would drop a user from a node the moment the admin turned
        // that tier's sale off, even though the subscription still offered it.
        $pricedIds = array_keys(AddonBillingService::paidGroups());

        $usable = static function ($query) use ($now) {
            return $query->where('v2_user.banned', 0)
                ->whereRaw('v2_user.u + v2_user.d < v2_user.transfer_enable')
                ->where(function ($query) use ($now) {
                    $query->where('v2_user.expired_at', '>=', $now)
                        ->orWhereNull('v2_user.expired_at');
                });
        };

        $plan = $usable(User::query())->whereIn('v2_user.group_id', $groupIds);

        $grants = $usable(User::query()->join('v2_user_group', 'v2_user.id', '=', 'v2_user_group.user_id'))
            ->whereIn('v2_user_group.group_id', $groupIds)
            ->where(function ($g) use ($now) {
                $g->whereNull('v2_user_group.expired_at')
                    ->orWhere('v2_user_group.expired_at', '>', $now);
            })
            ->where(function ($g) use ($pricedIds) {
                $g->whereNotIn('v2_user_group.group_id', $pricedIds)
                    ->orWhere('v2_user_group.is_paid', 0)
                    ->orWhere('v2_user.balance', '>', 0);
            });

        return [$plan, $grants];
    }

    public function log(int $userId, int $serverId, int $u, int $d, float $rate, string $method)
    {
        if (($u + $d) < 10240) return true;
        $timestamp = strtotime(date('Y-m-d'));
        $serverLog = ServerLog::where('log_at', '>=', $timestamp)
            ->where('log_at', '<', $timestamp + 3600)
            ->where('server_id', $serverId)
            ->where('user_id', $userId)
            ->where('rate', $rate)
            ->where('method', $method)
            ->first();
        if ($serverLog) {
            try {
                $serverLog->increment('u', $u);
                $serverLog->increment('d', $d);
                return true;
            } catch (\Exception $e) {
                return false;
            }
        } else {
            $serverLog = new ServerLog();
            $serverLog->user_id = $userId;
            $serverLog->server_id = $serverId;
            $serverLog->u = $u;
            $serverLog->d = $d;
            $serverLog->rate = $rate;
            $serverLog->log_at = $timestamp;
            $serverLog->method = $method;
            return $serverLog->save();
        }
    }

    public function getAllShadowsocks()
    {
        $servers = ServerShadowsocks::orderBy('sort', 'ASC')
            ->get()
            ->toArray();
        foreach ($servers as $k => $v) {
            $servers[$k]['type'] = 'shadowsocks';
        }
        return $servers;
    }

    public function getAllVMess()
    {
        $servers = ServerVmess::orderBy('sort', 'ASC')
            ->get()
            ->toArray();
        foreach ($servers as $k => $v) {
            $servers[$k]['type'] = 'vmess';
        }
        return $servers;
    }

    public function getAllVLess()
    {
        $servers = ServerVless::orderBy('sort', 'ASC')
            ->get()
            ->toArray();
        foreach ($servers as $k => $v) {
            $servers[$k]['type'] = 'vless';
        }
        return $servers;
    }

    public function getAllTrojan()
    {
        $servers = ServerTrojan::orderBy('sort', 'ASC')
            ->get()
            ->toArray();
        foreach ($servers as $k => $v) {
            $servers[$k]['type'] = 'trojan';
        }
        return $servers;
    }

    public function getAllTuic()
    {
        $servers = ServerTuic::orderBy('sort', 'ASC')
            ->get()
            ->toArray();
        foreach ($servers as $k => $v) {
            $servers[$k]['type'] = 'tuic';
        }
        return $servers;
    }

    public function getAllHysteria()
    {
        $servers = ServerHysteria::orderBy('sort', 'ASC')
            ->get()
            ->toArray();
        foreach ($servers as $k => $v) {
            $servers[$k]['type'] = 'hysteria';
        }
        return $servers;
    }

    public function getAllAnyTLS()
    {
        $servers = ServerAnytls::orderBy('sort', 'ASC')
            ->get()
            ->toArray();
        foreach ($servers as $k => $v) {
            $servers[$k]['type'] = 'anytls';
            if (isset($v['padding_scheme'])) {
                $servers[$k]['padding_scheme'] = json_encode($v['padding_scheme']);
            }
        }
        return $servers;
    }

    public function getAllMdns()
    {
        $servers = ServerMdns::orderBy('sort', 'ASC')
            ->get()
            ->toArray();
        foreach ($servers as $k => $v) {
            $servers[$k]['type'] = 'mdns';
        }
        return $servers;
    }

    public function getAllTrustTunnel()
    {
        $servers = ServerTrusttunnel::orderBy('sort', 'ASC')
            ->get()
            ->toArray();
        foreach ($servers as $k => $v) {
            $servers[$k]['type'] = 'trusttunnel';
        }
        return $servers;
    }

    public function getAllV2node()
    {
        $servers = ServerV2node::orderBy('sort', 'ASC')
            ->get()
            ->toArray();
        foreach ($servers as $k => $v) {
            $servers[$k]['type'] = 'v2node';
            if (isset($v['padding_scheme'])) {
                $servers[$k]['padding_scheme'] = json_encode($v['padding_scheme']);
            }

            $apiHost = config('v2board.server_api_url', config('v2board.app_url'));
            $apiKey = config('v2board.server_token', '');
            $nodeId = (int) $v['id'];
            $apiHostArg = escapeshellarg((string) $apiHost);
            $apiKeyArg = escapeshellarg((string) $apiKey);
            $servers[$k]['install_command'] = sprintf(
                'wget -N https://raw.githubusercontent.com/wyx2685/v2node/master/script/install.sh && bash install.sh --api-host %s --node-id %d --api-key %s',
                $apiHostArg,
                $nodeId,
                $apiKeyArg
            );
        }
        return $servers;
    }

    public function getAllProtocolNodes(): array
    {
        $servers = [];
        foreach (ProtocolRegistry::types() as $type) {
            if (!self::tableExists(ProtocolRegistry::table($type))) continue;
            $model = ProtocolRegistry::model($type);
            $nodes = $model::orderBy('sort')->orderBy('id')->get()->keyBy('id')->toArray();
            foreach ($nodes as $row) {
                $effective = Outbound::inherit($type, $row, $nodes);
                $row['type'] = $type;
                $row['managed'] = Gateway::active($effective) || !empty($effective['managed']);
                $servers[] = $row;
            }
        }
        return $servers;
    }

    private function mergeData(&$servers)
    {
        foreach ($servers as $k => $v) {
            if (ProtocolRegistry::has($v['type']) && empty($v['managed'])) {
                $servers[$k]['available_status'] = null;
                $servers[$k]['online'] = null;
                continue;
            }
            $serverType = strtoupper($v['type']);
            $servers[$k]['online'] = Cache::get(CacheKey::get("SERVER_{$serverType}_ONLINE_USER", $v['parent_id'] ?? $v['id']));
            $servers[$k]['last_check_at'] = Cache::get(CacheKey::get("SERVER_{$serverType}_LAST_CHECK_AT", $v['parent_id'] ?? $v['id']));
            $servers[$k]['last_push_at'] = Cache::get(CacheKey::get("SERVER_{$serverType}_LAST_PUSH_AT", $v['parent_id'] ?? $v['id']));
            $servers[$k]['load_status'] = Cache::get(CacheKey::get("SERVER_{$serverType}_LOAD_STATUS", $v['parent_id'] ?? $v['id']));
            $health = is_array($servers[$k]['load_status']) ? ($servers[$k]['load_status']['node'] ?? null) : null;
            if ((time() - 300) >= $servers[$k]['last_check_at']) {
                $servers[$k]['available_status'] = 0;
            } else if ($health && (empty($health['serving']) || !empty($health['error']))) {
                // V2bX reports a problem: red when it cannot serve the node at
                // all (a port in use, a failed start), with or without a
                // reason, amber when it still does (a certificate renewal that
                // keeps failing).
                $servers[$k]['available_status'] = empty($health['serving']) ? 0 : 1;
            } else if ((time() - 300) >= $servers[$k]['last_push_at']) {
                $servers[$k]['available_status'] = 1;
            } else {
                $servers[$k]['available_status'] = 2;
            }
        }
    }

    public function getAllServers(bool $includeProtocolNodes = true)
    {
        $servers = array_merge(
            $this->getAllShadowsocks(),
            $this->getAllVMess(),
            $this->getAllTrojan(),
            $this->getAllTuic(),
            $this->getAllHysteria(),
            $this->getAllVLess(),
            $this->getAllAnyTLS(),
            $this->getAllV2node(),
            $this->getAllMdns(),
            $this->getAllTrustTunnel()
        );
        $protocolNodes = $this->getAllProtocolNodes();
        if (!$includeProtocolNodes) $protocolNodes = array_filter($protocolNodes, function ($row) { return !empty($row['managed']); });
        $servers = array_merge($servers, $protocolNodes);
        $this->mergeData($servers);
        $tmp = array_column($servers, 'sort');
        array_multisort($tmp, SORT_ASC, $servers);
        return $servers;
    }

    public function getRoutes(array $routeIds)
    {
        $routeIds = array_map('intval', $routeIds);
        $order = implode(',', $routeIds);
        $routes = ServerRoute::select(['id', 'match', 'action', 'action_value'])
            ->whereIn('id', $routeIds)
            ->orderByRaw("FIELD(id, $order)")
            ->get();
        foreach ($routes as $k => $route) {
            $array = json_decode($route->match, true);
            if (is_array($array)) $routes[$k]['match'] = $array;
        }
        return $routes;
    }

    /**
     * Tables this database connection was seen to have, so that not every
     * node request asks for them. An update
     * adds tables and never drops them, so a table found once is not asked
     * about again; a missing one is, until it appears.
     */
    public static function tableExists(string $table): bool
    {
        $connection = DB::connection();
        self::$tables = self::$tables ?? new \WeakMap();
        $known = self::$tables[$connection] ?? [];
        if (isset($known[$table])) return true;
        if (!Schema::hasTable($table)) return false;
        $known[$table] = true;
        self::$tables[$connection] = $known;
        return true;
    }

    /** @var \WeakMap|null connection => [table => true] */
    private static $tables;

    public function getServer($serverId, $serverType)
    {
        if (ProtocolRegistry::has($serverType)) {
            $model = ProtocolRegistry::model($serverType);
            return self::tableExists(ProtocolRegistry::table($serverType)) ? $model::find($serverId) : false;
        }
        switch ($serverType) {
            case 'v2node':
                return ServerV2node::find($serverId);
            case 'vmess':
                return ServerVmess::find($serverId);
            case 'shadowsocks':
                return ServerShadowsocks::find($serverId);
            case 'trojan':
                return ServerTrojan::find($serverId);
            case 'tuic':
                return ServerTuic::find($serverId);
            case 'hysteria':
                return ServerHysteria::find($serverId);
            case 'vless':
                return ServerVless::find($serverId);
            case 'anytls':
                return ServerAnytls::find($serverId);
            case 'mdns':
                return ServerMdns::find($serverId);
            case 'trusttunnel':
                return ServerTrusttunnel::find($serverId);
            default:
                return false;
        }
    }
}
