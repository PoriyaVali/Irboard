<?php

namespace Tests\Feature;

use App\Console\Commands\ActivateReservedPlans;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Concerns\PanelFixtures;
use Tests\TestCase;

/** Which commands the scheduler starts, and what stops it from doing so. */
class SchedulerTest extends TestCase
{
    use PanelFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPanel();
    }

    /** @return Event[] by command line, without PHP and artisan */
    private function events(): array
    {
        $events = [];
        foreach ($this->app->make(Schedule::class)->events() as $event) {
            $events[trim(preg_replace('/^.*?artisan\W*/', '', $event->command))] = $event;
        }
        return $events;
    }

    /** @return string[] the every-minute commands that would start now */
    private function started(): array
    {
        $started = [];
        foreach ($this->events() as $name => $event) {
            // Whether log files belong to www depends on the machine; and
            // Redis, where the traffic is, may not be there. Both below.
            if ($event->expression === '* * * * *' && !in_array($name, ['system:fix-logs-permissions', 'traffic:update'], true) && $event->filtersPass($this->app)) {
                $started[] = $name;
            }
        }
        return $started;
    }

    public function testARunThatDiedHoldsUpNoCommandForLong(): void
    {
        $held = 0;
        foreach ($this->events() as $name => $event) {
            if (!$event->withoutOverlapping) continue;
            $held++;
            // Laravel's own value is a day.
            $this->assertLessThanOrEqual(120, $event->expiresAt, $name);
            if ($event->expression === '* * * * *' && $name !== 'backup:scheduled') {
                $this->assertLessThanOrEqual(10, $event->expiresAt, $name);
            }
        }
        $this->assertGreaterThan(10, $held);

        // What a reboot in the middle of a run leaves behind.
        $this->makeOrder($this->makeUser(), ['status' => 1]);
        $this->assertTrue($this->events()['check:order']->mutex->create($this->events()['check:order']));
        $this->assertSame([], $this->started());
        $this->travel(11)->minutes();
        $this->assertSame(['check:order'], $this->started());
    }

    public function testACommandStartsOnlyWhenItHasSomethingToDo(): void
    {
        $now = time();
        $plan = $this->makePlan();
        $user = $this->makeActiveUser($plan);
        $unpaid = $this->makeOrder($user, ['status' => 0, 'created_at' => $now - 600]);
        $ticket = DB::table('v2_ticket')->insertGetId(['user_id' => $user->id, 'subject' => 's', 'level' => 0, 'status' => 0, 'reply_status' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $card = DB::table('v2_card_payments')->insertGetId(['order_id' => $unpaid->id, 'trade_no' => $unpaid->trade_no, 'user_id' => $user->id, 'status' => 'pending', 'expires_at' => $now + 600]
            + $this->required('v2_card_payments'));
        $reserved = $this->makeOrder($user, ['status' => 3]);
        DB::table('v2_reserved_plans')->insert(['user_id' => $user->id, 'order_id' => $reserved->id, 'plan_id' => $plan->id, 'period' => 'month_price', 'status' => 0, 'created_at' => $now, 'updated_at' => $now]);
        $this->assertSame([], $this->started(), 'all of it can wait');

        DB::table('v2_order')->where('id', $unpaid->id)->update(['status' => 1]);
        $this->assertSame(['check:order'], $this->started());
        DB::table('v2_order')->where('id', $unpaid->id)->update(['status' => 3]);

        DB::table('v2_ticket')->where('id', $ticket)->update(['updated_at' => $now - 86400]);
        $this->assertSame(['check:ticket'], $this->started());
        Artisan::call('check:ticket');
        $this->assertSame(1, (int)DB::table('v2_ticket')->value('status'));

        DB::table('v2_user')->where('id', $user->id)->update(['expired_at' => $now - 1]);
        $this->assertSame(['reserved:activate'], $this->started());
        DB::table('v2_reserved_plans')->update(['status' => 1]);

        DB::table('v2_card_payments')->where('id', $card)->update(['expires_at' => $now - 1]);
        $this->assertSame(['card:expire-pending'], $this->started());
        Artisan::call('card:expire-pending');

        DB::table('v2_bot_settings')->insert([['key' => 'backup_interval', 'value' => '60'], ['key' => 'backup_admin_chat', 'value' => '1'], ['key' => 'backup_last_run', 'value' => (string)($now - 3000)]]);
        $this->assertSame([], $this->started());
        DB::table('v2_bot_settings')->where('key', 'backup_last_run')->update(['value' => (string)($now - 3600)]);
        $this->assertSame(['backup:scheduled'], $this->started());
        DB::table('v2_bot_settings')->where('key', 'backup_interval')->update(['value' => '0']);
        $this->assertSame([], $this->started());
    }

    public function testACommandStartsWhenNobodyCanTellWhetherItHasSomethingToDo(): void
    {
        Schema::drop('v2_order');
        $this->assertSame(['check:order'], $this->started());
        config(['database.redis.default.port' => 1]);
        $this->app->forgetInstance('redis');
        \Illuminate\Support\Facades\Redis::clearResolvedInstance('redis');
        $this->assertTrue($this->events()['traffic:update']->filtersPass($this->app));
    }

    /** ActivateReservedPlans::due() and the check in PHP that follows it name the same accounts. */
    public function testReservedPlansAreFoundForTheAccountsThatNeedThem(): void
    {
        mt_srand(5);
        $plan = $this->makePlan();
        $gb = 1073741824;
        $now = time();
        $someone = (array)DB::table('v2_user')->find($this->makeUser()->id);
        for ($i = 0; $i < 120; $i++) {
            $limit = [0, 1, 10 * $gb][mt_rand(0, 2)];
            $left = [0, 104857599, 104857600, 104857601, 5 * $gb, -$gb][mt_rand(0, 5)];
            $used = max(0, $limit - $left);
            $id = DB::table('v2_user')->insertGetId([
                'id' => null, 'email' => "u{$i}@example.test", 'uuid' => "uuid-{$i}", 'token' => "token-{$i}",
                'plan_id' => mt_rand(0, 4) ? $plan->id : null, 'transfer_enable' => $limit, 'u' => intdiv($used, 3), 'd' => $used - intdiv($used, 3),
                'expired_at' => [null, 0, $now - 10, $now + 3590, $now + 3700, $now + 86400 * 30][mt_rand(0, 5)],
            ] + $someone);
            DB::table('v2_reserved_plans')->insert(['user_id' => $id, 'order_id' => $i, 'plan_id' => $plan->id, 'period' => 'month_price', 'status' => mt_rand(0, 3) ? 0 : 1, 'created_at' => $now, 'updated_at' => $now]);
        }
        $command = new ActivateReservedPlans();
        $needs = (function ($user) { return $this->needsActivation($user); })->bindTo($command, ActivateReservedPlans::class);
        $expected = \App\Models\User::whereIn('id', DB::table('v2_reserved_plans')->where('status', 0)->pluck('user_id'))->get()->filter($needs)->pluck('id')->sort()->values()->all();
        $this->assertGreaterThan(20, count($expected));
        $this->assertLessThan(DB::table('v2_reserved_plans')->where('status', 0)->count(), count($expected));
        $this->assertSame($expected, ActivateReservedPlans::due()->pluck('id')->sort()->values()->all());
    }

    /**
     * At every full hour the scheduler starts the look at cancelled orders a
     * moment after the five-minute look at open ones, and one of them at a
     * time may work. The second used to give up.
     */
    public function testAPaymentForACancelledOrderIsFoundWhileTheOtherRunIsAtWork(): void
    {
        config(['v2board.zibal' => ['zibal_merchant' => 'test-merchant']]);
        Bus::fake();
        $order = $this->makeOrder($this->makeUser(), ['status' => 2, 'total_amount' => 5000, 'created_at' => time() - 7200]);
        DB::table('payment_tracks')->insert(['track_id' => '777', 'trade_no' => $order->trade_no, 'order_id' => $order->id, 'user_id' => $order->user_id, 'amount' => 5000, 'is_used' => 0, 'created_at' => now()] + $this->required('payment_tracks'));
        Http::fake([
            '*/v1/inquiry' => Http::response(['result' => 100, 'status' => 1, 'amount' => 50000, 'orderId' => $order->trade_no]),
            '*/v1/verify' => Http::response(['result' => 100, 'status' => 1, 'amount' => 50000, 'orderId' => $order->trade_no]),
        ]);

        // The five-minute run, still at work for another second.
        $this->assertTrue(Cache::lock('payment_check_pending', 1)->get());
        $commands = array_keys($this->events());
        $hourly = array_values(array_filter($commands, function ($name) { return strpos($name, '--check-cancelled') !== false; }));
        $this->assertCount(1, $hourly);
        $this->assertSame(0, Artisan::call($hourly[0]));

        $this->assertSame([1, '777'], [(int)$order->fresh()->status, $order->fresh()->callback_no], 'paid, and waiting to be opened');
    }

    /** The five-minute run does not queue up behind one that takes long. */
    public function testTheFrequentPaymentCheckDoesNotWait(): void
    {
        $lock = Cache::lock('payment_check_pending', 600);
        $lock->get();
        $start = microtime(true);
        $this->assertSame(0, Artisan::call('payment:check-pending'));
        $this->assertLessThan(1, microtime(true) - $start);
        $this->assertNull(Cache::get('payment_recovery_last_run'));
        $lock->release();
        Artisan::call('payment:check-pending');
        $this->assertNotNull(Cache::get('payment_recovery_last_run'));
    }

    /** Values for the columns of a table that have no default. */
    private function required(string $table): array
    {
        $values = [];
        foreach (DB::select("PRAGMA table_info({$table})") as $column) {
            if ($column->notnull && $column->dflt_value === null && !$column->pk) {
                $values[$column->name] = stripos($column->type, 'char') !== false || stripos($column->type, 'text') !== false ? 'x' : 0;
            }
        }
        return $values;
    }
}
