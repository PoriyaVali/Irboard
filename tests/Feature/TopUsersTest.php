<?php

namespace Tests\Feature;

use App\Http\Controllers\V1\Admin\ServerTrafficController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\PanelFixtures;
use Tests\TestCase;

/** The ranking of accounts by traffic on the administrator's dashboard. */
class TopUsersTest extends TestCase
{
    use PanelFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPanel();
        $this->createInstallTables(['v2_stat_user']);
    }

    private function traffic(int $userId, int $daysAgo, float $gb): void
    {
        DB::table('v2_stat_user')->insert(['user_id' => $userId, 'server_rate' => 1, 'u' => 0, 'd' => (int)($gb * 1073741824), 'record_type' => 'd',
            'record_at' => strtotime("-{$daysAgo} days midnight"), 'created_at' => time(), 'updated_at' => time()]);
    }

    private function ranking(array $query = []): array
    {
        $response = app(ServerTrafficController::class)->topUsers(Request::create('/', 'GET', $query));
        return array_map(fn ($row) => [$row['user_id'], $row['email'], $row['total_gb']], $response->getOriginalContent()['data']);
    }

    public function testTheTrafficOfTheChosenDaysIsAddedUp(): void
    {
        $a = $this->makeUser();
        $b = $this->makeUser();
        $this->traffic($a->id, 1, 1);
        $this->traffic($a->id, 2, 2);
        $this->traffic($b->id, 1, 2.5);
        $this->traffic($b->id, 20, 4);
        $this->traffic(999, 1, 0.5);

        $this->assertEquals([[$b->id, $b->email, 6.5], [$a->id, $a->email, 3], [999, 'Unknown #999', 0.5]], $this->ranking());
        $this->assertEquals([[$a->id, $a->email, 3], [$b->id, $b->email, 2.5], [999, 'Unknown #999', 0.5]], $this->ranking(['days' => 7]));
        // Not a number of days: the shortest time, not all of the table.
        $this->assertEquals([[$b->id, $b->email, 2.5], [$a->id, $a->email, 1], [999, 'Unknown #999', 0.5]], $this->ranking(['days' => 'x']));
    }

    public function testTheTableIsReadOnceInFiveMinutes(): void
    {
        $user = $this->makeUser();
        $this->traffic($user->id, 1, 1);
        $first = $this->ranking();
        DB::enableQueryLog();
        $this->assertSame($first, $this->ranking());
        $this->assertSame([], DB::getQueryLog());

        $this->traffic($user->id, 2, 1);
        $this->travel(301)->seconds();
        $this->assertEquals([[$user->id, $user->email, 2]], $this->ranking());
    }
}
