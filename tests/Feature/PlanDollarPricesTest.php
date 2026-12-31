<?php

namespace Tests\Feature;

use App\Models\BotSetting;
use App\Models\Plan;
use App\Services\AuthService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\PanelFixtures;
use Tests\TestCase;

/**
 * Dollar prices of plans: what the admin's form saves is what plan:sync-prices
 * works the toman prices out from, every quarter of an hour.
 */
class PlanDollarPricesTest extends TestCase
{
    use PanelFixtures;

    private const PERIODS = ['month', 'quarter', 'half_year', 'year', 'two_year', 'three_year', 'onetime', 'reset'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPanel();
        $this->createInstallTables(['v2_plan_prices']);
        BotSetting::set('usd_pricing_enabled', '1');
        $token = bin2hex(random_bytes(16));
        Cache::put(AuthService::authCacheKey($token), $this->makeUser(['is_admin' => 1])->only(['id', 'email', 'is_admin', 'is_staff']), 60);
        $this->withHeaders(['authorization' => $token]);
    }

    private function url(string $action): string
    {
        foreach (app('router')->getRoutes() as $route) {
            if ($route->getActionName() === 'App\\Http\\Controllers\\V1\\Admin\\PlanController@' . $action) {
                return '/' . $route->uri();
            }
        }
        $this->fail('Missing admin route');
    }

    /** Sends the plan form as the page does: every price field, an empty one without a value. */
    private function saveForm(array $fields): void
    {
        foreach (self::PERIODS as $period) {
            $fields += ["{$period}_price" => '', "{$period}_price_usd" => ''];
        }
        $this->post($this->url('save'), $fields + ['name' => 'طلایی', 'group_id' => 1, 'transfer_enable' => 100])->assertOk();
    }

    /** The plan as the page has it in its form. */
    private function shown(Plan $plan): array
    {
        return collect($this->get($this->url('fetch'))->assertOk()->json('data'))->firstWhere('id', $plan->id);
    }

    private function syncAt(int $rate): void
    {
        Cache::put('exchange_rate', ['rate' => $rate, 'time' => time(), 'date' => ''], 3600);
        $this->artisan('plan:sync-prices')->assertExitCode(0);
    }

    /** A plan sold in dollars that has been saved more than once: its prices are in both tables. */
    private function dollarPlan(): Plan
    {
        $usd = ['month_price_usd' => 1.49, 'quarter_price_usd' => 3.99];
        $plan = $this->makePlan($usd + ['month_price' => 89000, 'quarter_price' => 239000]);
        DB::table('v2_plan_prices')->insert(['plan_id' => $plan->id] + $usd);
        return $plan;
    }

    private function prices(Plan $plan): array
    {
        return array_map(function ($price) {
            return $price === null ? null : (int)$price;
        }, array_values($plan->fresh()->only(['month_price', 'quarter_price'])));
    }

    public function testAClearedDollarPriceDoesNotComeBack(): void
    {
        $plan = $this->dollarPlan();
        $this->saveForm(['id' => $plan->id, 'quarter_price' => 239000, 'quarter_price_usd' => '3.99']);
        $this->assertSame([null, 239000], $this->prices($plan), 'no longer sold by the month');

        $this->syncAt(70000);

        $this->assertSame([null, 279000], $this->prices($plan));
        $this->assertNull($this->shown($plan)['month_price_usd']);
    }

    public function testAFixedPriceInPlaceOfADollarPriceStays(): void
    {
        $plan = $this->dollarPlan();
        $this->saveForm(['id' => $plan->id, 'month_price' => 95000, 'quarter_price' => 239000, 'quarter_price_usd' => '3.99']);

        $this->syncAt(70000);

        $this->assertSame([95000, 279000], $this->prices($plan));
    }

    public function testDollarPricesARequestDoesNotNameAreKept(): void
    {
        $plan = $this->dollarPlan();
        $this->post($this->url('save'), ['id' => $plan->id, 'name' => 'نقره‌ای', 'group_id' => 1, 'transfer_enable' => 50])->assertOk();

        $this->syncAt(70000);

        $this->assertSame('نقره‌ای', $plan->fresh()->name);
        $this->assertSame([104000, 279000], $this->prices($plan));
    }

    public function testANewPlanFollowsTheDollarFromTheStart(): void
    {
        $this->saveForm(['month_price_usd' => '1.49']);
        $plan = Plan::firstOrFail();
        $this->assertSame([89000, null], $this->prices($plan));

        $this->syncAt(70000);

        $this->assertSame([104000, null], $this->prices($plan));
        $this->assertSame(1, DB::table('v2_plan_prices')->count());
    }

    public function testTheFormShowsTheDollarPricesTheSyncWorksWith(): void
    {
        // `plan:sync-prices --reverse` works dollar prices out for plans that
        // had none, and writes them to v2_plan_prices alone.
        $plan = $this->makePlan(['month_price' => 89000]);
        DB::table('v2_plan_prices')->insert(['plan_id' => $plan->id]);
        $this->artisan('plan:sync-prices', ['--reverse' => true])->assertExitCode(0);
        // One saved for the first time before new plans were recorded there.
        $once = $this->makePlan(['month_price' => 89000, 'month_price_usd' => 1.49]);

        foreach ([[$plan, 1.48, 103000], [$once, 1.49, 104000]] as [$plan, $usd, $toman]) {
            $form = $this->shown($plan);
            $this->assertEquals($usd, $form['month_price_usd']);
            // Saving what the form shows changes no price.
            $this->saveForm(array_filter(array_intersect_key($form, array_flip(['id', 'month_price', 'month_price_usd']))));
            $this->syncAt(70000);
            $this->assertSame([$toman, null], $this->prices($plan));
        }
    }

    public function testDollarPricesSetOnTheCommandLineLast(): void
    {
        $plan = $this->dollarPlan();
        $command = $this->artisan('plan:set-usd');
        foreach (['ماهانه' => ['1.49', '1.99'], 'سه‌ماهه' => ['3.99', '0'], 'شش‌ماهه' => ['', null], 'یک‌ساله' => ['', null],
            'دوساله' => ['', null], 'سه‌ساله' => ['', null], 'یکبار' => ['', null], 'ریست' => ['', null]] as $label => [$now, $new]) {
            $command->expectsQuestion("   {$label} (فعلی: \${$now}) - قیمت USD جدید (خالی=بدون تغییر, 0=حذف)", $new);
        }
        $command->assertExitCode(0)->run();

        $this->syncAt(70000);

        $this->assertSame([139000, 239000], $this->prices($plan));
    }
}
