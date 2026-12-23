<?php

namespace Tests\Unit;

use App\Protocols\ClashMeta;
use App\Protocols\ClashNyanpasu;
use App\Protocols\ClashVerge;
use App\Protocols\Loon;
use App\Protocols\Stash;
use App\Utils\Helper;
use Tests\TestCase;

/** A node with VLESS encryption refuses a client whose profile does not mention it. */
class VlessEncryptionProfileTest extends TestCase
{
    private const UUID = '11111111-1111-4111-8111-111111111111';

    private static function node(array $fields): array
    {
        return $fields + [
            'name' => 'encrypted', 'host' => 'node.example.test', 'port' => 443, 'network' => 'tcp', 'network_settings' => null,
            'tls' => 0, 'tls_settings' => [], 'flow' => null, 'encryption' => 'mlkem768x25519plus',
        ];
    }

    public function testEveryClientThatEncryptsIsToldHow(): void
    {
        foreach ([
            'mlkem768x25519plus.native.1rtt.KEY' => [['mode' => 'native', 'rtt' => '1rtt', 'password' => 'KEY'], ['encryption-mode=native', 'encryption-rtt=1rtt', 'encryption-public-keys=KEY']],
            'mlkem768x25519plus.xorpub.0rtt.100-111-1111.75-0-111.50-0-3333.KEY.KEY2' => [
                ['mode' => 'xorpub', 'rtt' => '0rtt', 'client_padding' => '100-111-1111.75-0-111.50-0-3333', 'password' => 'KEY.KEY2'],
                ['encryption-mode=xorpub', 'encryption-rtt=0rtt', 'encryption-public-keys=KEY.KEY2', 'encryption-padding=100-111-1111.75-0-111.50-0-3333'],
            ],
        ] as $value => [$settings, $loon]) {
            foreach ([['tls' => 0], ['tls' => 2, 'tls_settings' => ['server_name' => 'www.example.com', 'public_key' => 'PBK', 'short_id' => 'ab']]] as $tls) {
                $node = self::node($tls + ['encryption_settings' => $settings, 'flow' => 'xtls-rprx-vision']);
                foreach ([ClashMeta::class, ClashVerge::class, ClashNyanpasu::class, Stash::class] as $class) {
                    $proxy = $class::buildVless(self::UUID, $node);
                    $this->assertSame($value, $proxy['encryption'], $class);
                    $this->assertSame('xtls-rprx-vision', $proxy['flow'], $class);
                }
                parse_str(parse_url(trim(Helper::buildUri(self::UUID, $node + ['type' => 'vless'])), PHP_URL_QUERY), $link);
                $this->assertSame($value, $link['encryption']);
                $line = explode(',', trim(Loon::buildVless(self::UUID, $node)));
                $this->assertSame($loon, array_values(preg_grep('/^encryption-/', $line)));
                $this->assertSame(['flow=xtls-rprx-vision'], array_values(preg_grep('/^flow=/', $line)));
            }
        }
    }

    public function testNothingIsSaidOfItForANodeWithoutIt(): void
    {
        foreach ([null, '', 'none'] as $none) {
            $node = self::node(['encryption' => $none, 'encryption_settings' => ['password' => 'LEFT-OVER']]);
            $this->assertArrayNotHasKey('encryption', Stash::buildVless(self::UUID, $node));
            $this->assertStringNotContainsString('encryption', Loon::buildVless(self::UUID, $node));
        }
    }
}
