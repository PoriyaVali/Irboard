<?php

namespace Tests\Feature;

use App\Models\PaymentTrack;
use App\Payments\ZibalPayment;
use App\Services\PaymentRedirect;
use App\Services\Telegram\TelegramOrderService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Concerns\PanelFixtures;
use Tests\TestCase;

/**
 * From the pay button to the bank page and back: the transit link, how long the
 * panel may wait on Zibal, the payment proxy (Zibal must never see this server
 * while it is on), and the bot.
 */
class GatewayRedirectTest extends TestCase
{
    use PanelFixtures;

    private int $paymentId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPanel();
        config(['app.key' => 'base64:' . base64_encode(str_repeat('g', 32)), 'mirror.sync_secret' => '']);
        $this->paymentId = DB::table('v2_payment')->insertGetId([
            'uuid' => md5('zibal'), 'payment' => 'ZibalPayment', 'name' => 'Zibal',
            'config' => json_encode(['zibal_merchant' => 'merchant-x', 'zibal_callback' => 'https://relay.example/zibal_transit.php']),
            'enable' => 1, 'created_at' => time(), 'updated_at' => time(),
        ]);
    }

    private function settings(array $values): void
    {
        foreach ($values as $key => $value) {
            DB::table('v2_bot_settings')->insert(['key' => $key, 'value' => $value]);
        }
    }

    private function auth($user): array
    {
        $token = 'gateway-test-' . bin2hex(random_bytes(16));
        Cache::put(\App\Services\AuthService::authCacheKey($token), $user->only(['id', 'email', 'is_admin', 'is_staff']), 3600);
        return ['authorization' => $token];
    }

    /** What the transit page reads from its query string, decoded the way PHP fills $_GET. */
    private function transitTarget(string $link): string
    {
        parse_str((string) parse_url($link, PHP_URL_QUERY), $query);
        return (string) base64_decode(strtr($query['url'] ?? '', '-_', '+/'));
    }

    public function testCheckoutSendsTheBankLinkThroughTheTransitPage(): void
    {
        $this->settings(['payment_transit_enable' => '1', 'payment_transit_url' => 'https://relay.example/transit.php/']);
        Http::fake(['gateway.zibal.ir/*' => Http::response(['result' => 100, 'trackId' => 3714502981], 200)]);
        $user = $this->makeUser();
        $order = $this->makeOrder($user);

        $link = $this->withHeaders($this->auth($user))->postJson('/api/v1/user/order/checkout', [
            'trade_no' => $order->trade_no, 'method' => $this->paymentId, 'source' => 'app',
        ])->assertOk()->json('data');

        $this->assertStringStartsWith('https://relay.example/transit.php?url=', $link);
        $this->assertSame('https://gateway.zibal.ir/start/3714502981', $this->transitTarget($link));
        $this->assertSame('app', $order->fresh()->source);
    }

    public function testWithTheTransitPageOffTheBankLinkIsReturnedAsIs(): void
    {
        $this->settings(['payment_transit_enable' => '0', 'payment_transit_url' => 'https://relay.example/transit.php']);
        Http::fake(['gateway.zibal.ir/*' => Http::response(['result' => 100, 'trackId' => 42], 200)]);
        $user = $this->makeUser();
        $order = $this->makeOrder($user);

        $this->withHeaders($this->auth($user))->postJson('/api/v1/user/order/checkout', [
            'trade_no' => $order->trade_no, 'method' => $this->paymentId,
        ])->assertOk()->assertJson(['type' => 1, 'data' => 'https://gateway.zibal.ir/start/42']);
    }

    public function testAPlusInTheEncodedLinkSurvivesTheQueryStringAndAnExistingQueryIsKept(): void
    {
        $this->settings(['payment_transit_enable' => '1', 'payment_transit_url' => 'https://relay.example/t.php?lang=fa']);
        // Bytes whose base64 contains "+" and "/": a bare "+" reached the page as a space.
        $gateway = 'https://pay.zarinpal.com/pg/StartPay/A>?~>';
        $this->assertStringContainsString('+', base64_encode($gateway));

        $link = PaymentRedirect::forGateway($gateway);

        $this->assertStringStartsWith('https://relay.example/t.php?lang=fa&url=', $link);
        $this->assertSame($gateway, $this->transitTarget($link));
    }

    private function proxyOn(string $secret = 'proxy-secret'): void
    {
        $this->settings(['payment_proxy_enable' => '1', 'payment_proxy_url' => 'https://proxy.example/payment_proxy.php',
            'payment_proxy_secret' => $secret]);
    }

    private function payOnce()
    {
        $user = $this->makeUser();
        $order = $this->makeOrder($user);
        return (new ZibalPayment(['zibal_merchant' => 'merchant-x', 'zibal_callback' => 'https://relay.example/z']))
            ->pay(['trade_no' => $order->trade_no, 'id' => $order->id, 'total_amount' => 100000, 'user_id' => $user->id]);
    }

    /** Hosts contacted, in order, while $answer decides what each request gets. */
    private function fakeHosts(callable $answer): \ArrayObject
    {
        $seen = new \ArrayObject();
        Http::fake(function ($request, $options) use ($seen, $answer) {
            $seen[] = ['host' => parse_url($request->url(), PHP_URL_HOST), 'body' => $request->data(),
                'timeout' => $options['timeout'] ?? null, 'connect' => $options['connect_timeout'] ?? null,
                'url' => $request->url(), 'curl' => $options['curl'] ?? [], 'verify' => $options['verify'] ?? true];
            return $answer($request, count($seen));
        });
        return $seen;
    }

    public function testWithTheProxyOnTheRequestGoesThroughItAndZibalsAnswerIsUsed(): void
    {
        $this->proxyOn();
        $seen = $this->fakeHosts(fn () => Http::response(['result' => 100, 'trackId' => 77], 200));

        $result = $this->payOnce();

        $this->assertSame('https://gateway.zibal.ir/start/77', $result['data']);
        $this->assertSame(['proxy.example'], array_column($seen->getArrayCopy(), 'host'));
        $this->assertSame('zibal_request', $seen[0]['body']['_action']);
        $this->assertSame('proxy-secret', $seen[0]['body']['_secret']);
        $this->assertSame('merchant-x', $seen[0]['body']['merchant']);
        $this->assertSame(3, $seen[0]['connect']);
        $this->assertLessThanOrEqual(9, $seen[0]['timeout']);
    }

    public function testWithTheProxyDownZibalIsNeverContactedDirectly(): void
    {
        $this->proxyOn();
        $seen = $this->fakeHosts(function ($request) {
            if (str_contains($request->url(), 'proxy.example')) {
                throw new ConnectionException('proxy down');
            }
            return Http::response(['result' => 100, 'trackId' => 1], 200);
        });

        // Zibal would have seen this server's address; the payment fails instead.
        $this->assertFalse($this->payOnce());
        $hosts = array_column($seen->getArrayCopy(), 'host');
        $this->assertGreaterThanOrEqual(2, count($hosts));
        $this->assertSame(['proxy.example'], array_values(array_unique($hosts)));
    }

    public function testAProxyThatFailsOnceIsTriedAgainBeforeGivingUp(): void
    {
        $this->proxyOn();
        $seen = $this->fakeHosts(fn ($request, $n) => $n === 1
            ? Http::response(['error' => 'Gateway error'], 502)
            : Http::response(['result' => 100, 'trackId' => 79], 200));

        $this->assertSame('https://gateway.zibal.ir/start/79', $this->payOnce()['data']);
        $this->assertSame(['proxy.example', 'proxy.example'], array_column($seen->getArrayCopy(), 'host'));
    }

    public function testAnHtmlErrorPageFromTheProxyIsNotTakenAsZibalsAnswer(): void
    {
        $this->proxyOn();
        $seen = $this->fakeHosts(fn () => Http::response('<html>502 Bad Gateway</html>', 200));

        $this->assertFalse($this->payOnce());
        $this->assertNotContains('gateway.zibal.ir', array_column($seen->getArrayCopy(), 'host'));
    }

    public function testARefusedKeyIsFollowedByTheNextKeyAndNeverByZibal(): void
    {
        $this->proxyOn('wrong-secret');
        $seen = $this->fakeHosts(fn () => Http::response(['error' => 'Forbidden'], 403));

        $this->assertFalse($this->payOnce());
        $this->assertSame(['proxy.example', 'proxy.example'], array_column($seen->getArrayCopy(), 'host'));
        // The typed key, then the key drmobjay accepted before keys were derived.
        $this->assertSame(['wrong-secret', 'DrMobj_Proxy_Secret_2026_XyZ'],
            array_map(fn ($r) => $r['body']['_secret'], $seen->getArrayCopy()));
    }

    public function testWithNothingTypedTheKeyAndTheTunnelAreWorkedOutWithoutTheAdmin(): void
    {
        config(['mirror.sync_secret' => 'shared-mirror-secret']);
        $this->settings(['payment_proxy_enable' => '1']);
        $seen = $this->fakeHosts(fn () => Http::response(['result' => 100, 'trackId' => 82], 200));

        $this->assertSame('https://gateway.zibal.ir/start/82', $this->payOnce()['data']);
        // The drmobjay setup's tunnel, checked as the callback's site.
        $this->assertSame('https://relay.example:19443/payment_proxy.php', $seen[0]['url']);
        // Derived on both servers from the mirror secret they already share.
        $this->assertSame(hash_hmac('sha256', 'drmobjay-payment-proxy-v1', 'shared-mirror-secret'), $seen[0]['body']['_secret']);
    }

    public function testATunnelThatIsDownFallsBackToThePublicAddressNotToZibal(): void
    {
        $this->settings(['payment_proxy_enable' => '1', 'payment_proxy_url' => 'https://127.0.0.1:19443/payment_proxy.php']);
        $seen = $this->fakeHosts(function ($request, $n) {
            if ($n === 1) {
                throw new ConnectionException('tunnel down');
            }
            return Http::response(['result' => 100, 'trackId' => 83], 200);
        });

        $this->assertSame('https://gateway.zibal.ir/start/83', $this->payOnce()['data']);
        $this->assertSame(['https://relay.example:19443/payment_proxy.php', 'https://relay.example/payment_proxy.php'],
            array_column($seen->getArrayCopy(), 'url'));
    }

    public function testTheKeyThatWasAcceptedIsOfferedFirstNextTime(): void
    {
        config(['mirror.sync_secret' => 'not-yet-on-the-relay']);
        $this->settings(['payment_proxy_enable' => '1']);
        $seen = $this->fakeHosts(fn ($request) => $request->data()['_secret'] === 'DrMobj_Proxy_Secret_2026_XyZ'
            ? Http::response(['result' => 100, 'trackId' => 84], 200)
            : Http::response(['error' => 'Forbidden'], 403));

        $this->payOnce();
        $this->payOnce();

        $offered = array_map(fn ($r) => $r['body']['_secret'], $seen->getArrayCopy());
        $this->assertCount(3, $offered, 'second payment: one request, with the key that worked');
        $this->assertSame('DrMobj_Proxy_Secret_2026_XyZ', $offered[2]);
    }

    public function testTheTunnelUrlIsReachedOnLoopbackButItsCertificateIsCheckedAsTheSite(): void
    {
        // The documented setting: the reverse SSH forward to the Iran server's port 443.
        $this->settings(['payment_proxy_enable' => '1', 'payment_proxy_secret' => 'proxy-secret',
            'payment_proxy_url' => 'https://127.0.0.1:19443/payment_proxy.php']);
        $seen = $this->fakeHosts(fn () => Http::response(['result' => 100, 'trackId' => 80], 200));

        // The callback (https://relay.example/z) names the site that serves the proxy.
        $this->assertSame('https://gateway.zibal.ir/start/80', $this->payOnce()['data']);
        $this->assertSame('https://relay.example:19443/payment_proxy.php', $seen[0]['url']);
        $this->assertSame(['relay.example:19443:127.0.0.1'], $seen[0]['curl'][CURLOPT_RESOLVE]);
        $this->assertNotFalse($seen[0]['verify']);
    }

    public function testAProxyOnARealHostnameIsCalledAsWritten(): void
    {
        $this->proxyOn();
        $seen = $this->fakeHosts(fn () => Http::response(['result' => 100, 'trackId' => 81], 200));

        $this->payOnce();

        $this->assertSame('https://proxy.example/payment_proxy.php', $seen[0]['url']);
        $this->assertArrayNotHasKey(CURLOPT_RESOLVE, $seen[0]['curl']);
    }

    public function testTheReturnVerifiesThroughTheProxyOnly(): void
    {
        $this->proxyOn();
        $user = $this->makeUser();
        $order = $this->makeOrder($user, ['total_amount' => 50000]);
        PaymentTrack::store('9002', $order->id, $user->id, 50000, 'zibal', $order->trade_no);
        $seen = $this->fakeHosts(fn () => Http::response(['result' => 100, 'amount' => 500000, 'orderId' => $order->trade_no], 200));

        $result = (new ZibalPayment(['zibal_merchant' => 'merchant-x', 'zibal_callback' => 'https://relay.example/z']))
            ->notify(['trackId' => '9002', 'orderId' => $order->trade_no, 'success' => '1']);

        $this->assertSame($order->trade_no, $result['trade_no']);
        $this->assertSame(['proxy.example'], array_column($seen->getArrayCopy(), 'host'));
        $this->assertSame('zibal_verify', $seen[0]['body']['_action']);
    }

    public function testZibalDownTwiceEndsInAFailureNotAHang(): void
    {
        $calls = 0;
        Http::fake(function () use (&$calls) {
            $calls++;
            throw new ConnectionException('zibal down');
        });
        $user = $this->makeUser();
        $order = $this->makeOrder($user);

        $result = (new ZibalPayment(['zibal_merchant' => 'merchant-x', 'zibal_callback' => 'https://relay.example/z']))
            ->pay(['trade_no' => $order->trade_no, 'id' => $order->id, 'total_amount' => 100000, 'user_id' => $user->id]);

        $this->assertFalse($result);
        $this->assertSame(2, $calls);
    }

    public function testTheReturnAcceptsAPaymentVerifiedByAnEarlierAttemptOnlyForThisOrder(): void
    {
        $user = $this->makeUser();
        $order = $this->makeOrder($user, ['total_amount' => 50000]);
        PaymentTrack::store('9001', $order->id, $user->id, 50000, 'zibal', $order->trade_no);
        $zibal = new ZibalPayment(['zibal_merchant' => 'merchant-x', 'zibal_callback' => 'https://relay.example/z']);

        Http::fake(['gateway.zibal.ir/*' => Http::sequence()
            ->push(['result' => 201, 'amount' => 500000], 200)
            ->push(['result' => 201, 'amount' => 500000, 'orderId' => $order->trade_no], 200)]);

        // Without the order named in the answer, "already verified" proves nothing.
        $this->assertFalse($zibal->notify(['trackId' => '9001', 'orderId' => $order->trade_no, 'success' => '1']));

        $result = $zibal->notify(['trackId' => '9001', 'orderId' => $order->trade_no, 'success' => '1']);

        $this->assertSame($order->trade_no, $result['trade_no']);
        $this->assertTrue(PaymentTrack::isUsed('9001'));
    }

    public function testTheBotSaysTheGatewayDidNotAnswerInsteadOfOfferingAnEmptyPayButton(): void
    {
        Http::fake(['gateway.zibal.ir/*' => Http::response(['result' => 102, 'message' => 'merchant not found'], 200)]);
        $user = $this->makeUser(['telegram_id' => 501]);
        $order = $this->makeOrder($user);

        $result = (new TelegramOrderService($user))->getPaymentLink($order->trade_no, $this->paymentId);

        // (The old code read $result['data'] on false: production went on with no link.)
        $this->assertFalse($result['success']);
        $this->assertSame('درگاه پرداخت پاسخ نداد. چند لحظه بعد دوباره تلاش کنید.', $result['message']);
    }

    public function testTheBotPayButtonUsesTheTransitPageToo(): void
    {
        $this->settings(['payment_transit_enable' => '1', 'payment_transit_url' => 'https://relay.example/transit.php']);
        Http::fake(['gateway.zibal.ir/*' => Http::response(['result' => 100, 'trackId' => 555], 200)]);
        $user = $this->makeUser(['telegram_id' => 502]);
        $order = $this->makeOrder($user);

        $result = (new TelegramOrderService($user))->getPaymentLink($order->trade_no, $this->paymentId);

        $this->assertTrue($result['success']);
        $this->assertSame('https://gateway.zibal.ir/start/555', $this->transitTarget($result['data']));
    }
}
