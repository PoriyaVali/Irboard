<?php

namespace Tests\Feature;

use App\Jobs\SendTelegramJob;
use App\Models\LoyaltyLog;
use App\Models\Order;
use App\Models\Plan;
use App\Models\User;
use App\Services\LoyaltyHistoryService;
use App\Services\OrderService;
use App\Services\Telegram\TelegramBotService;
use Illuminate\Http\Client\Request as SentRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Concerns\PanelFixtures;
use Tests\TestCase;

/**
 * loyalty:backfill: the points of purchases from before loyalty points, and
 * the back-to-back bonus they would have earned, credited once.
 */
class LoyaltyBackfillTest extends TestCase
{
    use PanelFixtures;

    private const DAY = 86400;

    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPanel();
        $this->createInstallTables(['v2_loyalty_log', 'v2_bot_texts', 'v2_log']);
        config([
            'v2board.loyalty_enable' => 1,
            'v2board.loyalty_toman_per_point' => 1000,
            'v2board.loyalty_point_toman' => 40,
            'v2board.loyalty_streak3_points' => 100,
            'v2board.loyalty_streak6_points' => 300,
            'v2board.telegram_bot_token' => 'fake-token',
            'v2board.app_url' => 'https://panel.example.com',
            'v2board.try_out_plan_id' => 0,
        ]);
        LoyaltyHistoryService::flush();
        Http::fake(function (SentRequest $request) {
            $this->sent[] = $request;
            if (str_contains($request->url(), '/getChatMember')) {
                return Http::response(['ok' => true, 'result' => ['status' => 'member']]);
            }
            return Http::response(['ok' => true, 'result' => ['message_id' => 10]]);
        });
    }

    /** An order opened $daysAgo days ago, as an old purchase sits in the table. */
    private function past(User $user, Plan $plan, float $daysAgo, array $attrs = []): Order
    {
        $at = time() - (int)round($daysAgo * self::DAY);
        return $this->makeOrder($user, array_merge([
            'plan_id' => $plan->id, 'type' => 2, 'period' => 'month_price', 'total_amount' => 100000,
            'status' => 3, 'created_at' => $at, 'paid_at' => $at,
        ], $attrs));
    }

    private function backfill(array $options = []): string
    {
        $this->assertSame(0, Artisan::call('loyalty:backfill', $options));
        return Artisan::output();
    }

    /** [type, points, order_id or detail] of each history row, oldest first. */
    private function rows(User $user): array
    {
        return LoyaltyLog::where('user_id', $user->id)->orderBy('id')->get()
            ->map(fn ($row) => [$row->type, (int)$row->points, $row->order_id !== null ? (int)$row->order_id : $row->detail])->all();
    }

    private function notices(): array
    {
        return array_values(array_map(fn ($r) => $r->data(), array_filter($this->sent,
            fn ($r) => str_ends_with($r->url(), '/sendMessage'))));
    }

    public function testADryRunReportsAndWritesNothing(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeUser(['telegram_id' => 7001]);
        $this->past($user, $plan, 300);
        $this->past($user, $plan, 200, ['total_amount' => 50000]);

        $out = $this->backfill();

        $this->assertStringContainsString('خریدها: 2 - امتیاز: 150', $out);
        $this->assertStringContainsString('ارزش خرج‌کردن: 6,000 تومان', $out);
        $this->assertStringContainsString('پیام تلگرام: 1', $out);
        $this->assertStringContainsString('loyalty:backfill --apply', $out);
        $this->assertSame([], $this->rows($user));
        $this->assertSame(0, (int)$user->fresh()->loyalty_points);
        $this->assertSame([], $this->notices());
    }

    public function testApplyCreditsWhatWasOpenedOnce(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeUser(['telegram_id' => 7002]);
        // Opened, then its remaining value went to a plan change.
        $offset = $this->past($user, $plan, 400, ['total_amount' => 60000, 'status' => 4]);
        $change = $this->past($user, $plan, 300, ['type' => 3, 'total_amount' => 40000, 'surplus_order_ids' => json_encode([$offset->id])]);
        // A late payment of a cancelled order went to the wallet and never opened.
        $this->past($user, $plan, 250, ['total_amount' => 80000, 'status' => 4]);
        $this->past($user, $plan, 240, ['type' => 9, 'period' => 'deposit', 'plan_id' => 0, 'total_amount' => 200000]);
        $this->past($user, $plan, 230, ['total_amount' => 90000, 'status' => 2]);
        $this->past($user, $plan, 220, ['total_amount' => 70000, 'status' => 0]);
        // Wallet money spent on a plan earns like gateway money.
        $wallet = $this->past($user, $plan, 100, ['total_amount' => 30000, 'balance_amount' => 20000]);

        $this->backfill(['--apply' => true]);

        $this->assertSame([
            ['history', 60, $offset->id], ['history', 40, $change->id], ['history', 50, $wallet->id],
        ], $this->rows($user));
        $this->assertSame([60, 100, 150], LoyaltyLog::where('user_id', $user->id)->orderBy('id')->pluck('balance')->map(fn ($b) => (int)$b)->all());
        $this->assertSame(150, (int)$user->fresh()->loyalty_points);
        $notices = $this->notices();
        $this->assertCount(1, $notices);
        $this->assertSame(7002, (int)$notices[0]['chat_id']);
        $this->assertStringContainsString('بابت 3 خرید قبلی شما 150 امتیاز', $notices[0]['text']);
        $this->assertStringContainsString('موجودی امتیاز شما: 150', $notices[0]['text']);

        // A second run finds nothing left and says nothing.
        $this->sent = [];
        $out = $this->backfill(['--apply' => true]);
        $this->assertStringContainsString('کاربران: 0', $out);
        $this->assertCount(3, $this->rows($user));
        $this->assertSame(150, (int)$user->fresh()->loyalty_points);
        $this->assertSame([], $this->notices());
    }

    public function testOrdersAwardedLiveAreNotCreditedAgain(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeUser(['loyalty_points' => 25]);
        $old = $this->past($user, $plan, 300);
        $live = $this->past($user, $plan, 2, ['total_amount' => 25000]);
        DB::table('v2_loyalty_log')->insert(['user_id' => $user->id, 'points' => 25, 'balance' => 25, 'type' => 'order',
            'order_id' => $live->id, 'detail' => $live->trade_no, 'created_at' => time()]);

        $this->backfill(['--apply' => true]);

        $this->assertSame([['order', 25, $live->id], ['history', 100, $old->id]], $this->rows($user));
        $this->assertSame(125, (int)$user->fresh()->loyalty_points);
    }

    public function testAnAccountWhoseHistoryIsWorthNothingIsLeftAlone(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeUser(['telegram_id' => 7003]);
        $this->past($user, $plan, 300, ['total_amount' => 20000]);
        // A plan change that handed 50,000 back to the wallet.
        $this->past($user, $plan, 200, ['type' => 3, 'total_amount' => 0, 'refund_amount' => 50000]);

        $out = $this->backfill(['--apply' => true]);

        $this->assertStringContainsString('کنار گذاشته شد', $out);
        $this->assertSame([], $this->rows($user));
        $this->assertSame(0, (int)$user->fresh()->loyalty_points);
        $this->assertSame([], $this->notices());
    }

    public function testSixBackToBackPurchasesEarnTheThirdAndSixthBonus(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeUser();
        $orders = [];
        foreach ([200, 175, 150, 125, 100, 75] as $i => $daysAgo) {
            $orders[] = $this->past($user, $plan, $daysAgo, ['type' => $i ? 2 : 1]);
        }

        $this->backfill(['--apply' => true, '--no-notify' => true]);

        $rows = $this->rows($user);
        $this->assertSame(['streak', 100, $orders[2]->trade_no . ' #3'], $rows[3]);
        $this->assertSame(['streak', 300, $orders[5]->trade_no . ' #6'], $rows[7]);
        $this->assertCount(8, $rows);
        $fresh = $user->fresh();
        $this->assertSame(1000, (int)$fresh->loyalty_points);
        $this->assertSame([6, $orders[5]->id], [(int)$fresh->loyalty_streak, (int)$fresh->loyalty_streak_order]);
    }

    public function testAGapOfMoreThanTwoDaysStartsTheRunAgain(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeUser();
        $orders = [];
        // The 2nd purchase's month ran out about 145 days ago; the 3rd came about ten days later.
        foreach ([200, 175, 135, 110, 85] as $daysAgo) $orders[] = $this->past($user, $plan, $daysAgo);

        $this->backfill(['--apply' => true]);

        $bonus = array_values(array_filter($this->rows($user), fn ($row) => $row[0] === 'streak'));
        $this->assertSame([['streak', 100, $orders[4]->trade_no . ' #3']], $bonus);
        $this->assertSame(3, (int)$user->fresh()->loyalty_streak);
    }

    public function testAQueuedPlanCountsWhenBoughtAndRunsFromItsActivation(): void
    {
        $plan = $this->makePlan(['carry_over_days' => 0]);
        $user = $this->makeUser();
        $first = $this->past($user, $plan, 200, ['type' => 1]);
        $ends = OrderService::periodEnd('month_price', (int)$first->paid_at);
        // Bought while the first month ran, queued, and started when it ran out.
        $queued = $this->past($user, $plan, 190);
        DB::table('v2_reserved_plans')->insert(['user_id' => $user->id, 'order_id' => $queued->id, 'plan_id' => $plan->id,
            'period' => 'month_price', 'status' => 1, 'activated_at' => $ends, 'created_at' => time(), 'updated_at' => time()]);
        // Before the queued month ran out; long after a month counted from its purchase.
        $third = $this->past($user, $plan, (time() - $ends) / self::DAY - 25);

        $this->backfill(['--apply' => true]);

        $bonus = array_values(array_filter($this->rows($user), fn ($row) => $row[0] === 'streak'));
        $this->assertSame([['streak', 100, $third->trade_no . ' #3']], $bonus);
    }

    public function testAPlanQueuedBehindAOneTimePlanWaitsForIt(): void
    {
        $plan = $this->makePlan(['onetime_price' => 300000]);
        $user = $this->makeUser();
        $this->past($user, $plan, 210, ['type' => 1, 'period' => 'onetime_price']);
        // Two months bought while the one-time traffic lasted; each waited its turn.
        $queued = [$this->past($user, $plan, 200), $this->past($user, $plan, 150)];
        foreach ($queued as $i => $order) {
            DB::table('v2_reserved_plans')->insert(['user_id' => $user->id, 'order_id' => $order->id, 'plan_id' => $plan->id,
                'period' => 'month_price', 'status' => 1, 'activated_at' => time() - (100 - 30 * $i) * self::DAY,
                'created_at' => time(), 'updated_at' => time()]);
        }

        $this->backfill(['--apply' => true]);

        $bonus = array_values(array_filter($this->rows($user), fn ($row) => $row[0] === 'streak'));
        $this->assertSame([['streak', 100, $queued[1]->trade_no . ' #3']], $bonus);
    }

    public function testAnOrderPaidWithPointsMarksWhereTheLiveRunStarted(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeUser(['loyalty_streak' => 1]);
        $first = $this->past($user, $plan, 60, ['type' => 1]);
        $second = $this->past($user, $plan, 35);
        // Paid in full with points: worth no points and no row, but counted by the live run.
        $live = $this->past($user, $plan, 10, ['total_amount' => 0, 'loyalty_points' => 2500, 'loyalty_amount' => 100000]);
        DB::table('v2_user')->where('id', $user->id)->update(['loyalty_streak_order' => $live->id]);

        $this->backfill(['--apply' => true]);

        $this->assertSame([['history', 100, $first->id], ['history', 100, $second->id]], $this->rows($user));
        $this->assertSame([1, $live->id], [(int)$user->fresh()->loyalty_streak, (int)$user->fresh()->loyalty_streak_order]);
    }

    public function testAnEarlyRenewalAddsItsMonthWhereThePlanCarriesDaysOver(): void
    {
        $carry = $this->makePlan(['carry_over_days' => 1]);
        $fresh = $this->makePlan(['carry_over_days' => 0]);
        $thirds = [];
        foreach ([$carry, $fresh] as $plan) {
            $user = $this->makeUser();
            $this->past($user, $plan, 200, ['type' => 1]);
            // Renewed the next day: two months back to back, or one month from that day.
            $this->past($user, $plan, 199);
            $thirds[] = [$user, $this->past($user, $plan, 150)];
        }

        $this->backfill(['--apply' => true]);

        [[$carried, $third], [$restarted]] = $thirds;
        $this->assertSame(['streak', 100, $third->trade_no . ' #3'], array_slice($this->rows($carried), -1)[0]);
        $this->assertSame(0, LoyaltyLog::where('user_id', $restarted->id)->where('type', 'streak')->count());
        $this->assertSame(1, (int)$restarted->fresh()->loyalty_streak);
    }

    public function testATailoredPackageCountsForItsOwnDays(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeUser();
        $this->past($user, $plan, 200, ['type' => 1, 'period' => 'custom_price', 'total_amount' => 30000,
            'custom_snapshot' => json_encode(['version' => 1, 'volume_gb' => 20, 'duration_days' => 10])]);
        // A day after the ten days ran out: still back to back.
        $this->past($user, $plan, 189, ['type' => 3]);
        $third = $this->past($user, $plan, 165);

        $this->backfill(['--apply' => true]);

        $bonus = array_values(array_filter($this->rows($user), fn ($row) => $row[0] === 'streak'));
        $this->assertSame([['streak', 100, $third->trade_no . ' #3']], $bonus);
        $this->assertSame(30 + 100 + 100 + 100, (int)$user->fresh()->loyalty_points);
    }

    public function testTheLiveRunGoesOnFromTheReplayedOne(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeActiveUser($plan, ['expired_at' => time() + 10 * self::DAY]);
        $this->past($user, $plan, 50, ['type' => 1]);
        $second = $this->past($user, $plan, 25);

        $this->backfill(['--apply' => true]);
        $this->assertSame([2, $second->id], [(int)$user->fresh()->loyalty_streak, (int)$user->fresh()->loyalty_streak_order]);

        $live = $this->makeOrder($user, ['plan_id' => $plan->id, 'type' => 2, 'status' => 1, 'paid_at' => time()]);
        (new OrderService($live))->open();

        $this->assertSame(['streak', 100, $live->trade_no . ' #3'], array_slice($this->rows($user), -1)[0]);
        $this->assertSame(200 + 100 + 100, (int)$user->fresh()->loyalty_points);
    }

    public function testPurchasesTheLiveRunCountedAreNotReplayed(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeUser(['loyalty_points' => 100, 'loyalty_streak' => 1]);
        $first = $this->past($user, $plan, 60, ['type' => 1]);
        $second = $this->past($user, $plan, 35);
        $live = $this->past($user, $plan, 10);
        DB::table('v2_loyalty_log')->insert(['user_id' => $user->id, 'points' => 100, 'balance' => 100, 'type' => 'order',
            'order_id' => $live->id, 'detail' => $live->trade_no, 'created_at' => time()]);
        DB::table('v2_user')->where('id', $user->id)->update(['loyalty_streak_order' => $live->id]);

        $this->backfill(['--apply' => true]);

        $this->assertSame([['order', 100, $live->id], ['history', 100, $first->id], ['history', 100, $second->id]], $this->rows($user));
        $fresh = $user->fresh();
        $this->assertSame([300, 1, $live->id], [(int)$fresh->loyalty_points, (int)$fresh->loyalty_streak, (int)$fresh->loyalty_streak_order]);
    }

    public function testABonusAlreadyGivenIsNotGivenAgain(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeUser();
        $orders = [];
        foreach ([120, 95, 70] as $daysAgo) $orders[] = $this->past($user, $plan, $daysAgo);
        $this->backfill(['--apply' => true]);
        $this->assertSame(400, (int)$user->fresh()->loyalty_points);

        // The run is replayed with a different count next time: the order still has its bonus.
        DB::table('v2_loyalty_log')->where('type', 'streak')->update(['detail' => $orders[2]->trade_no . ' #9']);
        DB::table('v2_user')->where('id', $user->id)->update(['loyalty_streak_order' => 0]);
        $this->backfill(['--apply' => true]);

        $this->assertSame(1, LoyaltyLog::where('user_id', $user->id)->where('type', 'streak')->count());
        $this->assertSame(400, (int)$user->fresh()->loyalty_points);
    }

    public function testEveryAccountIsToldOnceAndNotWithNoNotify(): void
    {
        $plan = $this->makePlan();
        $told = $this->makeUser(['telegram_id' => 7101]);
        $banned = $this->makeUser(['telegram_id' => 7102, 'banned' => 1]);
        $quiet = $this->makeUser();
        foreach ([$told, $banned, $quiet] as $user) $this->past($user, $plan, 100);

        $out = $this->backfill(['--apply' => true]);

        $this->assertSame([7101], array_map(fn ($n) => (int)$n['chat_id'], $this->notices()));
        $this->assertStringContainsString('پیام تلگرام در صف: 1', $out);
        foreach ([$told, $banned, $quiet] as $user) $this->assertSame(100, (int)$user->fresh()->loyalty_points);

        $other = $this->makeUser(['telegram_id' => 7103]);
        $this->past($other, $plan, 100);
        $this->sent = [];
        $this->backfill(['--apply' => true, '--no-notify' => true]);
        $this->assertSame([], $this->notices());
        $this->assertSame(100, (int)$other->fresh()->loyalty_points);
    }

    public function testNoticesAreSpreadOverTime(): void
    {
        Queue::fake();
        $plan = $this->makePlan();
        foreach ([7301, 7302, 7303, 7304, 7305] as $chat) $this->past($this->makeUser(['telegram_id' => $chat]), $plan, 100);

        $this->backfill(['--apply' => true, '--per-second' => 2]);

        $delays = [];
        Queue::assertPushed(SendTelegramJob::class, function (SendTelegramJob $job) use (&$delays) {
            $delays[] = $job->delay;
            return true;
        });
        $this->assertSame([null, null, 1, 1, 2], $delays);
    }

    public function testOneAccountOnly(): void
    {
        $plan = $this->makePlan();
        $one = $this->makeUser();
        $two = $this->makeUser();
        $this->past($one, $plan, 100);
        $this->past($two, $plan, 100);

        $this->backfill(['--apply' => true, '--user' => $one->id]);

        $this->assertSame([100, 0], [(int)$one->fresh()->loyalty_points, (int)$two->fresh()->loyalty_points]);
    }

    public function testApplyWaitsUntilLoyaltyIsSwitchedOn(): void
    {
        config(['v2board.loyalty_enable' => 0]);
        $plan = $this->makePlan();
        $user = $this->makeUser();
        $this->past($user, $plan, 100);

        $this->assertSame(1, Artisan::call('loyalty:backfill', ['--apply' => true]));
        $this->assertStringContainsString('خاموش', Artisan::output());
        $this->assertSame([], $this->rows($user));
        // The report still works, to look before switching it on.
        $this->assertStringContainsString('امتیاز: 100', $this->backfill());
    }

    public function testTheBotNamesAPreviousPurchase(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeActiveUser($plan, ['telegram_id' => 7201]);
        $this->past($user, $plan, 100);
        $this->backfill(['--apply' => true, '--no-notify' => true]);

        $this->sent = [];
        (new TelegramBotService())->handleWebhook(['callback_query' => [
            'id' => 'cb-history', 'data' => 'loyalty_history_1', 'from' => ['id' => 7201],
            'message' => ['chat' => ['id' => 7201, 'type' => 'private'], 'message_id' => 10, 'text' => 'menu'],
        ]]);

        $text = implode("\n", array_column(array_map(fn ($r) => $r->data(), array_filter($this->sent,
            fn ($r) => preg_match('~/(sendMessage|editMessageText)$~', $r->url()))), 'text'));
        $this->assertStringContainsString('+100</b> · خرید قبلی', $text);
    }
}
