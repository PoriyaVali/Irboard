<?php

namespace Tests\Feature;

use App\Protocols\Mihomo\ProtocolRegistry;
use App\Services\ServerService;
use App\Utils\CacheKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\PanelFixtures;
use Tests\TestCase;

/** What is in the node list a subscription is made of, and what never is. */
class PublishedNodesTest extends TestCase
{
    use PanelFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPanel();
        $this->createInstallTables(array_map(static function ($type) { return 'v2_server_' . $type; }, array_merge([
            'shadowsocks', 'vmess', 'vless', 'trojan', 'hysteria', 'tuic', 'anytls', 'v2node', 'mdns', 'trusttunnel', 'route',
        ], ProtocolRegistry::types())));
    }

    private function node(string $type, array $attrs = []): int
    {
        return DB::table('v2_server_' . $type)->insertGetId($attrs + [
            'name' => $type, 'group_id' => '["1"]', 'host' => 'node.example.test', 'port' => 443, 'server_port' => 443,
            'rate' => '1', 'show' => 1, 'sort' => 1, 'created_at' => 1700000000, 'updated_at' => 1700000000,
        ]);
    }

    /** @return array<string,array> the user's nodes by name */
    private function nodes(array $groups = [1]): array
    {
        $user = $this->makeActiveUser($this->makePlan(['group_id' => $groups[0]]));
        foreach (array_slice($groups, 1) as $group) {
            DB::table('v2_user_group')->insert(['user_id' => $user->id, 'group_id' => $group, 'is_paid' => 0, 'created_at' => 1, 'updated_at' => 1]);
        }
        return array_column((new ServerService())->getAvailableServers($user), null, 'name');
    }

    public function testSecretsOfTheNodeAreNotInTheList(): void
    {
        $tls = json_encode(['server_name' => 'cover.example.test', 'public_key' => 'PUBLIC', 'short_id' => 'ab', 'private_key' => 'SECRET-1', 'ech_key' => 'SECRET-2', 'ech_config' => 'CONFIG']);
        $this->node('vless', ['tls' => 2, 'tls_settings' => $tls, 'network' => 'tcp', 'encryption' => 'mlkem768x25519plus', 'encryption_settings' => '{"private_key":"SECRET-3","password":"PASSWORD"}']);
        $this->node('anytls', ['tls' => 2, 'tls_settings' => $tls]);
        $this->node('v2node', ['up_mbps' => 0, 'down_mbps' => 0, 'protocol' => 'vless', 'tls' => 2, 'tls_settings' => $tls, 'network' => 'tcp', 'encryption_settings' => '{"private_key":"SECRET-4"}']);
        $this->node('trusttunnel', ['hostname' => 'tt.example.test', 'cert_type' => 'acme', 'acme_email' => 'operator@example.test', 'cert_chain_path' => '/etc/SECRET-5', 'cert_key_path' => '/etc/SECRET-6']);
        $this->node('ssh', ['host' => 'inner.example.test', 'port' => 22, 'username' => 'SECRET-7', 'password' => 'SECRET-8', 'gateway_host' => 'edge.example.test', 'server_port' => 9443, 'host_key' => '["ssh-ed25519 AAAA"]']);

        $nodes = $this->nodes();
        $this->assertSame(['anytls', 'ssh', 'trusttunnel', 'v2node', 'vless'], collect($nodes)->keys()->sort()->values()->all());
        $this->assertStringNotContainsString('SECRET', json_encode($nodes));
        $this->assertStringNotContainsString('operator@', json_encode($nodes));
        $this->assertStringNotContainsString('inner.example.test', json_encode($nodes));
        $this->assertSame(['server_name' => 'cover.example.test', 'public_key' => 'PUBLIC', 'short_id' => 'ab', 'ech_config' => 'CONFIG'], $nodes['vless']['tls_settings']);
        $this->assertSame(['password' => 'PASSWORD'], $nodes['vless']['encryption_settings']);
        $this->assertSame(['edge.example.test', 9443], [$nodes['ssh']['host'], $nodes['ssh']['port']]);
        $this->assertSame('acme', $nodes['trusttunnel']['cert_type']);
    }

    public function testARelayIsItsParentReachedAnotherWay(): void
    {
        $keys = function (string $of) { return json_encode(['server_name' => 'cover.example.test', 'public_key' => $of, 'short_id' => $of]); };
        $root = $this->node('vless', ['name' => 'root', 'show' => 0, 'tls' => 2, 'tls_settings' => $keys('aa'), 'network' => 'tcp']);
        $this->node('vless', ['name' => 'relay', 'parent_id' => $root, 'host' => 'relay.example.test', 'tls' => 2, 'tls_settings' => $keys('bb'), 'network' => 'tcp']);
        $hysteria = $this->node('hysteria', ['name' => 'hy root', 'version' => 2, 'up_mbps' => 0, 'down_mbps' => 0, 'created_at' => 1600000000]);
        $this->node('hysteria', ['name' => 'hy relay', 'version' => 2, 'up_mbps' => 0, 'down_mbps' => 0, 'parent_id' => $hysteria, 'host' => 'hy.example.test']);
        Cache::put(CacheKey::get('SERVER_VLESS_LAST_CHECK_AT', $root), time(), 600);
        Cache::put(CacheKey::get('SERVER_HYSTERIA_LAST_CHECK_AT', $hysteria), time() - 400, 600);

        $nodes = $this->nodes();
        $this->assertArrayNotHasKey('root', $nodes);
        $this->assertSame(['aa', 'aa', 1], [$nodes['relay']['tls_settings']['public_key'], $nodes['relay']['tls_settings']['short_id'], $nodes['relay']['is_online']]);
        $this->assertSame([$nodes['hy root']['server_key'], 0], [$nodes['hy relay']['server_key'], $nodes['hy relay']['is_online']]);
    }

    public function testOneBrokenNodeDoesNotTakeTheOthersAway(): void
    {
        $this->node('socks5', ['name' => 'good', 'username' => '{{user_id}}', 'password' => '{{uuid}}']);
        $this->node('socks5', ['name' => 'orphan', 'host' => 'orphan.example.test', 'parent_id' => 77]);
        $this->node('shadowsocks', ['name' => 'range', 'cipher' => 'aes-128-gcm', 'port' => '20000-20009']);
        $this->node('shadowsocks', ['name' => 'typo', 'cipher' => 'aes-128-gcm', 'port' => '443,20000-20009', 'sort' => 2]);
        $nodes = $this->nodes();
        $this->assertEqualsCanonicalizing(['good', 'range', 'typo'], array_keys($nodes));
        $this->assertGreaterThanOrEqual(20000, $nodes['range']['port']);
        $this->assertLessThanOrEqual(20009, $nodes['range']['port']);
        $this->assertArrayNotHasKey('mport', $nodes['range']);
    }

    public function testEachAccountGetsItsGroupsNodesWithItsOwnCredentials(): void
    {
        foreach ([1 => '["1"]', 2 => '[2,"3"]', 3 => '[]'] as $sort => $groups) {
            $this->node('socks5', ['name' => 's' . $sort, 'host' => "s{$sort}.example.test", 'group_id' => $groups, 'sort' => $sort, 'username' => '{{user_id}}', 'password' => '{{uuid}}']);
        }
        $this->assertSame(['s1'], array_keys($one = $this->nodes([1])));
        $this->assertSame(['s2'], array_keys($this->nodes([3])));
        $this->assertSame(['s1', 's2'], array_keys($both = $this->nodes([1, 2])));
        $this->assertSame([], $this->nodes([4]));
        $this->assertNotSame($one['s1']['mihomo']['password'], $both['s1']['mihomo']['password']);
        $this->assertArrayNotHasKey('password', $one['s1']);
    }
}
