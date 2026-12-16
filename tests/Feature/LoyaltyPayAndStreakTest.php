<?php

namespace Tests\Feature;

use App\Http\Requests\Admin\ConfigSave;
use App\Models\LoyaltyLog;
use App\Models\Order;
use App\Models\Plan;
use App\Models\User;
use App\Services\LoyaltyException;
use App\Services\LoyaltyService;
use App\Services\OrderService;
use App\Services\Telegram\TelegramBotService;
use Illuminate\Http\Client\Request as SentRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Tests\Feature\Concerns\PanelFixtures;
use Tests\TestCase;

/**
 * Loyalty points, second part: a bonus for the 3rd and 6th back-to-back
 * purchase, and points paying for all or part of a plan (or a tailored
 * package), from the API and the bot.
 */
class LoyaltyPayAndStreakTest extends TestCase
{
    use PanelFixtures;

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
            'app.key' => 'base64:' . base64_encode(random_bytes(32)),
        ]);
        Http::fake(function (SentRequest $request) {
            $this->sent[] = $request;
            if (str_contains($request->url(), '/getChatMember')) {
                return Http::response(['ok' => true, 'result' => ['status' => 'member']]);
            }
            return Http::response(['ok' => true, 'result' => ['message_id' => 10]]);
        });
    }

    /** A paid order for $user, opened the way OrderHandleJob opens it. */
    private function buy(User $user, Plan $plan, array $attrs = []): Order
    {
        $order = $this->makeOrder($user, array_merge([
            'plan_id' => $plan->id, 'type' => $user->fresh()->plan_id ? 2 : 1, 'period' => 'month_price',
            'total_amount' => 100000, 'status' => 1, 'paid_at' => time(),
        ], $attrs));
        (new OrderService($order))->open();
        return $order->fresh();
    }

    private function auth(User $user): array
    {
        $token = 'loyalty-' . bin2hex(random_bytes(16));
        Cache::put(\App\Services\AuthService::authCacheKey($token), $user->only(['id', 'email', 'is_admin', 'is_staff']), 3600);
        return ['authorization' => $token];
    }

    private function types(User $user): array
    {
        return LoyaltyLog::where('user_id', $user->id)->orderBy('id')->pluck('type')->all();
    }

    public function testTheThirdAndSixthBackToBackPurchasesEarnABonusThenItStartsOver(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeUser();
        $earned = [];
        for ($i = 1; $i <= 9; $i++) {
            $before = (int)$user->fresh()->loyalty_points;
            $this->buy($user, $plan);
            $earned[$i] = (int)$user->fresh()->loyalty_points - $before;
        }
        // 100 points for each 100,000 toman purchase, +100 on the 3rd and 9th, +300 on the 6th.
        $this->assertSame([1 => 100, 100, 200, 100, 100, 400, 100, 100, 200], $earned);
        $this->assertSame(9, (int)$user->fresh()->loyalty_streak);
        $this->assertSame(3, LoyaltyLog::where('user_id', $user->id)->where('type', 'streak')->count());
        $this->assertSame(['count' => 9, 'remaining' => 3, 'next_bonus' => 300, 'gap_days' => 2],
            LoyaltyService::streakStatus($user->fresh()));
    }

    public function testAGapOfMoreThanTwoDaysStartsTheRunOver(): void
    {
        $plan = $this->makePlan();
        // Ran out three days ago, two purchases into a run: this one is a new 1st.
        $late = $this->makeActiveUser($plan, ['expired_at' => time() - 3 * 86400, 'loyalty_streak' => 2]);
        $this->buy($late, $plan);
        $this->assertSame(1, (int)$late->fresh()->loyalty_streak);
        $this->assertNotContains('streak', $this->types($late));
        $this->assertSame(0, LoyaltyService::streakStatus($this->makeActiveUser($plan, ['expired_at' => time() - 3 * 86400, 'loyalty_streak' => 5]))['count']);

        // Ran out a day ago: still the same run, and this is its 3rd purchase.
        $onTime = $this->makeActiveUser($plan, ['expired_at' => time() - 86400, 'loyalty_streak' => 2]);
        $this->buy($onTime, $plan);
        $this->assertSame(3, (int)$onTime->fresh()->loyalty_streak);
        $this->assertSame(200, (int)$onTime->fresh()->loyalty_points);

        // What counts is when the order was placed, not when a receipt was approved.
        $approvedLate = $this->makeActiveUser($plan, ['expired_at' => time() - 5 * 86400, 'loyalty_streak' => 1]);
        $this->buy($approvedLate, $plan, ['created_at' => time() - 4 * 86400]);
        $this->assertSame(2, (int)$approvedLate->fresh()->loyalty_streak);

        // A first purchase ever starts a run.
        $new = $this->makeUser();
        $this->buy($new, $plan);
        $this->assertSame(1, (int)$new->fresh()->loyalty_streak);
    }

    public function testOnlyPaidPlanPurchasesCountAndNoneCountsTwice(): void
    {
        $plan = $this->makePlan(['reset_price' => 20000]);
        $user = $this->makeActiveUser($plan, ['loyalty_streak' => 2]);
        $this->buy($user, $plan, ['period' => 'deposit', 'type' => 9, 'plan_id' => 0, 'total_amount' => 300000]);
        $this->buy($user, $plan, ['period' => 'reset_price', 'type' => 4, 'total_amount' => 20000]);
        $this->buy($user, $plan, ['total_amount' => 0, 'discount_amount' => 100000]); // a 100% code
        $this->assertSame(2, (int)$user->fresh()->loyalty_streak, 'top-ups, traffic resets and free orders are not purchases in a run');

        $order = $this->buy($user, $plan);
        $this->assertSame(3, (int)$user->fresh()->loyalty_streak);
        $prior = ['plan_id' => $plan->id, 'expired_at' => time() + 86400];
        $this->assertSame(0, LoyaltyService::awardForOrder($order->id, $prior), 'a replayed opening changes nothing');
        $this->assertSame(3, (int)$user->fresh()->loyalty_streak);
        $this->assertSame(1, LoyaltyLog::where('user_id', $user->id)->where('type', 'streak')->count());

        // Paying with points is still a purchase in the run.
        $this->buy($user, $plan, ['total_amount' => 0, 'loyalty_points' => 2500, 'loyalty_amount' => 100000]);
        $this->assertSame(4, (int)$user->fresh()->loyalty_streak);
    }

    public function testPointsPayAllOrPartAndComeBackOnCancel(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeActiveUser($plan, ['loyalty_points' => 5000]);

        // 45,500 toman at 40 a point: 1,138 points pay all of it (rounded up).
        $small = $this->makeOrder($user, ['plan_id' => $plan->id, 'total_amount' => 45500]);
        $paid = LoyaltyService::payOrder($user->id, $small->trade_no);
        $this->assertSame([0, 1138, 45500], [(int)$paid->total_amount, (int)$paid->loyalty_points, (int)$paid->loyalty_amount]);
        $this->assertSame(5000 - 1138, (int)$user->fresh()->loyalty_points);
        $again = LoyaltyService::payOrder($user->id, $small->trade_no);
        $this->assertSame(1138, (int)$again->loyalty_points, 'a second tap changes nothing');
        $this->assertSame(5000 - 1138, (int)$user->fresh()->loyalty_points);

        // Taken off again before paying: everything back as it was.
        LoyaltyService::unpayOrder($user->id, $small->trade_no);
        $this->assertSame([45500, 0, 0], [(int)$small->fresh()->total_amount, (int)$small->fresh()->loyalty_points, (int)$small->fresh()->loyalty_amount]);
        $this->assertSame(5000, (int)$user->fresh()->loyalty_points);
        (new OrderService($small->fresh()))->cancel();

        // Not enough for all of it: every point goes and the rest is paid at the gateway.
        DB::table('v2_user')->where('id', $user->id)->update(['loyalty_points' => 1000]);
        $big = $this->makeOrder($user, ['plan_id' => $plan->id, 'total_amount' => 150000]);
        $part = LoyaltyService::payOrder($user->id, $big->trade_no);
        $this->assertSame([110000, 1000, 40000], [(int)$part->total_amount, (int)$part->loyalty_points, (int)$part->loyalty_amount]);
        $this->assertSame(0, (int)$user->fresh()->loyalty_points);

        // Cancelled: the points come back, and a late payment goes to the wallet.
        $this->assertTrue((new OrderService($big->fresh()))->cancel());
        $this->assertSame(1000, (int)$user->fresh()->loyalty_points);
        $this->assertTrue((new OrderService($big->fresh()))->paid('late-callback'));
        $this->assertSame(4, (int)$big->fresh()->status);
        $this->assertSame(110000, (int)$user->fresh()->balance);
        $this->assertSame(['pay', 'unpay', 'pay', 'refund'], $this->types($user));
    }

    public function testAFullyCoveredOrderIsCheckedOutFreeAndEarnsOnlyForMoney(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeActiveUser($plan, ['loyalty_points' => 3000]);
        $order = $this->makeOrder($user, ['plan_id' => $plan->id, 'type' => 2, 'total_amount' => 100000, 'balance_amount' => 50000]);

        $this->postJson('/api/v1/user/loyalty/pay', ['trade_no' => $order->trade_no], $this->auth($user))->assertOk()
            ->assertJsonPath('data.total_amount', 0)->assertJsonPath('data.loyalty_points', 2500)
            ->assertJsonPath('data.loyalty_amount', 100000)->assertJsonPath('data.points', 500);
        $this->postJson('/api/v1/user/order/checkout', ['trade_no' => $order->trade_no], $this->auth($user))
            ->assertOk()->assertJsonPath('type', -1);

        $this->assertSame(3, (int)$order->fresh()->status);
        // The wallet's 50,000 earns 50 points; what points paid earns nothing.
        $this->assertSame(550, (int)$user->fresh()->loyalty_points);
        $this->assertSame(1, (int)$user->fresh()->loyalty_streak);
    }

    public function testWhenPointsCannotPay(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeActiveUser($plan, ['loyalty_points' => 5000]);
        $refused = function (array $attrs, string $message, ?User $who = null) use ($plan, $user) {
            $who = $who ?? $user;
            $order = $this->makeOrder($who, array_merge(['plan_id' => $plan->id, 'total_amount' => 100000], $attrs));
            try {
                LoyaltyService::payOrder($who->id, $order->trade_no);
                $this->fail('paid: ' . $message);
            } catch (LoyaltyException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
            $this->assertSame(0, (int)$order->fresh()->loyalty_points);
            DB::table('v2_order')->where('id', $order->id)->update(['status' => 2]);
        };
        $refused(['period' => 'deposit', 'type' => 9, 'plan_id' => 0], 'شارژ کیف پول');
        $refused(['is_gift' => 1], 'هدیه');
        $refused(['period' => 'product', 'plan_id' => 0, 'product_id' => 7], 'با امتیاز پرداخت نمی‌شود');
        $refused(['payment_id' => 3], 'پرداخت این سفارش شروع شده');
        $refused(['status' => 1], 'در انتظار پرداخت نیست');
        $refused(['total_amount' => 0, 'balance_amount' => 100000], 'مبلغی برای پرداخت');
        $refused([], 'کارمند', $this->makeActiveUser($plan, ['loyalty_points' => 5000, 'is_staff' => 1]));
        $refused([], 'امتیازی برای پرداخت ندارید', $this->makeActiveUser($plan, ['loyalty_points' => -20]));

        // A card-to-card request already asks for the current amount.
        $card = $this->makeOrder($user, ['plan_id' => $plan->id, 'total_amount' => 100000]);
        DB::table('v2_card_payments')->insert(['order_id' => $card->id, 'user_id' => $user->id, 'trade_no' => $card->trade_no,
            'expected_amount' => 100000, 'card_number' => '6037990000000000', 'card_holder' => 'x', 'amount_fingerprint' => 'f',
            'created_at' => time(), 'expires_at' => time() + 900, 'updated_at' => time()]);
        $this->expectException(LoyaltyException::class);
        try {
            LoyaltyService::payOrder($user->id, $card->trade_no);
        } finally {
            $this->assertSame(5000, (int)$user->fresh()->loyalty_points);
        }
    }

    public function testTheValueSettingTurnsPayingOffAndTheFirstVersionsNameStillCounts(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeActiveUser($plan, ['loyalty_points' => 5000]);
        $order = $this->makeOrder($user, ['plan_id' => $plan->id]);
        config(['v2board.loyalty_point_toman' => 0]);
        $this->postJson('/api/v1/user/loyalty/pay', ['trade_no' => $order->trade_no], $this->auth($user))->assertStatus(422);
        $this->assertFalse($this->getJson('/api/v1/user/loyalty/info', $this->auth($user))->json('data.pay_enabled'));

        config(['v2board.loyalty_point_toman' => null, 'v2board.loyalty_coupon_toman' => 25]);
        $this->assertSame(25, LoyaltyService::pointToman());
        $info = $this->getJson('/api/v1/user/loyalty/info', $this->auth($user))->assertOk()->json('data');
        $this->assertSame(25, $info['point_toman']);
        $this->assertTrue($info['pay_enabled']);
        $this->assertSame(['count' => 0, 'remaining' => 3, 'next_bonus' => 100, 'gap_days' => 2], $info['streak']);
    }

    public function testTheApiOnlyTouchesTheSessionsOwnOrders(): void
    {
        $plan = $this->makePlan();
        $owner = $this->makeActiveUser($plan, ['loyalty_points' => 5000]);
        $other = $this->makeActiveUser($plan, ['loyalty_points' => 5000]);
        $order = $this->makeOrder($owner, ['plan_id' => $plan->id]);
        $this->postJson('/api/v1/user/loyalty/pay', ['trade_no' => $order->trade_no], $this->auth($other))
            ->assertStatus(422)->assertJsonFragment(['message' => 'سفارش یافت نشد.']);
        $this->assertSame([5000, 5000], [(int)$owner->fresh()->loyalty_points, (int)$other->fresh()->loyalty_points]);
        $this->postJson('/api/v1/user/loyalty/pay', ['trade_no' => $order->trade_no], $this->auth($owner))->assertOk();
        $this->postJson('/api/v1/user/loyalty/unpay', ['trade_no' => $order->trade_no], $this->auth($other))->assertStatus(422);
        $this->postJson('/api/v1/user/loyalty/unpay', ['trade_no' => $order->trade_no], $this->auth($owner))
            ->assertOk()->assertJsonPath('data.total_amount', 100000)->assertJsonPath('data.points', 5000);
    }

    public function testTheAdminSettings(): void
    {
        $messages = (new ConfigSave())->messages();
        $check = fn (array $data) => Validator::make($data, array_intersect_key(ConfigSave::RULES, $data), $messages);
        $this->assertFalse($check(['loyalty_point_toman' => 0, 'loyalty_streak3_points' => '100', 'loyalty_streak6_points' => 0])->fails());
        $bad = $check(['loyalty_point_toman' => -1, 'loyalty_streak3_points' => 'x', 'loyalty_streak6_points' => -5]);
        $this->assertStringContainsString('ارزش هر امتیاز', $bad->errors()->first('loyalty_point_toman'));
        $this->assertStringContainsString('سومین خرید', $bad->errors()->first('loyalty_streak3_points'));
        $this->assertStringContainsString('ششمین خرید', $bad->errors()->first('loyalty_streak6_points'));

        $admin = $this->makeUser(['is_admin' => 1]);
        $path = null;
        foreach (app('router')->getRoutes() as $route) {
            if ($route->getActionName() === 'App\\Http\\Controllers\\V1\\Admin\\ConfigController@fetch') $path = '/' . $route->uri();
        }
        $invite = $this->getJson($path, $this->auth($admin))->assertOk()->json('data.invite');
        $this->assertSame([40, 100, 300], [$invite['loyalty_point_toman'], $invite['loyalty_streak3_points'], $invite['loyalty_streak6_points']]);
        $this->assertArrayNotHasKey('loyalty_coupon_toman', $invite);
    }

    private function update(array $update): void
    {
        $this->sent = [];
        (new TelegramBotService())->handleWebhook($update);
    }

    private function tap(User $user, string $data): void
    {
        $this->update(['callback_query' => [
            'id' => 'cb-loyalty', 'data' => $data, 'from' => ['id' => (int)$user->telegram_id],
            'message' => ['chat' => ['id' => (int)$user->telegram_id, 'type' => 'private'], 'message_id' => 10, 'text' => 'menu'],
        ]]);
    }

    private function screen(): array
    {
        $messages = array_values(array_map(fn ($r) => $r->data(), array_filter($this->sent,
            fn ($r) => preg_match('~/(sendMessage|editMessageText)$~', $r->url()))));
        $last = end($messages) ?: [];
        $markup = json_decode($last['reply_markup'] ?? '{}', true);
        return [implode("\n", array_column($messages, 'text')), array_column(array_merge(...($markup['inline_keyboard'] ?? [[]])), 'text', 'callback_data')];
    }

    public function testTheBotPaysPartThenTheRestWithPoints(): void
    {
        $plan = $this->makePlan(['month_price' => 150000]);
        $user = $this->makeActiveUser($plan, ['telegram_id' => 9501, 'loyalty_points' => 1000]);

        $this->tap($user, 'plan_' . $plan->id);
        [$text] = $this->screen();
        $this->assertStringContainsString('قیمت با امتیاز', $text);
        $this->assertStringContainsString('ماهانه: 3,750 امتیاز', $text);

        $this->tap($user, 'buy_' . $plan->id . '_month');
        $order = Order::where('user_id', $user->id)->sole();
        [$text, $buttons] = $this->screen();
        $this->assertStringContainsString('هر امتیاز 40 تومان', $text);
        $this->assertSame('⭐ پرداخت 40,000 تومان با 1,000 امتیاز', $buttons['loyalty_pay_' . $order->trade_no]);
        $this->assertArrayHasKey('coupon_yes_' . $order->trade_no, $buttons);

        $this->tap($user, 'loyalty_pay_' . $order->trade_no);
        [$text, $buttons] = $this->screen();
        $this->assertStringContainsString('پرداخت با امتیاز: 1,000 امتیاز (40,000 تومان)', $text);
        $this->assertStringContainsString('110,000 تومان', $text);
        $this->assertArrayNotHasKey('coupon_yes_' . $order->trade_no, $buttons, 'a code goes on before the points');
        $this->assertArrayHasKey('loyalty_unpay_' . $order->trade_no, $buttons);
        $this->assertSame([110000, 0], [(int)$order->fresh()->total_amount, (int)$user->fresh()->loyalty_points]);

        // Taken back; with more points by now, the whole order is paid.
        DB::table('v2_user')->where('id', $user->id)->update(['loyalty_points' => 3000]);
        $this->tap($user, 'loyalty_unpay_' . $order->trade_no);
        $this->assertSame([150000, 4000], [(int)$order->fresh()->total_amount, (int)$user->fresh()->loyalty_points]);
        [, $buttons] = $this->screen();
        $this->assertSame('⭐ پرداخت کامل با 3,750 امتیاز', $buttons['loyalty_pay_' . $order->trade_no]);
        $this->tap($user, 'loyalty_pay_' . $order->trade_no);
        [$text] = $this->screen();
        $this->assertStringContainsString('سفارش با 3,750 امتیاز پرداخت شد', $text);
        $this->assertSame(3, (int)$order->fresh()->status);
        $this->assertSame(250, (int)$user->fresh()->loyalty_points, 'nothing earned on what points paid');
        // The button on the old screen is spent: the bot says so instead of acting.
        $this->tap($user, 'loyalty_pay_' . $order->trade_no);
        $answers = array_filter($this->sent, fn ($r) => str_ends_with($r->url(), '/answerCallbackQuery'));
        $this->assertStringContainsString('این مرحله تغییر کرده', (string)(end($answers) ?: null)?->data()['text']);

        $this->tap($user, 'nav_loyalty');
        [$text] = $this->screen();
        $this->assertStringContainsString('ارزش هر امتیاز: 40 تومان', $text);
        $this->assertStringContainsString('خرید پشت‌سرهم', $text);
        $this->tap($user, 'loyalty_history_1');
        [$text] = $this->screen();
        $this->assertStringContainsString('پرداخت سفارش', $text);
        $this->assertStringContainsString('برگرداندن امتیاز از سفارش', $text);
    }

    public function testTheBotRefusesACodeOncePointsAreOn(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeActiveUser($plan, ['telegram_id' => 9601, 'loyalty_points' => 1000]);
        $order = $this->makeOrder($user, ['plan_id' => $plan->id, 'total_amount' => 100000, 'source' => 'telegram']);
        LoyaltyService::payOrder($user->id, $order->trade_no);
        $user->update(['bot_step' => 'enter_coupon', 'bot_data' => json_encode(['trade_no' => $order->trade_no])]);
        $this->update(['message' => ['text' => 'ANYCODE', 'message_id' => 6, 'chat' => ['id' => 9601, 'type' => 'private'], 'from' => ['id' => 9601]]]);
        [$text] = $this->screen();
        $this->assertStringContainsString('اول امتیاز را برگردانید', $text);
        $this->assertSame(60000, (int)$order->fresh()->total_amount);
    }
}
