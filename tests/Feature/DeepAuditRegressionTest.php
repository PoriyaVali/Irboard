<?php

namespace Tests\Feature;

use App\Console\Commands\CheckCommission;
use App\Http\Controllers\V1\Admin\OrderController as AdminOrderController;
use App\Http\Controllers\V1\Admin\UserController as AdminUserController;
use App\Http\Controllers\V1\Staff\ResellerController;
use App\Http\Controllers\V1\User\UserController;
use App\Http\Middleware\Language;
use App\Http\Middleware\UAfilter;
use App\Http\Requests\Admin\OrderFetch;
use App\Http\WebmanRequest;
use App\Jobs\StatServerJob;
use App\Models\CardPayment;
use App\Models\Order;
use App\Models\Plan;
use App\Models\ReservedPlan;
use App\Models\StatServer;
use App\Models\User;
use App\Models\UserGroup;
use App\Plugins\Telegram\Commands\Edit as TelegramEditCommand;
use App\Protocols\Shadowrocket;
use App\Protocols\Singbox\Singbox;
use App\Protocols\Singbox\SingboxOld;
use App\Services\AuthService;
use App\Services\LoyaltyService;
use App\Services\OrderService;
use App\Services\ServerService;
use App\Services\UserService;
use App\Utils\CacheKey;
use App\Utils\Helper;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\Concerns\PanelFixtures;
use Tests\TestCase;

class DeepAuditRegressionTest extends TestCase
{
    use PanelFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPanel();
        $this->createInstallTables([
            'v2_loyalty_log',
            'v2_card_payments',
            'v2_reseller_log',
            'v2_stat_server',
            'v2_mirror_export',
            'v2_log',
            'v2_knowledge',
            'v2_server_group',
        ]);
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS v2_stat_server_uniq ON v2_stat_server (server_id, server_type, record_at)');
        config([
            'v2board.loyalty_enable' => 1,
            'v2board.loyalty_toman_per_point' => 1000,
            'v2board.loyalty_point_toman' => 40,
            'v2board.invite_commission' => 10,
            'v2board.commission_first_time_enable' => 0,
            'v2board.email_verify' => 1,
            'v2board.telegram_bot_token' => 'fake-token',
            'app.key' => 'base64:' . base64_encode(random_bytes(32)),
        ]);
        Http::fake([
            '*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]]),
        ]);
    }

    public function testFreePaidRefusesNonZeroAmountAfterConcurrentUnpay(): void
    {
        $plan = $this->makePlan(['month_price' => 40000]);
        $user = $this->makeUser(['loyalty_points' => 2000]);
        $order = $this->makeOrder($user, [
            'plan_id' => $plan->id,
            'type' => 1,
            'period' => 'month_price',
            'total_amount' => 40000,
            'status' => 0,
        ]);

        // Cover full order with points -> total_amount becomes 0
        $covered = LoyaltyService::payOrder($user->id, $order->trade_no);
        $this->assertSame(0, (int)$covered->total_amount);

        // Simulate concurrent unpay before paid() acquires the order lock
        LoyaltyService::unpayOrder($user->id, $order->trade_no);

        // Free checkout path calls paid(..., requireZeroAmount: true) on stale $covered
        $this->assertFalse((new OrderService($covered))->paid($covered->trade_no, true));
        $this->assertSame(0, (int)$order->fresh()->status);
    }

    public function testLoyaltyPayScalesCommissionAndUnpayRestoresIt(): void
    {
        $inviter = $this->makeUser(['commission_type' => 1, 'commission_rate' => 10]);
        $plan = $this->makePlan(['month_price' => 40000]);
        $buyer = $this->makeUser(['invite_user_id' => $inviter->id, 'loyalty_points' => 2000]);
        $order = $this->makeOrder($buyer, [
            'plan_id' => $plan->id,
            'invite_user_id' => $inviter->id,
            'type' => 1,
            'period' => 'month_price',
            'total_amount' => 40000,
            'commission_balance' => 4000,
            'status' => 0,
        ]);

        LoyaltyService::payOrder($buyer->id, $order->trade_no);
        $this->assertSame(0, (int)$order->fresh()->total_amount);
        $this->assertSame(0, (int)$order->fresh()->commission_balance);

        LoyaltyService::unpayOrder($buyer->id, $order->trade_no);
        $this->assertSame(40000, (int)$order->fresh()->total_amount);
        $this->assertSame(4000, (int)$order->fresh()->commission_balance);
    }

    public function testOrderServiceOpenRefusesNonProcessingStatuses(): void
    {
        $user = $this->makeUser(['balance' => 0]);
        foreach ([0, 2, 4] as $status) {
            $order = $this->makeOrder($user, [
                'type' => 9,
                'period' => 'deposit',
                'total_amount' => 50000,
                'status' => $status,
            ]);
            (new OrderService($order))->open();
            $this->assertSame($status, (int)$order->fresh()->status);
            $this->assertSame(0, (int)$user->fresh()->balance);
        }
    }

    public function testCancelRefusesClaimedCardPaymentAndExpiryJobDoesNotOverwriteClaimed(): void
    {
        $plan = $this->makePlan(['month_price' => 50000]);
        $user = $this->makeUser();
        $order = $this->makeOrder($user, [
            'plan_id' => $plan->id,
            'type' => 1,
            'period' => 'month_price',
            'total_amount' => 50000,
            'status' => 0,
        ]);
        $card = CardPayment::create([
            'user_id' => $user->id,
            'order_id' => $order->id,
            'trade_no' => $order->trade_no,
            'expected_amount' => 50000,
            'card_number' => '6037991122334455',
            'card_holder' => 'Test Holder',
            'amount_fingerprint' => 'fp-1',
            'expires_at' => time() - 60,
            'status' => CardPayment::STATUS_CLAIMED,
        ]);

        // Direct OrderService::cancel() (Telegram or Web) must refuse claimed card payment
        $this->assertFalse((new OrderService($order))->cancel());
        $this->assertSame(0, (int)$order->fresh()->status);

        // ExpirePendingCardPayments must leave claimed untouched and cancel abandoned pending rows on paid orders
        $paidOrder = $this->makeOrder($user, [
            'plan_id' => $plan->id,
            'type' => 1,
            'period' => 'month_price',
            'total_amount' => 50000,
            'status' => 3,
        ]);
        $abandonedCard = CardPayment::create([
            'user_id' => $user->id,
            'order_id' => $paidOrder->id,
            'trade_no' => $paidOrder->trade_no,
            'expected_amount' => 50000,
            'card_number' => '6037991122334455',
            'card_holder' => 'Test Holder',
            'amount_fingerprint' => 'fp-2',
            'expires_at' => time() - 60,
            'status' => CardPayment::STATUS_PENDING,
        ]);

        Artisan::call('card:expire-pending');
        $this->assertSame(CardPayment::STATUS_CLAIMED, $card->fresh()->status);
        $this->assertSame(CardPayment::STATUS_CANCELLED, $abandonedCard->fresh()->status);
    }

    public function testRegisterDoesNotActAsEmailOtpOracleForExistingAccount(): void
    {
        $victim = $this->makeUser(['email' => 'victim@example.com']);
        Cache::put(CacheKey::get('EMAIL_VERIFY_CODE', 'victim@example.com'), '654321', 300);

        // Wrong OTP on an existing email must return the exact same "Email already exists" error
        // as the right OTP, never revealing whether the reset OTP matched.
        $wrongResp = $this->postJson('/api/v1/passport/auth/register', [
            'email' => 'victim@example.com',
            'password' => 'Password1234',
            'email_code' => '000000',
        ]);
        $rightResp = $this->postJson('/api/v1/passport/auth/register', [
            'email' => 'victim@example.com',
            'password' => 'Password1234',
            'email_code' => '654321',
        ]);

        $this->assertSame(500, $wrongResp->status());
        $this->assertSame(500, $rightResp->status());
        $this->assertSame($wrongResp->json('message'), $rightResp->json('message'));
        $this->assertSame('654321', Cache::get(CacheKey::get('EMAIL_VERIFY_CODE', 'victim@example.com')));
    }

    public function testResellerCannotTouchAdminOrHiddenPlanAndOnetimeSetsNullExpiry(): void
    {
        $reseller = $this->makeUser(['is_staff' => 1, 'balance' => 500000, 'discount' => 0]);
        $admin = $this->makeUser(['is_admin' => 1, 'invite_user_id' => $reseller->id]);
        $customer = $this->makeUser(['invite_user_id' => $reseller->id]);
        $hiddenPlan = $this->makePlan(['show' => 0, 'month_price' => 50000]);
        $onetimePlan = $this->makePlan(['show' => 1, 'onetime_price' => 100000]);

        $ctrl = new ResellerController();

        // Reseller cannot update an admin even if invite_user_id matches
        $req = Request::create('/update', 'POST', ['user_id' => $admin->id, 'banned' => 1]);
        $req->merge(['user' => ['id' => $reseller->id]]);
        try {
            $ctrl->updateUser($req);
            $this->fail('Reseller should not be able to update an admin');
        } catch (HttpException $e) {
            $this->assertSame(500, $e->getStatusCode());
        }
        $this->assertSame(0, (int)$admin->fresh()->banned);

        // Reseller cannot assign hidden plan
        $reqHidden = Request::create('/assign', 'POST', [
            'user_id' => $customer->id,
            'plan_id' => $hiddenPlan->id,
            'period' => 'month_price',
        ]);
        $reqHidden->merge(['user' => ['id' => $reseller->id]]);
        try {
            $ctrl->assignPlan($reqHidden);
            $this->fail('Reseller should not assign hidden plan');
        } catch (HttpException $e) {
            $this->assertSame(500, $e->getStatusCode());
        }

        // Reseller assigning onetime_price sets expired_at = null (no INT(11) overflow)
        $reqOne = Request::create('/assign', 'POST', [
            'user_id' => $customer->id,
            'plan_id' => $onetimePlan->id,
            'period' => 'onetime_price',
        ]);
        $reqOne->merge(['user' => ['id' => $reseller->id]]);
        $ctrl->assignPlan($reqOne);
        $this->assertNull($customer->fresh()->expired_at);
        $this->assertSame($onetimePlan->id, (int)$customer->fresh()->plan_id);
    }

    public function testAdminAllDelRequiresFilterAndOrderEmailFilterUsesLike(): void
    {
        $admin = $this->makeUser(['is_admin' => 1, 'email' => 'admin@example.com']);
        $alice = $this->makeUser(['email' => 'alice.smith@example.com']);
        $bob = $this->makeUser(['email' => 'bob@example.com']);
        $this->makeOrder($alice, ['type' => 1, 'period' => 'month_price', 'total_amount' => 10000]);
        $this->makeOrder($bob, ['type' => 1, 'period' => 'month_price', 'total_amount' => 20000]);

        $userCtrl = new AdminUserController();
        try {
            $userCtrl->allDel(Request::create('/allDel', 'POST', []));
            $this->fail('allDel without filter must be rejected');
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }
        $this->assertNotNull($admin->fresh());

        $orderCtrl = new AdminOrderController();
        $reqMatch = OrderFetch::create('/fetch', 'GET', [
            'filter' => [['key' => 'email', 'condition' => '=', 'value' => 'alice']],
        ]);
        $respMatch = $orderCtrl->fetch($reqMatch)->getOriginalContent();
        $this->assertSame(1, (int)$respMatch['total']);
        $this->assertSame($alice->id, (int)$respMatch['data'][0]->user_id);

        $reqMiss = OrderFetch::create('/fetch', 'GET', [
            'filter' => [['key' => 'email', 'condition' => '=', 'value' => 'nobody_here']],
        ]);
        $respMiss = $orderCtrl->fetch($reqMiss)->getOriginalContent();
        $this->assertSame(0, (int)$respMiss['total']);
    }

    public function testGetReservedPlansMapsStandardPeriodsToMonths(): void
    {
        $plan = $this->makePlan(['month_price' => 50000, 'quarter_price' => 140000]);
        $user = $this->makeUser();
        $order = $this->makeOrder($user, ['plan_id' => $plan->id, 'period' => 'quarter_price', 'status' => 3]);
        ReservedPlan::create([
            'user_id' => $user->id,
            'order_id' => $order->id,
            'plan_id' => $plan->id,
            'period' => 'quarter_price',
            'status' => 0,
            'created_at' => time(),
            'updated_at' => time(),
        ]);

        $req = Request::create('/reserved', 'GET');
        $req->merge(['user' => ['id' => $user->id]]);
        $res = (new UserController())->getReservedPlans($req)->getOriginalContent();
        $this->assertSame(3, $res['data'][0]['months']);
    }

    public function testMirrorBuildSingleUserDoesNotPruneOtherUsers(): void
    {
        $plan = $this->makePlan();
        $u1 = $this->makeUser(['plan_id' => $plan->id, 'group_id' => $plan->group_id, 'expired_at' => time() + 86400]);
        $u2 = $this->makeUser(['plan_id' => $plan->id, 'group_id' => $plan->group_id, 'expired_at' => time() + 86400]);

        DB::table('v2_mirror_export')->insert([
            'user_id' => $u1->id,
            'payload' => '{"keep":true}',
            'payload_hash' => hash('sha256', '{"keep":true}'),
            'built_at' => time(),
        ]);

        Artisan::call('mirror:build', ['--user' => $u2->id]);

        $this->assertTrue(DB::table('v2_mirror_export')->where('user_id', $u1->id)->exists());
        $this->assertTrue(DB::table('v2_mirror_export')->where('user_id', $u2->id)->exists());
    }

    public function testTelegramEditUnknownFilterMutatesZeroUsersAndEmailTargetsSingleUserWithTomanUnits(): void
    {
        $admin = $this->makeUser(['is_admin' => 1, 'telegram_id' => 90001]);
        $u1 = $this->makeUser(['email' => 'target@example.com', 'balance' => 10000]);
        $u2 = $this->makeUser(['email' => 'other@example.com', 'balance' => 10000]);

        $cmd = new TelegramEditCommand();

        // Unknown filter typo must NOT touch any user
        $msgBad = (object)['chat_id' => 90001, 'is_private' => true, 'args' => ['balance', '5000', 'actve']];
        $cmd->handle($msgBad);
        $this->assertSame(10000, (int)$u1->fresh()->balance);
        $this->assertSame(10000, (int)$u2->fresh()->balance);

        // Email filter targets ONLY that user and adds exact Tomans (not 100x)
        $msgEmail = (object)['chat_id' => 90001, 'is_private' => true, 'args' => ['balance', '5000', 'target@example.com']];
        $cmd->handle($msgEmail);
        $this->assertSame(15000, (int)$u1->fresh()->balance);
        $this->assertSame(10000, (int)$u2->fresh()->balance);
    }

    public function testCheckCommissionExcludesRefundedToWalletStatus4Orders(): void
    {
        $inviter = $this->makeUser();
        $buyer = $this->makeUser(['invite_user_id' => $inviter->id]);
        $oldTs = time() - 5 * 86400;

        $refunded = $this->makeOrder($buyer, [
            'invite_user_id' => $inviter->id,
            'commission_balance' => 5000,
            'commission_status' => 0,
            'status' => 4,
            'updated_at' => $oldTs,
        ]);
        $offset = $this->makeOrder($buyer, [
            'invite_user_id' => $inviter->id,
            'commission_balance' => 5000,
            'commission_status' => 0,
            'status' => 4,
            'updated_at' => $oldTs,
        ]);
        // A completed plan-change order that offset $offset
        $this->makeOrder($buyer, [
            'status' => 3,
            'surplus_order_ids' => json_encode([$offset->id]),
            'updated_at' => $oldTs,
        ]);

        (new CheckCommission())->autoCheck();

        $this->assertSame(0, (int)$refunded->fresh()->commission_status);
        $this->assertSame(1, (int)$offset->fresh()->commission_status);
    }

    public function testStatServerJobUpsertAccumulatesWithoutDuplicateKeyError(): void
    {
        $job1 = new StatServerJob([1 => [100, 200]], ['id' => 7], 'vless', 'd');
        $job2 = new StatServerJob([1 => [300, 400]], ['id' => 7], 'vless', 'd');
        $job1->handle();
        $job2->handle();

        $row = StatServer::where('server_id', 7)->where('server_type', 'vless')->first();
        $this->assertNotNull($row);
        $this->assertSame(400, (int)$row->u);
        $this->assertSame(600, (int)$row->d);
    }

    public function testDeletedPlanDoesNotCrashUserServiceResetMethods(): void
    {
        $user = $this->makeUser(['plan_id' => 999999, 'expired_at' => time() + 86400]);
        $svc = new UserService();
        $this->assertNull($svc->getResetDay($user));
        $this->assertNull($svc->getResetPeriod($user));
    }

    public function testProtocolAndMiddlewareFixes(): void
    {
        // 1. default.hiddify.json must not have a cyclic outbound reference
        $hiddify = json_decode(file_get_contents(base_path('resources/rules/default.hiddify.json')), true);
        $urltest = collect($hiddify['outbounds'])->firstWhere('type', 'urltest');
        $this->assertSame([], $urltest['outbounds']);

        // 2. SingboxOld plain TCP VMess omits empty transport array
        $vmess = [
            'type' => 'vmess', 'name' => 'v1', 'host' => '1.2.3.4', 'port' => 443,
            'tls' => 0, 'network' => 'tcp', 'networkSettings' => [],
        ];
        $oldOut = (new SingboxOld(['uuid' => 'u-1', 'u' => 0, 'd' => 0, 'transfer_enable' => 1073741824, 'expired_at' => null], [$vmess]))->handle();
        $oldJson = json_decode($oldOut->getContent(), true);
        $v1Out = collect($oldJson['outbounds'])->firstWhere('tag', 'v1');
        $this->assertArrayNotHasKey('transport', $v1Out);

        // 3. Singbox handles REALITY without short_id and comma-separated Hysteria ports
        $vlessReality = [
            'type' => 'vless', 'name' => 'r1', 'host' => '1.2.3.4', 'port' => 443,
            'tls' => 2, 'tls_settings' => ['public_key' => 'pk', 'server_name' => 'sni.example'],
            'network' => 'tcp', 'network_settings' => ['header' => ['type' => 'none', 'request' => ['headers' => ['Host' => 'stale']]]],
        ];
        $hy = [
            'type' => 'hysteria', 'name' => 'h1', 'host' => '1.2.3.4', 'port' => '443,8443',
            'version' => 2, 'insecure' => 0, 'server_name' => 'sni.example', 'up_mbps' => 100, 'down_mbps' => 100,
        ];
        $sbUser = $this->makeUser(['uuid' => 'u-1', 'speed_limit' => null]);
        $sbOut = (new Singbox($sbUser, [$vlessReality, $hy]))->handle();
        $sbJson = json_decode($sbOut->getContent(), true);
        $r1 = collect($sbJson['outbounds'])->firstWhere('tag', 'r1');
        $this->assertSame('', $r1['tls']['reality']['short_id']);
        $this->assertArrayNotHasKey('transport', $r1);
        $h1 = collect($sbJson['outbounds'])->firstWhere('tag', 'h1');
        $this->assertSame(['443:443', '8443:8443'], $h1['server_ports']);

        // 4. Helper::buildHysteriaUri fixes obfsParam= and mport fallback
        $hyUri = Helper::buildHysteriaUri('pw', [
            'host' => '1.2.3.4', 'port' => '443,8443', 'name' => 'h1',
            'version' => 1, 'insecure' => 0, 'server_name' => 'sni',
            'up_mbps' => 10, 'down_mbps' => 10, 'obfs' => 'salamander', 'obfs_password' => 'sec',
        ]);
        $this->assertStringContainsString('&obfsParam=sec', $hyUri);
        $this->assertStringContainsString('&mport=443,8443', $hyUri);

        // 5. Shadowrocket handles null expired_at
        $sr = base64_decode((new Shadowrocket(['uuid' => 'u', 'u' => 0, 'd' => 0, 'transfer_enable' => 1073741824, 'expired_at' => null], []))->handle());
        $this->assertStringContainsString('Expires:Never', $sr);

        // 6. UAfilter blocks python-requests at offset 0
        $uaResp = (new UAfilter())->handle(Request::create('/', 'GET', [], [], [], ['HTTP_USER_AGENT' => 'python-requests/2.31.0']), fn () => response('ok', 200));
        $this->assertSame('', $uaResp->getContent());

        // 7. Language middleware resets locale on requests without header
        $lang = new Language();
        $lang->handle(Request::create('/', 'GET', [], [], [], ['HTTP_CONTENT_LANGUAGE' => 'en-US']), fn () => response('ok'));
        $this->assertSame('en-US', App::getLocale());
        $lang->handle(Request::create('/', 'GET'), fn () => response('ok'));
        $this->assertSame(config('app.locale', 'en'), App::getLocale());

        // 8. WebmanRequest tolerates scalar $_POST (e.g. JSON body "abc")
        $prevPost = $_POST;
        $_POST = 'scalar-json-string';
        try {
            $captured = WebmanRequest::capture();
            $this->assertSame([], $captured->request->all());
        } finally {
            $_POST = $prevPost;
        }
    }

    public function testServerServiceGetAvailableUsersUnionMatchesPlanAndActiveGrantsWithoutDuplicates(): void
    {
        $now = time();
        $planUser = $this->makeUser(['group_id' => 10, 'transfer_enable' => 1000, 'expired_at' => $now + 3600, 'banned' => 0]);
        $grantUser = $this->makeUser(['group_id' => 20, 'transfer_enable' => 1000, 'expired_at' => $now + 3600, 'banned' => 0]);
        $bothUser = $this->makeUser(['group_id' => 10, 'transfer_enable' => 1000, 'expired_at' => $now + 3600, 'banned' => 0]);
        $bannedUser = $this->makeUser(['group_id' => 10, 'transfer_enable' => 1000, 'expired_at' => $now + 3600, 'banned' => 1]);

        UserGroup::create(['user_id' => $grantUser->id, 'group_id' => 10, 'is_paid' => 0, 'expired_at' => $now + 3600]);
        UserGroup::create(['user_id' => $bothUser->id, 'group_id' => 10, 'is_paid' => 0, 'expired_at' => $now + 3600]);

        $ids = (new ServerService())->getAvailableUsers([10], true)->pluck('id')->map('intval')->sort()->values()->all();
        $expected = [$planUser->id, $grantUser->id, $bothUser->id];
        sort($expected);

        $this->assertSame($expected, $ids);
        $this->assertNotContains($bannedUser->id, $ids);
    }
}
