<?php

namespace Tests\Feature;

use App\Protocols\Clash;
use App\Protocols\ClashMeta;
use App\Protocols\ClashNyanpasu;
use App\Protocols\ClashVerge;
use App\Protocols\General;
use App\Protocols\Hiddify\Hiddify;
use App\Protocols\Loon;
use App\Protocols\Mihomo;
use App\Protocols\QuantumultX;
use App\Protocols\Shadowrocket;
use App\Protocols\Singbox\Singbox;
use App\Protocols\Singbox\SingboxOld;
use App\Protocols\Stash;
use App\Protocols\Surfboard;
use App\Protocols\Surge;
use App\Utils\V2nodeShape;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * v2node nodes, which keep TLS and transport in tls_settings and
 * network_settings whatever their protocol is, in every subscription format.
 * Stash, Loon, Surge and Surfboard read the per-protocol tables' columns and
 * answered 500 for the whole subscription as soon as one such node was shown.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class V2nodeSubscriptionTest extends TestCase
{
    private const USER = ['id' => 7, 'uuid' => '11111111-2222-3333-4444-555555555555', 'token' => 'fictional',
        'u' => 0, 'd' => 0, 'transfer_enable' => 1073741824, 'expired_at' => 1900000000];

    /** A row of v2_server_v2node as ServerService hands it to the builders. */
    private static function node(string $protocol, array $columns = []): array
    {
        return $columns + ['id' => 1, 'type' => 'v2node', 'protocol' => $protocol, 'name' => "v2node {$protocol}",
            'host' => 'node.example.test', 'port' => 443, 'server_port' => 443, 'listen_ip' => '0.0.0.0',
            'tls' => $protocol === 'shadowsocks' ? 0 : 1,
            'tls_settings' => ['server_name' => "{$protocol}.sni.example.test", 'allow_insecure' => '1'],
            'flow' => null, 'network' => 'tcp', 'network_settings' => null, 'encryption' => null, 'encryption_settings' => null,
            'disable_sni' => 0, 'udp_relay_mode' => 'native', 'zero_rtt_handshake' => 0, 'congestion_control' => 'bbr',
            'cipher' => 'aes-128-gcm', 'up_mbps' => 100, 'down_mbps' => 100, 'obfs' => null, 'obfs_password' => null,
            'padding_scheme' => null, 'created_at' => 1700000000, 'updated_at' => 1700000000];
    }

    private static function nodes(): array
    {
        return array_map([self::class, 'node'], ['shadowsocks', 'vmess', 'vless', 'trojan', 'hysteria2', 'tuic', 'anytls']);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $_SERVER['HTTP_HOST'] = 'panel.example.test';
    }

    public function testEveryFormatServesASubscriptionWithV2nodeNodes(): void
    {
        foreach ([Clash::class, ClashMeta::class, ClashNyanpasu::class, ClashVerge::class, General::class, Hiddify::class,
            Loon::class, Mihomo::class, QuantumultX::class, Shadowrocket::class, Singbox::class, SingboxOld::class,
            Stash::class, Surfboard::class, Surge::class] as $class) {
            $this->assertNotSame('', (string)(new $class(self::USER, self::nodes()))->handle(), $class);
            // One node alone too: each of them may be the only one a panel has.
            foreach (self::nodes() as $node) {
                $this->assertIsString((string)(new $class(self::USER, [$node]))->handle(), $class . ' ' . $node['name']);
            }
        }
    }

    public function testEachClientLearnsTheCertificateNameOfAV2nodeNode(): void
    {
        $expected = [
            Loon::class => ['vmess', 'vless', 'trojan', 'hysteria2', 'anytls'],
            Surge::class => ['vmess', 'trojan', 'hysteria2', 'anytls'],
            Surfboard::class => ['vmess', 'trojan', 'anytls'],
        ];
        foreach ($expected as $class => $protocols) {
            $lines = [];
            foreach (preg_split('/\R/', (new $class(self::USER, self::nodes()))->handle()) as $line) {
                if (preg_match('/\Av2node (\w+)=/', $line, $found)) $lines[$found[1]] = $line;
            }
            foreach ($protocols as $protocol) {
                $this->assertArrayHasKey($protocol, $lines, $class);
                $this->assertStringContainsString("{$protocol}.sni.example.test", $lines[$protocol], $class);
                $this->assertStringContainsString('skip-cert-verify=true', $lines[$protocol], $class);
            }
            $this->assertArrayHasKey('shadowsocks', $lines, $class);
        }
        foreach ([Stash::class => ['vmess', 'vless', 'trojan', 'hysteria2', 'tuic'],
            ClashMeta::class => ['vmess', 'vless', 'trojan', 'hysteria2', 'tuic', 'anytls'],
            ClashVerge::class => ['vmess', 'vless', 'trojan', 'hysteria2', 'tuic', 'anytls'],
            ClashNyanpasu::class => ['vmess', 'vless', 'trojan', 'hysteria2', 'tuic', 'anytls']] as $class => $protocols) {
            $proxies = array_column(Yaml::parse((new $class(self::USER, self::nodes()))->handle())['proxies'], null, 'name');
            foreach ($protocols as $protocol) {
                $proxy = $proxies["v2node {$protocol}"] ?? null;
                $this->assertNotNull($proxy, "{$class} {$protocol}");
                $this->assertSame("{$protocol}.sni.example.test", $proxy['servername'] ?? $proxy['sni'] ?? null, "{$class} {$protocol}");
                $this->assertTrue($proxy['skip-cert-verify'], "{$class} {$protocol}");
            }
        }
    }

    public function testClassicClashObfuscatesOnlyAShadowsocksNodeThatDoes(): void
    {
        $plain = self::node('shadowsocks');
        $http = self::node('shadowsocks', ['name' => 'obfuscated', 'network' => 'http',
            'network_settings' => ['Host' => 'cover.example.test', 'path' => '/o']]);
        [$first, $second] = Yaml::parse((new Clash(self::USER, [$plain, $http]))->handle())['proxies'];
        // The precedence of ?? over == gave every v2node Shadowsocks node the
        // obfs plugin, which the node does not speak.
        $this->assertArrayNotHasKey('plugin', $first);
        $this->assertSame('obfs', $second['plugin']);
        $this->assertSame('cover.example.test', $second['plugin-opts']['host']);
    }

    public function testANodeOfAnotherTypeIsLeftAlone(): void
    {
        $server = ['type' => 'trojan', 'name' => 'own table', 'server_name' => 'kept.example.test', 'allow_insecure' => 0];
        $this->assertSame($server, V2nodeShape::unwrap($server));
        $hysteria = V2nodeShape::unwrap(self::node('hysteria2'));
        $this->assertSame(['hysteria', 2, 'hysteria2.sni.example.test', 1],
            [$hysteria['type'], $hysteria['version'], $hysteria['server_name'], $hysteria['insecure']]);
        $this->assertNull(V2nodeShape::unwrap(self::node('tuic', ['tls_settings' => null]))['server_name']);
    }

    /**
     * mihomo from v1.19.31 refuses the whole profile for one pattern whose
     * wildcard is not a label of its own: "+" is only a leading label, "*"
     * only a whole one.
     */
    public function testShippedClashTemplatesHoldNoPatternMihomoRefuses(): void
    {
        foreach (glob(base_path('resources/rules/default*.yaml')) as $file) {
            $dns = Yaml::parseFile($file)['dns'] ?? [];
            $patterns = array_merge($dns['fake-ip-filter'] ?? [], array_keys($dns['nameserver-policy'] ?? []));
            foreach ($patterns as $pattern) {
                if (preg_match('/\A(geosite|rule-set|geoip):/i', $pattern)) continue;
                foreach (explode('.', $pattern) as $position => $label) {
                    if (strpos($label, '*') !== false) $this->assertSame('*', $label, basename($file) . ' ' . $pattern);
                    if (strpos($label, '+') !== false) $this->assertSame(['+', 0], [$label, $position], basename($file) . ' ' . $pattern);
                }
            }
        }
    }
}
