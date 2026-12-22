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
use App\Services\AddonBillingService;
use App\Utils\CacheKey;
use App\Utils\Helper;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ServerService
{
    /** Memoised: getAvailableServers asks for the same user's groups nine times. */
    private $groupIdsCache = [];

    /**
     * Node rows and heartbeats read once for a whole batch of accounts.
     *
     * Null outside snapshot(). Every subscription reads every node table and
     * a heartbeat per node; mirror:build renders four node lists for each
     * account (the website's list and three client files), so it read the
     * same rows about a hundred times per account. Inside snapshot() each
     * table and each heartbeat is read once and every account is filtered
     * from that copy. Requests never open one: a node edited in the admin is
     * in the next subscription, as before, and a snapshot older than
     * SNAPSHOT_TTL is read again, so a long build is never more than that
     * behind the tables or the heartbeats (a node's is_online looks back five
     * minutes).
     *
     * @var array{at: int, rows: array<string, mixed>, checks: array<string, mixed>, groups: array<int, array>, servers: array<int, array>}|null
     */
    private static $snapshot = null;

    private const SNAPSHOT_TTL = 60;

    /** Runs $build with node rows and heartbeats read once; see $snapshot. */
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
        return ['at' => time(), 'rows' => [], 'checks' => [], 'groups' => [], 'servers' => []];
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

    /** A node table in sort order, as the models the getAvailable* methods change. */
    private static function nodeRows(string $model)
    {
        if (!self::inSnapshot()) {
            return $model::orderBy('sort', 'ASC')->get();
        }
        if (!isset(self::$snapshot['rows'][$model])) {
            self::$snapshot['rows'][$model] = $model::orderBy('sort', 'ASC')->get();
        }
        // Copies: the callers set type, port and last_check_at on what they get.
        return self::$snapshot['rows'][$model]->map(function ($row) {
            return clone $row;
        });
    }

    /** A protocol table keyed by id, as arrays. */
    private static function protocolRows(string $model): array
    {
        if (!self::inSnapshot()) {
            return $model::orderBy('sort')->orderBy('id')->get()->keyBy('id')->toArray();
        }
        $key = 'protocol:' . $model;
        if (!isset(self::$snapshot['rows'][$key])) {
            self::$snapshot['rows'][$key] = $model::orderBy('sort')->orderBy('id')->get()->keyBy('id')->toArray();
        }
        return self::$snapshot['rows'][$key];
    }

    /** A node's last heartbeat (a cache key from CacheKey). */
    private static function lastCheckAt(string $key)
    {
        if (!self::inSnapshot()) {
            return Cache::get($key);
        }
        if (!array_key_exists($key, self::$snapshot['checks'])) {
            self::$snapshot['checks'][$key] = Cache::get($key);
        }
        return self::$snapshot['checks'][$key];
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
     * True when at least one of the user's groups is listed on the node.
     * A user with no groups at all reaches nothing, which is what we want.
     */
    private function groupCanReach(array $userGroupIds, $serverGroupIds): bool
    {
        if (!is_array($serverGroupIds) || !$userGroupIds) return false;
        return (bool)array_intersect($userGroupIds, array_map('strval', $serverGroupIds));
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

    public function getAvailableVless(User $user): array
    {
        $userGroupIds = $this->getUserGroupIds($user);
        $servers = [];
        $server = self::nodeRows(ServerVless::class);
        $byId = $server->keyBy('id');
        foreach ($server as $key => $v) {
            if (!$v['show']) continue;
            $server[$key]['type'] = 'vless';
            if (!$this->groupCanReach($userGroupIds, $server[$key]['group_id'])) continue;
            if (strpos($server[$key]['port'], '-') !== false) {
                $server[$key]['port'] = Helper::randomPort($server[$key]['port']);
            }
            if ($server[$key]['parent_id']) {
                $server[$key]['last_check_at'] = self::lastCheckAt(CacheKey::get('SERVER_VLESS_LAST_CHECK_AT', $server[$key]['parent_id']));
            } else {
                $server[$key]['last_check_at'] = self::lastCheckAt(CacheKey::get('SERVER_VLESS_LAST_CHECK_AT', $server[$key]['id']));
            }
            if (isset($server[$key]['tls_settings'])) {
                $server[$key]['tls_settings'] = array_diff_key(
                    $server[$key]['tls_settings'],
                    array_flip(array_filter(['private_key', 'ech_key'], function($k) use ($server, $key) {
                        return isset($server[$key]['tls_settings'][$k]);
                    }))
                );
            }
            if (isset($server[$key]['encryption_settings'])) {
                if (isset($server[$key]['encryption_settings']['private_key'])) {
                    $server[$key]['encryption_settings'] = array_diff_key($server[$key]['encryption_settings'], array('private_key' => ''));
                }
            }
            $parent = $v['parent_id'] ? $byId->get($v['parent_id']) : null;
            $servers[] = self::withParentKeys($server[$key]->toArray(), $parent ? $parent->toArray() : null);
        }


        return $servers;
    }

    public function getAvailableVmess(User $user): array
    {
        $userGroupIds = $this->getUserGroupIds($user);
        $servers = [];
        $vmess = self::nodeRows(ServerVmess::class);
        foreach ($vmess as $key => $v) {
            if (!$v['show']) continue;
            $vmess[$key]['type'] = 'vmess';
            if (!$this->groupCanReach($userGroupIds, $vmess[$key]['group_id'])) continue;
            if (strpos($vmess[$key]['port'], '-') !== false) {
                $vmess[$key]['port'] = Helper::randomPort($vmess[$key]['port']);
            }
            if ($vmess[$key]['parent_id']) {
                $vmess[$key]['last_check_at'] = self::lastCheckAt(CacheKey::get('SERVER_VMESS_LAST_CHECK_AT', $vmess[$key]['parent_id']));
            } else {
                $vmess[$key]['last_check_at'] = self::lastCheckAt(CacheKey::get('SERVER_VMESS_LAST_CHECK_AT', $vmess[$key]['id']));
            }
            $servers[] = $vmess[$key]->toArray();
        }


        return $servers;
    }

    public function getAvailableTrojan(User $user): array
    {
        $userGroupIds = $this->getUserGroupIds($user);
        $servers = [];
        $trojan = self::nodeRows(ServerTrojan::class);
        foreach ($trojan as $key => $v) {
            if (!$v['show']) continue;
            $trojan[$key]['type'] = 'trojan';
            if (!$this->groupCanReach($userGroupIds, $trojan[$key]['group_id'])) continue;
            if (strpos($trojan[$key]['port'], '-') !== false) {
                $trojan[$key]['port'] = Helper::randomPort($trojan[$key]['port']);
            }
            if ($trojan[$key]['parent_id']) {
                $trojan[$key]['last_check_at'] = self::lastCheckAt(CacheKey::get('SERVER_TROJAN_LAST_CHECK_AT', $trojan[$key]['parent_id']));
            } else {
                $trojan[$key]['last_check_at'] = self::lastCheckAt(CacheKey::get('SERVER_TROJAN_LAST_CHECK_AT', $trojan[$key]['id']));
            }
            $servers[] = $trojan[$key]->toArray();
        }
        return $servers;
    }

    public function getAvailableTuic(User $user)
    {
        $userGroupIds = $this->getUserGroupIds($user);
        $availableServers = [];
        $servers = self::nodeRows(ServerTuic::class)->keyBy('id');
        foreach ($servers as $key => $v) {
            if (!$v['show']) continue;
            if (!$this->groupCanReach($userGroupIds, $v['group_id'])) continue;
            $servers[$key]['type'] = 'tuic';
            $checkId = $v['id'];
            if (isset($servers[$v['parent_id']])) {
                $checkId = $v['parent_id'];
                $servers[$key]['created_at'] = $servers[$v['parent_id']]['created_at'];
            }
            $servers[$key]['last_check_at'] = self::lastCheckAt(CacheKey::get('SERVER_TUIC_LAST_CHECK_AT', $checkId));
            $availableServers[] = $servers[$key]->toArray();
        }
        return $availableServers;
    }

    public function getAvailableHysteria(User $user)
    {
        $userGroupIds = $this->getUserGroupIds($user);
        $availableServers = [];
        $servers = self::nodeRows(ServerHysteria::class)->keyBy('id');
        foreach ($servers as $key => $v) {
            if (!$v['show']) continue;
            if (!$this->groupCanReach($userGroupIds, $v['group_id'])) continue;
            $servers[$key]['type'] = 'hysteria';
            $checkId = $v['id'];
            if (isset($servers[$v['parent_id']])) {
                $checkId = $v['parent_id'];
                $servers[$key]['created_at'] = $servers[$v['parent_id']]['created_at'];
            }
            $servers[$key]['last_check_at'] = self::lastCheckAt(CacheKey::get('SERVER_HYSTERIA_LAST_CHECK_AT', $checkId));
            $servers[$key]['server_key'] = Helper::getServerKey($servers[$key]['created_at'], 16);
            $availableServers[] = $servers[$key]->toArray();
        }
        return $availableServers;
    }

    public function getAvailableShadowsocks(User $user)
    {
        $userGroupIds = $this->getUserGroupIds($user);
        $servers = [];
        $shadowsocks = self::nodeRows(ServerShadowsocks::class)->keyBy('id');
        foreach ($shadowsocks as $key => $v) {
            if (!$v['show']) continue;
            if (!$this->groupCanReach($userGroupIds, $v['group_id'])) continue;
            $shadowsocks[$key]['type'] = 'shadowsocks';
            if (strpos((string)$v['port'], '-') !== false) {
                $shadowsocks[$key]['port'] = Helper::randomPort($v['port']);
            }
            $checkId = $v['id'];
            if (isset($shadowsocks[$v['parent_id']])) {
                $checkId = $v['parent_id'];
                $shadowsocks[$key]['created_at'] = $shadowsocks[$v['parent_id']]['created_at'];
            }
            $shadowsocks[$key]['last_check_at'] = self::lastCheckAt(CacheKey::get('SERVER_SHADOWSOCKS_LAST_CHECK_AT', $checkId));
            // The node (V2bX) serves plain shadowsocks: neither of its cores
            // has a simple-obfs server. Handing clients an obfs plugin made
            // every connection to such a node fail, so it is never offered;
            // saving a node with obfs is refused (ServerShadowsocksSave).
            $shadowsocks[$key]['obfs'] = null;
            $shadowsocks[$key]['obfs_settings'] = null;
            $servers[] = $shadowsocks[$key]->toArray();
        }
        return $servers;
    }

    public function getAvailableAnyTLS(User $user)
    {
        $userGroupIds = $this->getUserGroupIds($user);
        $servers = [];
        $anytls = self::nodeRows(ServerAnytls::class)->keyBy('id');
        foreach ($anytls as $key => $v) {
            if (!$v['show']) continue;
            if (!$this->groupCanReach($userGroupIds, $v['group_id'])) continue;
            $anytls[$key]['type'] = 'anytls';
            if (strpos((string)$v['port'], '-') !== false) {
                $anytls[$key]['port'] = Helper::randomPort($v['port']);
            }
            $checkId = $v['id'];
            if (isset($anytls[$v['parent_id']])) {
                $checkId = $v['parent_id'];
                $anytls[$key]['created_at'] = $anytls[$v['parent_id']]['created_at'];
            }
            $anytls[$key]['last_check_at'] = self::lastCheckAt(CacheKey::get('SERVER_ANYTLS_LAST_CHECK_AT', $checkId));
            // tls_settings now carries SECRETS - the REALITY private_key and the
            // ECH private key - and this array is handed straight to every
            // customer's subscription. Strip them exactly as getAvailableVless
            // already does. Leaving them in would publish, to every user, the
            // key that lets anyone impersonate the node or decrypt its ECH.
            if (isset($anytls[$key]['tls_settings']) && is_array($anytls[$key]['tls_settings'])) {
                $anytls[$key]['tls_settings'] = array_diff_key(
                    $anytls[$key]['tls_settings'],
                    array_flip(['private_key', 'ech_key'])
                );
            }
            $parent = isset($anytls[$v['parent_id']]) ? $anytls[$v['parent_id']]->toArray() : null;
            $servers[] = self::withParentKeys($anytls[$key]->toArray(), $parent);
        }
        return $servers;
    }

    public function getAvailableV2node(User $user)
    {
        $userGroupIds = $this->getUserGroupIds($user);
        $servers = [];
        $v2node = self::nodeRows(ServerV2node::class)->keyBy('id');
        foreach ($v2node as $key => $v) {
            if (!$v['show']) continue;
            if (!$this->groupCanReach($userGroupIds, $v['group_id'])) continue;
            $v2node[$key]['type'] = 'v2node';
            $checkId = $v['id'];
            if (isset($v2node[$v['parent_id']])) {
                $checkId = $v['parent_id'];
                $v2node[$key]['created_at'] = $v2node[$v['parent_id']]['created_at'];
            }
            $v2node[$key]['last_check_at'] = self::lastCheckAt(CacheKey::get('SERVER_V2NODE_LAST_CHECK_AT', $checkId));
            if (isset($v2node[$key]['tls_settings'])) {
                $v2node[$key]['tls_settings'] = array_diff_key(
                    $v2node[$key]['tls_settings'],
                    array_flip(array_filter(['private_key', 'ech_key'], function($k) use ($v2node, $key) {
                        return isset($v2node[$key]['tls_settings'][$k]);
                    }))
                );
            }
            if (isset($v2node[$key]['encryption_settings'])) {
                if (isset($v2node[$key]['encryption_settings']['private_key'])) {
                    $v2node[$key]['encryption_settings'] = array_diff_key($v2node[$key]['encryption_settings'], array('private_key' => ''));
                }
            }
            $servers[] = $v2node[$key]->toArray();
        }
        return $servers;
    }

    public function getAvailableMdns(User $user)
    {
        $userGroupIds = $this->getUserGroupIds($user);
        $servers = [];
        $mdns = self::nodeRows(ServerMdns::class)->keyBy('id');
        foreach ($mdns as $key => $v) {
            if (!$v['show']) continue;
            if (!$this->groupCanReach($userGroupIds, $v['group_id'])) continue;
            $mdns[$key]['type'] = 'mdns';
            $checkId = $v['id'];
            if (isset($mdns[$v['parent_id']])) {
                $checkId = $v['parent_id'];
                $mdns[$key]['created_at'] = $mdns[$v['parent_id']]['created_at'];
            }
            $mdns[$key]['last_check_at'] = self::lastCheckAt(CacheKey::get('SERVER_MDNS_LAST_CHECK_AT', $checkId));
            $servers[] = $mdns[$key]->toArray();
        }
        return $servers;
    }

    public function getAvailableTrustTunnel(User $user)
    {
        $userGroupIds = $this->getUserGroupIds($user);
        $servers = [];
        $nodes = self::nodeRows(ServerTrusttunnel::class)->keyBy('id');
        foreach ($nodes as $key => $v) {
            if (!$v['show']) continue;
            if (!$this->groupCanReach($userGroupIds, $v['group_id'])) continue;
            $nodes[$key]['type'] = 'trusttunnel';
            $checkId = $v['id'];
            if (isset($nodes[$v['parent_id']])) {
                $checkId = $v['parent_id'];
                $nodes[$key]['created_at'] = $nodes[$v['parent_id']]['created_at'];
            }
            $nodes[$key]['last_check_at'] = self::lastCheckAt(CacheKey::get('SERVER_TRUSTTUNNEL_LAST_CHECK_AT', $checkId));
            $servers[] = $nodes[$key]->toArray();
        }
        return $servers;
    }

    public function getAvailableProtocolNodes(User $user): array
    {
        $groups = $this->getUserGroupIds($user);
        $servers = [];
        foreach (ProtocolRegistry::types() as $type) {
            $model = ProtocolRegistry::model($type);
            if (!self::tableExists(ProtocolRegistry::table($type))) continue;
            $rows = self::protocolRows($model);
            foreach ($rows as $row) {
                if (!$row['show'] || !$this->groupCanReach($groups, $row['group_id'])) continue;
                $server = Outbound::inherit($type, $row, $rows);
                $server['type'] = $type;
                $server['managed'] = Gateway::active($server) || !empty($server['managed']);
                $server['mihomo'] = Outbound::render($server, $user);
                if (Gateway::active($server)) {
                    $server['host'] = $server['gateway_host'];
                    $server['port'] = $server['server_port'];
                    unset($server['gateway_host']);
                }
                // Only rendered credentials cross the admin boundary.
                foreach (ProtocolRegistry::all()[$type]['fields'] as $column => $field) unset($server[$column]);
                $server['last_check_at'] = $server['managed'] ? self::lastCheckAt(CacheKey::get('SERVER_' . strtoupper($type) . '_LAST_CHECK_AT', $server['parent_id'] ?: $server['id'])) : null;
                $servers[] = $server;
            }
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
        $servers = array_merge(
            $this->getAvailableShadowsocks($user),
            $this->getAvailableVmess($user),
            $this->getAvailableTrojan($user),
            $this->getAvailableTuic($user),
            $this->getAvailableHysteria($user),
            $this->getAvailableVless($user),
            $this->getAvailableAnyTLS($user),
            $this->getAvailableV2node($user),
            $this->getAvailableMdns($user),
            $this->getAvailableTrustTunnel($user),
            $this->getAvailableProtocolNodes($user)
        );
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
     * Tables this database connection was seen to have. Every subscription
     * and every node request asked the database for each protocol's table,
     * fifteen information_schema queries for one subscription. An update
     * adds tables and never drops them, so a table found once is not asked
     * about again; a missing one is, until it appears.
     */
    private static function tableExists(string $table): bool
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
