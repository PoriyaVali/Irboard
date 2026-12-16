<?php

namespace Tests\Feature;

use App\Http\Requests\Admin\ConfigSave;
use App\Jobs\SendTelegramJob;
use App\Models\Coupon;
use App\Models\LoyaltyLog;
use App\Models\Order;
use App\Models\User;
use App\Services\CouponService;
use App\Services\LoyaltyException;
use App\Services\LoyaltyService;
use App\Services\OrderService;
use App\Services\Telegram\TelegramBotService;
use Illuminate\Http\Client\Request as SentRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Validator;
use Tests\Feature\Concerns\PanelFixtures;
use Tests\TestCase;

/**
 * Loyalty points: earned from what a paid order took, taken back with what it
 * returned, spent on traffic, days or a personal discount code, from the API,
 * the admin and the bot.
 */
class LoyaltyPointsTest extends TestCase
{
    use PanelFixtures;

    private const GB = 1073741824;
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPanel();
        $this->createInstallTables(['v2_loyalty_log', 'v2_bot_texts', 'v2_log']);
        config([
            'v2board.loyalty_enable' => 1,
            'v2board.loyalty_toman_per_point' => 1000,
            'v2board.loyalty_gb_points' => 100,
            'v2board.loyalty_day_points' => 150,
            'v2board.loyalty_coupon_toman' => 40,
            'v2board.loyalty_daily_limit' => 3,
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

    /** A paid plan order (status 1) for $user, opened the way OrderHandleJob opens it. */
    private function openPaidOrder(User $user, array $attrs = []): Order
    {
        $plan = $this->makePlan(['month_price' => 200000]);
        $order = $this->makeOrder($user, array_merge([
            'plan_id' => $plan->id, 'type' => 1, 'period' => 'month_price',
            'total_amount' => 150000, 'balance_amount' => 50000, 'status' => 1, 'paid_at' => time(),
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

    private function adminPath(string $action): string
    {
        foreach (app('router')->getRoutes() as $route) {
            if ($route->getActionName() === $action) return '/' . $route->uri();
        }
        $this->fail('Missing admin route ' . $action);
    }

    public function testAPaidOrderEarnsWhatItTookOnceAndTheCustomerIsTold(): void
    {
        Queue::fake();
        $user = $this->makeUser(['telegram_id' => 9101]);
        $order = $this->openPaidOrder($user);

        $this->assertSame(3, (int)$order->status);
        $this->assertSame(200, (int)$user->fresh()->loyalty_points, 'gateway 150,000 + wallet 50,000 = 200 points');
        $row = LoyaltyLog::where('user_id', $user->id)->sole();
        $this->assertSame(['order', 200, 200, $order->id], [$row->type, $row->points, $row->balance, $row->order_id]);
        Queue::assertPushed(SendTelegramJob::class, 1);

        // A second worker, a re-run or a repeated job never awards it again.
        $this->assertSame(0, LoyaltyService::awardForOrder($order->id));
        (new OrderService($order))->open();
        $this->assertSame(200, (int)$user->fresh()->loyalty_points);
        $this->assertSame(1, LoyaltyLog::count());
    }

    public function testNothingIsAwardedWhileTheFeatureIsOff(): void
    {
        config(['v2board.loyalty_enable' => 0]);
        $user = $this->makeUser();
        $this->openPaidOrder($user);
        $this->assertSame(0, (int)$user->fresh()->loyalty_points);
        $this->assertSame(0, LoyaltyLog::count());
        $this->expectException(LoyaltyException::class);
        LoyaltyService::redeem($user->id, 'gb', 1);
    }

    public function testATopUpEarnsNothingButSpendingTheWalletDoes(): void
    {
        $user = $this->makeUser();
        $topUp = $this->makeOrder($user, ['type' => 9, 'period' => 'deposit', 'total_amount' => 300000, 'status' => 1]);
        (new OrderService($topUp))->open();
        $this->assertSame(300000, (int)$user->fresh()->balance);
        $this->assertSame(0, (int)$user->fresh()->loyalty_points);

        $this->openPaidOrder($user, ['total_amount' => 0, 'balance_amount' => 200000]);
        $this->assertSame(200, (int)$user->fresh()->loyalty_points);
    }

    public function testARefundToTheWalletTakesItsPointsBackAndBlocksSpending(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeActiveUser($plan, ['loyalty_points' => 50]);
        // A downgrade: the old plan's value paid for the new one and 120,500 went back to the wallet.
        $this->openPaidOrder($user, ['type' => 3, 'total_amount' => 0, 'balance_amount' => 0, 'surplus_amount' => 220500, 'refund_amount' => 120500]);
        $this->assertSame(-70, (int)$user->fresh()->loyalty_points, '50 - floor(120,500 / 1000)');
        $this->assertSame(-120, (int)LoyaltyLog::where('type', 'order')->value('points'));

        try {
            LoyaltyService::redeem($user->id, 'gb', 1);
            $this->fail('negative points must not be spent');
        } catch (LoyaltyException $e) {
            $this->assertStringContainsString('امتیاز کافی نیست', $e->getMessage());
        }
    }

    public function testTrafficAndDaysNeedAnActivePlanAndCostTheirPoints(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeActiveUser($plan, ['loyalty_points' => 2000, 'transfer_enable' => 10 * self::GB]);
        $expires = (int)$user->expired_at;
        DB::table('v2_user_group')->insert(['user_id' => $user->id, 'group_id' => 7, 'is_paid' => 1, 'expired_at' => $expires, 'created_at' => time(), 'updated_at' => time()]);

        $gb = LoyaltyService::redeem($user->id, 'gb', 5);
        $this->assertSame([500, 1500, 15 * self::GB], [$gb['cost'], $gb['balance'], $gb['transfer_enable']]);
        $day = LoyaltyService::redeem($user->id, 'day', 7);
        $this->assertSame($expires + 7 * 86400, $day['expired_at']);
        $this->assertSame(1500 - 1050, (int)$user->fresh()->loyalty_points);
        // A paid add-on rides to the plan's new end, as on a renewal.
        $this->assertSame($expires + 7 * 86400, (int)DB::table('v2_user_group')->where('user_id', $user->id)->value('expired_at'));
        $this->assertSame(['gb', 'day'], LoyaltyLog::orderBy('id')->pluck('type')->all());
        $this->assertSame([-500, -1050], LoyaltyLog::orderBy('id')->pluck('points')->all());

        $expired = $this->makeActiveUser($plan, ['loyalty_points' => 2000, 'expired_at' => time() - 60]);
        $oneTime = $this->makeActiveUser($plan, ['loyalty_points' => 2000, 'expired_at' => null]);
        foreach ([[$expired, 'gb'], [$expired, 'day'], [$oneTime, 'day']] as [$who, $type]) {
            try {
                LoyaltyService::redeem($who->id, $type, 1);
                $this->fail("$type without a usable plan");
            } catch (LoyaltyException $e) {
                $this->assertSame(2000, (int)$who->fresh()->loyalty_points, 'nothing is spent when the reward cannot be given');
            }
        }
        // A volume plan without an end still takes traffic.
        $this->assertSame(1900, LoyaltyService::redeem($oneTime->id, 'gb', 1)['balance']);
    }

    public function testOnlyOfferedPacksAndTheDailyLimit(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeActiveUser($plan, ['loyalty_points' => 10000]);
        foreach ([['gb', 3], ['day', 2], ['coupon', 100], ['wallet', 1]] as [$type, $size]) {
            try {
                LoyaltyService::redeem($user->id, $type, $size);
                $this->fail("$type $size is not a pack");
            } catch (LoyaltyException $e) {
                $this->assertStringContainsString('ارائه نمی‌شود', $e->getMessage());
            }
        }
        config(['v2board.loyalty_gb_points' => 0]);
        $this->assertNull(LoyaltyService::cost('gb', 1));
        $this->assertNotContains('gb', array_column(LoyaltyService::rewards(), 'type'));
        config(['v2board.loyalty_gb_points' => 100]);

        for ($i = 0; $i < 3; $i++) LoyaltyService::redeem($user->id, 'gb', 1);
        try {
            LoyaltyService::redeem($user->id, 'gb', 1);
            $this->fail('the fourth reward in 24 hours');
        } catch (LoyaltyException $e) {
            $this->assertStringContainsString('۲۴ ساعت', $e->getMessage());
        }
        $this->assertSame(9700, (int)$user->fresh()->loyalty_points);
        LoyaltyLog::query()->update(['created_at' => time() - 86401]);
        LoyaltyService::redeem($user->id, 'gb', 1);
        $this->assertSame(9600, (int)$user->fresh()->loyalty_points);
    }

    public function testACouponIsTheOwnersOnlyAndComesBackWhenItsOrderIsCancelled(): void
    {
        $plan = $this->makePlan(['month_price' => 100000]);
        $owner = $this->makeUser(['loyalty_points' => 600, 'balance' => 0]);
        $other = $this->makeUser();
        $result = LoyaltyService::redeem($owner->id, 'coupon', 500);
        $this->assertSame(20000, $result['value']);
        $this->assertMatchesRegularExpression('/^LP[A-Z2-9]{8}$/D', $result['code']);
        $this->assertSame(100, $result['balance']);
        $coupon = Coupon::where('code', $result['code'])->sole();
        $this->assertSame([1, 20000, 1, 1, $owner->id], [(int)$coupon->type, (int)$coupon->value, (int)$coupon->limit_use, (int)$coupon->limit_use_with_user, (int)$coupon->owner_user_id]);
        $this->assertEqualsWithDelta(time() + 30 * 86400, (int)$coupon->ended_at, 5);

        // Someone else cannot use it, on the web or anywhere CouponService checks.
        $this->postJson('/api/v1/user/coupon/check', ['code' => $result['code'], 'plan_id' => $plan->id, 'period' => 'month_price'], $this->auth($other))
            ->assertStatus(500);
        $this->postJson('/api/v1/user/coupon/check', ['code' => $result['code'], 'plan_id' => $plan->id, 'period' => 'month_price'], $this->auth($owner))
            ->assertOk();

        $save = $this->postJson('/api/v1/user/order/save', ['plan_id' => $plan->id, 'period' => 'month_price', 'coupon_code' => $result['code']], $this->auth($owner));
        $save->assertOk();
        $order = Order::where('trade_no', $save->json('data'))->sole();
        $this->assertSame([80000, 20000], [(int)$order->total_amount, (int)$order->discount_amount]);
        $this->assertSame(0, (int)$coupon->fresh()->limit_use);

        // Cancelling hands the code back; it can be used again.
        $this->assertTrue((new OrderService($order))->cancel());
        $this->assertSame(1, (int)$coupon->fresh()->limit_use);
        $check = new CouponService($result['code']);
        $check->setUserId($owner->id);
        $check->check();

        // A late payment of the cancelled order does not spend the code a second time.
        (new OrderService($order->fresh()))->paid('late-callback');
        $this->assertSame(4, (int)$order->fresh()->status);
        $this->assertSame(80000, (int)$owner->fresh()->balance);
        $this->assertSame(1, (int)$coupon->fresh()->limit_use);
    }

    public function testTheCustomerApi(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeActiveUser($plan, ['loyalty_points' => 320]);
        $info = $this->getJson('/api/v1/user/loyalty/info', $this->auth($user))->assertOk()->json('data');
        $this->assertTrue($info['enabled']);
        $this->assertSame(320, $info['points']);
        $this->assertSame(['type' => 'gb', 'size' => 1, 'cost' => 100], $info['rewards'][0]);
        $this->assertSame(['type' => 'coupon', 'size' => 250, 'cost' => 250, 'value' => 10000], $info['rewards'][6]);

        $this->postJson('/api/v1/user/loyalty/redeem', ['type' => 'gb', 'size' => 1], $this->auth($user))
            ->assertOk()->assertJsonPath('data.balance', 220);
        $this->postJson('/api/v1/user/loyalty/redeem', ['type' => 'day', 'size' => 7], $this->auth($user))
            ->assertStatus(422)->assertJsonFragment(['message' => 'امتیاز کافی نیست: این جایزه 1,050 امتیاز می‌خواهد و شما 220 امتیاز دارید.']);
        $this->postJson('/api/v1/user/loyalty/redeem', ['type' => 'balance', 'size' => 1], $this->auth($user))->assertStatus(422);
        // The account is always the session's: a user_id in the request is ignored.
        $other = $this->makeActiveUser($plan, ['loyalty_points' => 1000]);
        $this->postJson('/api/v1/user/loyalty/redeem', ['type' => 'gb', 'size' => 1, 'user_id' => $other->id], $this->auth($user))->assertOk();
        $this->assertSame(1000, (int)$other->fresh()->loyalty_points);

        $history = $this->getJson('/api/v1/user/loyalty/history', $this->auth($user))->assertOk()->json();
        $this->assertSame(2, $history['total']);
        $this->assertSame([-100, -100], array_column($history['data'], 'points'));
        $this->assertSame([120, 220], array_column($history['data'], 'balance'));
    }

    public function testTheAdminSettingsAndCorrections(): void
    {
        $messages = (new ConfigSave())->messages();
        $check = fn (array $data) => Validator::make($data, array_intersect_key(ConfigSave::RULES, $data), $messages);
        $this->assertFalse($check(['loyalty_enable' => 1, 'loyalty_toman_per_point' => '1000', 'loyalty_gb_points' => 0,
            'loyalty_day_points' => '150', 'loyalty_coupon_toman' => 40, 'loyalty_daily_limit' => 0])->fails());
        $bad = $check(['loyalty_toman_per_point' => 0, 'loyalty_gb_points' => -1, 'loyalty_coupon_toman' => 'x', 'loyalty_daily_limit' => 500]);
        $this->assertSame('مبلغ خرید برای هر امتیاز دست‌کم ۱ تومان است', $bad->errors()->first('loyalty_toman_per_point'));
        $this->assertStringContainsString('صفر یعنی خاموش', $bad->errors()->first('loyalty_gb_points'));
        $this->assertStringContainsString('صفر یعنی خاموش', $bad->errors()->first('loyalty_coupon_toman'));
        $this->assertStringContainsString('۰ تا ۱۰۰', $bad->errors()->first('loyalty_daily_limit'));

        $admin = $this->makeUser(['is_admin' => 1]);
        $config = $this->getJson($this->adminPath('App\\Http\\Controllers\\V1\\Admin\\ConfigController@fetch'), $this->auth($admin))->assertOk()->json('data.invite');
        $this->assertSame(1, $config['loyalty_enable']);
        $this->assertSame(1000, $config['loyalty_toman_per_point']);

        $user = $this->makeUser(['loyalty_points' => 10]);
        $adjust = $this->adminPath('App\\Http\\Controllers\\V1\\Admin\\LoyaltyController@adjust');
        $this->postJson($adjust, ['user_id' => $user->id, 'points' => 250, 'note' => 'جبران قطعی'], $this->auth($admin))
            ->assertOk()->assertJsonPath('data.points', 260);
        $this->postJson($adjust, ['user_id' => $user->id, 'points' => 0], $this->auth($admin))->assertStatus(422);
        $this->postJson($adjust, ['user_id' => $user->id, 'points' => 5], $this->auth($user))->assertStatus(403);
        $row = LoyaltyLog::sole();
        $this->assertSame(['admin', 250, 260, 'admin #' . $admin->id . ': جبران قطعی'], [$row->type, $row->points, $row->balance, $row->detail]);
        $fetched = $this->getJson($this->adminPath('App\\Http\\Controllers\\V1\\Admin\\LoyaltyController@fetch') . '?user_id=' . $user->id, $this->auth($admin))->assertOk()->json();
        $this->assertSame([260, 1], [$fetched['points'], $fetched['total']]);
    }

    private function update(User $user, array $update): void
    {
        $this->sent = [];
        (new TelegramBotService())->handleWebhook($update);
    }

    private function tap(User $user, string $data): void
    {
        $this->update($user, ['callback_query' => [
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
        return [implode("\n", array_column($messages, 'text')), array_merge(...($markup['inline_keyboard'] ?? [[]]))];
    }

    public function testTheBotShowsSpendsAndListsPoints(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeActiveUser($plan, ['telegram_id' => 9201, 'loyalty_points' => 1150, 'transfer_enable' => 10 * self::GB]);

        $this->update($user, ['message' => ['text' => '/menu', 'message_id' => 5, 'chat' => ['id' => 9201, 'type' => 'private'], 'from' => ['id' => 9201]]]);
        [, $buttons] = $this->screen();
        $this->assertContains('nav_loyalty', array_column($buttons, 'callback_data'));

        $this->tap($user, 'nav_loyalty');
        [$text, $buttons] = $this->screen();
        $this->assertStringContainsString('1,150 امتیاز', $text);
        $labels = array_column($buttons, 'text', 'callback_data');
        $this->assertSame('＋5 گیگابایت حجم · 500 امتیاز', $labels['loyalty_pick_gb_5']);
        $this->assertSame('🔒 ＋30 روز اشتراک · 4,500 امتیاز', $labels['loyalty_pick_day_30']);
        $this->assertSame('کد تخفیف 10,000 تومان · 250 امتیاز', $labels['loyalty_pick_coupon_250']);

        $this->tap($user, 'loyalty_pick_day_30');
        [$text, $buttons] = $this->screen();
        $this->assertStringContainsString('کافی نیست', $text);
        $this->assertNotContains('loyalty_ok_day_30', array_column($buttons, 'callback_data'));

        $this->tap($user, 'loyalty_pick_gb_5');
        [, $buttons] = $this->screen();
        $this->assertContains('loyalty_ok_gb_5', array_column($buttons, 'callback_data'));
        $this->tap($user, 'loyalty_ok_gb_5');
        [$text] = $this->screen();
        $this->assertStringContainsString('5 گیگابایت به حجم اشتراک شما اضافه شد', $text);
        $this->assertSame(650, (int)$user->fresh()->loyalty_points);
        $this->assertSame(15 * self::GB, (int)$user->fresh()->transfer_enable);

        // A second tap on the same button (enough points left) does not spend again.
        $this->tap($user, 'loyalty_ok_gb_5');
        $this->assertSame(650, (int)$user->fresh()->loyalty_points);
        $this->assertSame(1, LoyaltyLog::count());

        $this->tap($user, 'loyalty_history_1');
        [$text] = $this->screen();
        $this->assertStringContainsString('−500', $text);
        $this->assertStringContainsString('＋5 گیگابایت حجم', $text);
    }

    public function testTheBotHandsOverACouponThatStaysInTheChat(): void
    {
        $user = $this->makeUser(['telegram_id' => 9301, 'loyalty_points' => 300]);
        $this->tap($user, 'nav_loyalty');
        $this->tap($user, 'loyalty_pick_coupon_250');
        $this->tap($user, 'loyalty_ok_coupon_250');
        $code = Coupon::where('owner_user_id', $user->id)->value('code');
        $this->assertNotNull($code);
        [$text] = $this->screen();
        $this->assertStringContainsString("<code>{$code}</code>", $text);
        $this->assertStringContainsString('10,000 تومان', $text);
        $notices = array_filter($this->sent, fn ($r) => str_ends_with($r->url(), '/sendMessage') && str_contains((string)($r->data()['text'] ?? ''), $code));
        $this->assertNotEmpty($notices, 'the code is also sent as its own message');
        $this->assertSame(50, (int)$user->fresh()->loyalty_points);
    }

    public function testTheBotHidesTheButtonWhileOff(): void
    {
        config(['v2board.loyalty_enable' => 0]);
        $user = $this->makeUser(['telegram_id' => 9401]);
        $this->update($user, ['message' => ['text' => '/menu', 'message_id' => 5, 'chat' => ['id' => 9401, 'type' => 'private'], 'from' => ['id' => 9401]]]);
        [, $buttons] = $this->screen();
        $this->assertNotContains('nav_loyalty', array_column($buttons, 'callback_data'));
        $this->tap($user, 'nav_loyalty');
        [$text] = $this->screen();
        $this->assertStringContainsString('فعال نیست', $text);
    }
}
