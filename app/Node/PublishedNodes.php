<?php

namespace App\Node;

use App\Models\ServerAnytls;
use App\Models\ServerHysteria;
use App\Models\ServerMdns;
use App\Models\ServerShadowsocks;
use App\Models\ServerTrojan;
use App\Models\ServerTrusttunnel;
use App\Models\ServerTuic;
use App\Models\ServerV2node;
use App\Models\ServerVless;
use App\Models\ServerVmess;
use App\Protocols\Mihomo\Gateway;
use App\Protocols\Mihomo\Outbound;
use App\Protocols\Mihomo\ProtocolRegistry;
use App\Services\NodeIntervals;
use App\Services\ServerService;
use App\Utils\CacheKey;
use App\Utils\Helper;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * The nodes subscriptions are made of, with everything in them that does not
 * depend on who asks.
 *
 * Every subscription and every look at the server page read all the node
 * tables, 26 queries, and turned each row into a model, to end up with what
 * the one before it had. The rows are the same for everybody and change when
 * an administrator edits a node, so they are prepared once per edit (see
 * Changes: the edit is in the next subscription) and shared.
 */
final class PublishedNodes
{
    /** Rename it when the entries below change, so that no old one is read. */
    private const KEY = 'NODE_SYNC_PUBLISHED';

    /** The panel's own node types, in the order they are listed. */
    private const MODELS = [
        'shadowsocks' => ServerShadowsocks::class,
        'vmess' => ServerVmess::class,
        'trojan' => ServerTrojan::class,
        'tuic' => ServerTuic::class,
        'hysteria' => ServerHysteria::class,
        'vless' => ServerVless::class,
        'anytls' => ServerAnytls::class,
        'v2node' => ServerV2node::class,
        'mdns' => ServerMdns::class,
        'trusttunnel' => ServerTrusttunnel::class,
    ];

    /** Types of which a subscription gets one port when the node has a range. */
    private const ONE_PORT_OF_A_RANGE = ['shadowsocks', 'vmess', 'trojan', 'vless', 'anytls'];

    /**
     * Each entry has the node's "type", the "groups" it is for, the cache key
     * of its heartbeat in "check" (null when it has none), whether one port is
     * to be picked from a range in "ports", and the "row" subscriptions get,
     * where last_check_at is still to be filled in. A node of a protocol from
     * ProtocolRegistry has its settings in "source": Outbound::render() makes
     * the user's own `mihomo` from them, and nothing else of it may leave.
     *
     * @return array<int,array{type:string,groups:string[],check:?string,ports:bool,row:array,source?:array}>
     */
    public static function all(): array
    {
        $version = Changes::nodes(Changes::maxAge(NodeIntervals::pull()));
        $stored = Cache::get(self::KEY);
        if (is_array($stored) && $version !== '' && $stored['version'] === $version) {
            return $stored['nodes'];
        }
        $nodes = self::prepare();
        Cache::put(self::KEY, ['version' => $version, 'nodes' => $nodes], 86400);
        return $nodes;
    }

    private static function prepare(): array
    {
        $nodes = [];
        // A table can be missing between an update of the code and the update
        // of the database.
        foreach (self::MODELS as $type => $model) {
            if (!ServerService::tableExists('v2_server_' . $type)) continue;
            $rows = $model::orderBy('sort', 'ASC')->get()->keyBy('id');
            foreach ($rows as $row) {
                if ($row['show']) {
                    $nodes[] = self::own($type, clone $row, $row['parent_id'] ? $rows->get($row['parent_id']) : null);
                }
            }
        }
        foreach (ProtocolRegistry::types() as $type) {
            if (!ServerService::tableExists(ProtocolRegistry::table($type))) continue;
            $rows = ProtocolRegistry::model($type)::orderBy('sort')->orderBy('id')->get()->keyBy('id')->toArray();
            foreach ($rows as $row) {
                if (!$row['show']) continue;
                try {
                    $nodes[] = self::protocol($type, Outbound::inherit($type, $row, $rows));
                } catch (ValidationException $e) {
                    // Its parent is gone or not one it can have. The panel does
                    // not let that happen, and it is no reason to refuse
                    // everybody in the group their other nodes.
                    Log::warning("Node {$type} #{$row['id']} is left out of subscriptions: " . implode(' ', $e->validator->errors()->all()));
                }
            }
        }
        return $nodes;
    }

    /** A relay's heartbeat is its parent's: nothing serves the relay itself. */
    private static function own(string $type, $node, $parent): array
    {
        $node['type'] = $type;
        $served = $node['id'];
        if (in_array($type, ['vless', 'vmess', 'trojan'], true)) {
            $served = $node['parent_id'] ?: $served;
        } elseif ($parent) {
            $served = $node['parent_id'];
            // Shadowsocks 2022 and Hysteria derive the server's key from it.
            $node['created_at'] = $parent['created_at'];
        }
        $node['last_check_at'] = null;
        if ($type === 'hysteria') {
            $node['server_key'] = Helper::getServerKey($node['created_at'], 16);
        }
        if ($type === 'shadowsocks') {
            // The node (V2bX) serves plain shadowsocks: neither of its cores
            // has a simple-obfs server. Handing clients an obfs plugin made
            // every connection to such a node fail, so it is never offered;
            // saving a node with obfs is refused (ServerShadowsocksSave).
            $node['obfs'] = null;
            $node['obfs_settings'] = null;
        }
        // REALITY's and ECH's private keys let whoever has them impersonate
        // the node or read what ECH hides. This is where they stop.
        foreach (['tls_settings' => ['private_key', 'ech_key'], 'encryption_settings' => ['private_key']] as $column => $secrets) {
            if (is_array($node[$column])) {
                $node[$column] = array_diff_key($node[$column], array_flip($secrets));
            }
        }
        $row = $node->toArray();
        if (in_array($type, ['vless', 'anytls'], true)) {
            $row = ServerService::withParentKeys($row, $parent ? $parent->toArray() : null);
        }
        return [
            'type' => $type,
            'groups' => self::groups($row['group_id']),
            'check' => CacheKey::get('SERVER_' . strtoupper($type) . '_LAST_CHECK_AT', $served),
            'ports' => in_array($type, self::ONE_PORT_OF_A_RANGE, true) && preg_match('/^\s*\d+\s*-\s*\d+\s*$/', (string)$row['port']) === 1,
            'row' => $row,
        ];
    }

    private static function protocol(string $type, array $node): array
    {
        $node['type'] = $type;
        $node['managed'] = Gateway::active($node) || !empty($node['managed']);
        $row = $node;
        $row['mihomo'] = null;
        if (Gateway::active($node)) {
            $row['host'] = $node['gateway_host'];
            $row['port'] = $node['server_port'];
            unset($row['gateway_host']);
        }
        // Only rendered credentials cross the admin boundary.
        $row = array_diff_key($row, ProtocolRegistry::all()[$type]['fields']);
        $row['last_check_at'] = null;
        return [
            'type' => $type,
            'groups' => self::groups($node['group_id']),
            'check' => $node['managed'] ? CacheKey::get('SERVER_' . strtoupper($type) . '_LAST_CHECK_AT', $node['parent_id'] ?: $node['id']) : null,
            'ports' => false,
            'row' => $row,
            'source' => $node,
        ];
    }

    /** As strings, whichever way they were saved: "1" and 1 are one group. */
    private static function groups($ids): array
    {
        return is_array($ids) ? array_map('strval', array_values($ids)) : [];
    }
}
