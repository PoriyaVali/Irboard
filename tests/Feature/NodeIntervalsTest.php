<?php

namespace Tests\Feature;

use App\Http\Requests\Admin\ConfigSave;
use App\Services\NodeIntervals;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Tests\Feature\Concerns\PanelFixtures;
use Tests\TestCase;

/** How often the nodes are told to pull and push, and what the admin may set. */
class NodeIntervalsTest extends TestCase
{
    use PanelFixtures;

    protected function setUp(): void
    {
        parent::setUp(); $this->setUpPanel();
        $this->createInstallTables(['v2_server_vless', 'v2_server_route']);
        DB::table('v2_server_group')->insert(['id' => 1, 'name' => 'group 1', 'created_at' => time(), 'updated_at' => time()]);
        config(['v2board.server_token' => 'interval-test-token']);
    }

    public function testValuesBelowTheFloorAreRaisedAndEmptyMeansTheDefault(): void
    {
        foreach ([[null, 60], ['', 60], [0, 60], [-5, 60], ['abc', 60], [1, 5], [4, 5], [5, 5], ['7', 7], [60, 60], [300, 300]] as [$value, $pull]) {
            $this->assertSame($pull, NodeIntervals::effective($value, NodeIntervals::PULL_MIN), var_export($value, true));
        }
        foreach ([[0, 60], [1, 10], [9, 10], [10, 10], [25, 25]] as [$value, $push]) {
            $this->assertSame($push, NodeIntervals::effective($value, NodeIntervals::PUSH_MIN), var_export($value, true));
        }
    }

    private function nodeConfig(): array
    {
        $id = DB::table('v2_server_vless')->insertGetId([
            'group_id' => json_encode(['1']), 'name' => 'node', 'rate' => '1', 'host' => 'node.example.test',
            'port' => 443, 'server_port' => 443, 'tls' => 0, 'network' => 'tcp', 'show' => 1, 'sort' => 1,
            'created_at' => time(), 'updated_at' => time(),
        ]);
        return $this->getJson('/api/v1/server/UniProxy/config?' . http_build_query([
            'token' => 'interval-test-token', 'node_id' => $id, 'node_type' => 'vless',
        ]))->assertOk()->json('base_config');
    }

    public function testNodesAreNeverToldToPollFasterThanTheFloor(): void
    {
        config(['v2board.server_pull_interval' => 1, 'v2board.server_push_interval' => 2]);
        $base = $this->nodeConfig();
        $this->assertSame(NodeIntervals::PULL_MIN, $base['pull_interval']);
        $this->assertSame(NodeIntervals::PUSH_MIN, $base['push_interval']);

        config(['v2board.server_pull_interval' => 12, 'v2board.server_push_interval' => 25]);
        $base = $this->nodeConfig();
        $this->assertSame([12, 25], [$base['pull_interval'], $base['push_interval']]);
    }

    public function testTheAdminCannotSaveAnIntervalBelowTheFloor(): void
    {
        $messages = (new ConfigSave())->messages();
        $check = function (array $data) use ($messages) {
            return Validator::make($data, array_intersect_key(ConfigSave::RULES, $data), $messages);
        };
        $this->assertFalse($check(['server_pull_interval' => 5, 'server_push_interval' => 10])->fails());
        $this->assertFalse($check(['server_pull_interval' => 15, 'server_push_interval' => 30])->fails());

        $low = $check(['server_pull_interval' => 4, 'server_push_interval' => 9]);
        $this->assertTrue($low->fails());
        $this->assertStringContainsString('۱۰ تا ۱۵', $low->errors()->first('server_pull_interval'));
        $this->assertStringContainsString('۲۰ تا ۳۰', $low->errors()->first('server_push_interval'));
        $this->assertTrue($check(['server_pull_interval' => 0])->fails());
    }
}
