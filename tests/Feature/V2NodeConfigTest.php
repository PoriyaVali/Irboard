<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\PanelFixtures;
use Tests\TestCase;

/** GET /api/v2/server/config, the configuration of a v2node node. */
class V2NodeConfigTest extends TestCase
{
    use PanelFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPanel();
        $this->createInstallTables(['v2_server_v2node', 'v2_server_route']);
        config(['v2board.server_token' => 'v2-token']);
        DB::table('v2_server_v2node')->insert(['id' => 5, 'group_id' => '["1"]', 'name' => 'node', 'rate' => '1', 'host' => 'a.example.test', 'port' => '443', 'server_port' => 443,
            'listen_ip' => '0.0.0.0', 'protocol' => 'vless', 'tls' => 0, 'network' => 'tcp', 'up_mbps' => 0, 'down_mbps' => 0, 'created_at' => 1, 'updated_at' => 1]);
    }

    /** These ended the PHP process, which under webman serves everybody else too. */
    public function testARefusedNodeGetsAnAnswerAndTheProcessGoesOn(): void
    {
        foreach (['' => 'token is null', 'token=wrong&node_id=5' => 'token is error', 'token=v2-token&node_id=6' => 'server is not exist'] as $query => $message) {
            $this->getJson('/api/v2/server/config?' . $query)->assertOk()->assertExactJson(['status' => 'fail', 'message' => $message]);
        }
    }

    public function testAnUnchangedConfigurationIsNotSentAgain(): void
    {
        $url = '/api/v2/server/config?token=v2-token&node_id=5';
        $first = $this->getJson($url)->assertOk()->assertJsonPath('server_port', 443);
        $tag = $first->headers->get('ETag');
        $this->assertMatchesRegularExpression('/^"[0-9a-f]{40}"$/', $tag);
        $this->getJson($url, ['If-None-Match' => $tag])->assertStatus(304)->assertHeader('ETag', $tag);
        $this->getJson($url, ['If-None-Match' => trim($tag, '"')])->assertStatus(304);

        DB::table('v2_server_v2node')->where('id', 5)->update(['server_port' => 444]);
        $this->getJson($url, ['If-None-Match' => $tag])->assertOk()->assertJsonPath('server_port', 444);
    }
}
