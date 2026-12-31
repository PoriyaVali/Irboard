<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\ReservedPlan;
use App\Models\User;
use App\Services\OrderService;
use Tests\Feature\Concerns\PanelFixtures;
use Tests\TestCase;

/** What a customer has once a paid package is opened, by the state of the plan they had. */
class PackageDeliveryTest extends TestCase
{
    use PanelFixtures;

    private const GB = 1073741824;
    private const DAY = 86400;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPanel();
    }

    /** Buy a month of $plan the way the shop does, and pay for it. */
    private function buy(User $user, $plan): Order
    {
        $order = new Order();
        $service = new OrderService($order);
        $order->user_id = $user->id;
        $order->plan_id = $plan->id;
        $order->period = 'month_price';
        $order->trade_no = md5(uniqid('', true));
        $order->total_amount = $plan->month_price;
        $service->setOrderType($user);
        $order->save();
        $this->assertTrue((new OrderService($order))->paid('gateway'));
        return $order->fresh();
    }

    /** @dataProvider plansThatGiveWay */
    public function testAPackageThatTakesEffectAtOnceStartsWithAllItsTraffic(int $usedGb, ?int $left, bool $renews, int $type): void
    {
        foreach ([0, 1] as $carryOver) {
            $old = $this->makePlan(['carry_over_days' => $carryOver]);
            $end = $left === null ? null : time() + $left;
            $user = $this->makeActiveUser($old, ['u' => $usedGb * self::GB, 'd' => 7, 'expired_at' => $end]);
            $new = $renews ? $old : $this->makePlan(['transfer_enable' => 50, 'group_id' => 2, 'carry_over_days' => $carryOver]);

            $order = $this->buy($user, $new);

            $this->assertSame([$type, 3], [(int)$order->type, (int)$order->status]);
            $user->refresh();
            $this->assertSame([0, 0], [(int)$user->u, (int)$user->d], 'what was used counted against the old package');
            $this->assertSame((int)$new->transfer_enable * self::GB, (int)$user->transfer_enable);
            $this->assertSame([$new->id, (int)$new->group_id], [(int)$user->plan_id, (int)$user->group_id]);
            $from = $renews && $carryOver ? max(time(), $end) : time();
            $this->assertEqualsWithDelta(OrderService::periodEnd('month_price', $from), (int)$user->expired_at, 5);
        }
    }

    public function plansThatGiveWay(): array
    {
        return [
            'used up, same plan again' => [100, 20 * self::DAY, true, 2],
            'used up, another plan' => [100, 20 * self::DAY, false, 3],
            'last half hour, same plan again' => [60, 1800, true, 2],
            'last half hour, another plan' => [60, 1800, false, 3],
            'never expires, another plan' => [60, null, false, 3],
            'expired, same plan again' => [60, -self::DAY, true, 1],
            'expired, another plan' => [60, -self::DAY, false, 1],
        ];
    }

    public function testAPackageThatWaitsLeavesTheRunningOneAsItIs(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeActiveUser($plan, ['u' => 60 * self::GB]);
        $end = (int)$user->expired_at;

        $order = $this->buy($user, $plan);

        $this->assertTrue(ReservedPlan::where('order_id', $order->id)->where('status', 0)->exists());
        $user->refresh();
        $this->assertSame([60 * self::GB, 100 * self::GB, $end], [(int)$user->u, (int)$user->transfer_enable, (int)$user->expired_at]);
    }
}
