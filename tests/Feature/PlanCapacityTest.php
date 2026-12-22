<?php

namespace Tests\Feature;

use App\Services\AuthService;
use App\Services\PlanService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\PanelFixtures;
use Tests\TestCase;

/** How many places a plan with a limit has left, and what finding out costs. */
class PlanCapacityTest extends TestCase
{
    use PanelFixtures;

    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPanel();
        $this->createInstallTables(['v2_plan_prices']);
        $token = 'capacity-' . bin2hex(random_bytes(16));
        Cache::put(AuthService::authCacheKey($token), $this->makeUser()->only(['id', 'email', 'is_admin', 'is_staff']), 3600);
        $this->headers = ['authorization' => $token];
    }

    private function fetch(): array
    {
        $counts = 0;
        DB::listen(function ($query) use (&$counts) {
            if (stripos($query->sql, 'count(*) as count') !== false) $counts++;
        });
        $plans = $this->withHeaders($this->headers)->getJson('/api/v1/user/plan/fetch')->assertOk()->json('data');
        return [array_column($plans, 'capacity_limit', 'id'), $counts];
    }

    public function testOnlyPlansWithALimitAreCounted(): void
    {
        $open = $this->makePlan(['capacity_limit' => null]);
        $this->makeActiveUser($open);
        $this->assertSame([[$open->id => null], 0], $this->fetch());

        $limited = $this->makePlan(['capacity_limit' => 3]);
        $empty = $this->makePlan(['capacity_limit' => 5]);
        $this->makeActiveUser($limited);
        $this->makeActiveUser($limited, ['expired_at' => null]);
        $this->makeActiveUser($limited, ['expired_at' => time() - 60]);
        $this->assertSame([[$open->id => null, $limited->id => 1, $empty->id => 5], 1], $this->fetch());

        $this->assertTrue((new PlanService($limited->id))->haveCapacity());
        $this->makeActiveUser($limited);
        $this->assertFalse((new PlanService($limited->id))->haveCapacity());
        $this->assertTrue((new PlanService($empty->id))->haveCapacity());
        $this->assertTrue((new PlanService($open->id))->haveCapacity());
        $this->assertEquals([$open->id => 1, $limited->id => 3], PlanService::countActiveUsers()->map->count->all());
    }
}
