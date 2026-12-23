<?php

namespace Tests\Unit;

use App\Utils\Helper;
use PHPUnit\Framework\TestCase;

/** The tt:// link as TrustTunnel's DEEP_LINK.md has clients read it. */
class TrusttunnelLinkTest extends TestCase
{
    private const NODE = [
        'type' => 'trusttunnel', 'name' => 'Node', 'host' => 'node.example.test', 'port' => 8443, 'server_port' => 443,
        'hostname' => 'cert.example.test', 'cert_type' => 'letsencrypt', 'custom_sni' => null, 'anti_dpi' => false,
        'client_random_prefix' => null, 'upstream_protocol' => '', 'has_ipv6' => false, 'dns_upstreams' => null,
    ];

    /** @return array<int,string> what a client reads, by tag */
    private function link(array $node): array
    {
        $uri = Helper::buildUri('11111111-2222-3333-4444-555555555555', array_replace(self::NODE, $node));
        $this->assertMatchesRegularExpression('~^tt://\?[A-Za-z0-9_-]+\r\n$~', $uri);
        $data = base64_decode(strtr(substr(trim($uri), 6), '-_', '+/'), true);
        $number = function () use (&$data) {
            $size = 1 << (ord($data[0]) >> 6);
            $value = ord($data[0]) & 0x3F;
            for ($i = 1; $i < $size; $i++) {
                $value = $value << 8 | ord($data[$i]);
            }
            $data = substr($data, $size);
            return $value;
        };
        $fields = [];
        while ($data !== '') {
            $tag = $number();
            $length = $number();
            $this->assertArrayNotHasKey($tag, $fields);
            $this->assertGreaterThanOrEqual($length, strlen($data));
            $fields[$tag] = substr($data, 0, $length);
            $data = substr($data, $length);
        }
        return $fields;
    }

    public function testSubscribersConnectWhereTheNodeIsReached(): void
    {
        // Behind port forwarding, server_port is nobody's business but the node's.
        $this->assertSame('node.example.test:8443', $this->link([])[0x02]);
        $this->assertSame('192.0.2.7:443', $this->link(['host' => '192.0.2.7', 'port' => '443'])[0x02]);
        $this->assertSame('[2001:db8::7]:443', $this->link(['host' => '2001:db8::7', 'port' => 443])[0x02]);
    }

    public function testIpv6IsSaidEitherWay(): void
    {
        // Without the field a client takes it that the endpoint has IPv6.
        $this->assertSame("\x00", $this->link([])[0x04]);
        $this->assertSame("\x01", $this->link(['has_ipv6' => true])[0x04]);
    }

    public function testTheRestOfTheNode(): void
    {
        $uuid = '11111111-2222-3333-4444-555555555555';
        $this->assertSame([
            0x01 => 'cert.example.test', 0x02 => 'node.example.test:8443', 0x05 => $uuid, 0x06 => $uuid, 0x0C => 'Node', 0x04 => "\x00",
        ], $this->link([]));
        $this->assertSame('node.example.test', $this->link(['hostname' => ''])[0x01]);
        $this->assertSame('node.example.test', $this->link(['hostname' => null])[0x01]);
        $all = $this->link([
            'cert_type' => 'self-signed', 'custom_sni' => 'front.example.test', 'anti_dpi' => 1, 'client_random_prefix' => 'aabb/ffff',
            'upstream_protocol' => 'http3', 'dns_upstreams' => "tls://1.1.1.1\nhttps://dns.example.test/dns-query", 'name' => str_repeat('ن', 40),
        ]);
        $this->assertSame(["\x01", 'front.example.test', "\x01", 'aabb/ffff', "\x02"], [$all[0x07], $all[0x03], $all[0x0A], $all[0x0B], $all[0x09]]);
        $this->assertSame("\x0Dtls://1.1.1.1\x22https://dns.example.test/dns-query", $all[0x0D]);
        $this->assertSame(str_repeat('ن', 40), $all[0x0C]);
        $this->assertSame("\x01", $this->link(['upstream_protocol' => 'http2'])[0x09]);
    }
}
