<?php

namespace Tests\Feature;

use App\Jobs\SendTelegramJob;
use App\Services\PaymentProxy;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Concerns\PanelFixtures;
use Tests\TestCase;

/** payment:proxy-check - the admins hear about a broken payment proxy within minutes. */
class PaymentProxyCheckTest extends TestCase
{
    use PanelFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPanel();
        config(['mirror.sync_secret' => 'shared', 'v2board.telegram_bot_enable' => 1, 'v2board.telegram_bot_token' => 'test']);
        DB::table('v2_payment')->insert([
            'uuid' => md5('zibal'), 'payment' => 'ZibalPayment', 'name' => 'Zibal', 'enable' => 1,
            'config' => json_encode(['zibal_merchant' => 'm', 'zibal_callback' => 'https://relay.example/zibal_transit.php']),
            'created_at' => time(), 'updated_at' => time(),
        ]);
        DB::table('v2_bot_settings')->insert(['key' => 'payment_proxy_enable', 'value' => '1']);
        $this->makeUser(['is_admin' => 1, 'telegram_id' => 4242]);
        Queue::fake();
    }

    /** @var callable[] what the tunnel and the public address answer now */
    private array $ways = [];

    /** $tunnel and $public answer the ping on each way in (a callable may throw). */
    private function answers(callable $tunnel, callable $public): void
    {
        // One fake for the whole test (Laravel 8 appends fakes; the first match wins).
        if ($this->ways === []) {
            Http::fake(fn ($request) => ($this->ways[str_contains($request->url(), ':19443') ? 0 : 1])($request));
        }
        $this->ways = [$tunnel, $public];
    }

    private function messages(): array
    {
        $sent = [];
        Queue::assertPushed(SendTelegramJob::class, function ($job) use (&$sent) {
            $sent[] = $job;
            return true;
        });
        return $sent;
    }

    public function testBothWaysWorkingIsOkAndTheFirstCheckStaysQuiet(): void
    {
        $this->answers(fn () => Http::response(['ok' => true, 'gateway' => true]), fn () => Http::response(['ok' => true, 'gateway' => true]));

        $this->artisan('payment:proxy-check')->assertExitCode(0);

        $this->assertSame('ok', Cache::get(PaymentProxy::HEALTH_CACHE)['state']);
        Queue::assertNothingPushed();
    }

    public function testAnOldProxyFileThatAcceptsTheKeyCountsAsWorking(): void
    {
        // Before "ping" existed the proxy checked the key first, then refused the action.
        $this->answers(fn () => Http::response(['error' => 'Invalid action'], 400), fn () => Http::response(['error' => 'Invalid action'], 400));

        $report = PaymentProxy::fromSettings()->check();

        $this->assertSame('ok', $report['state']);
        $this->assertSame('ok_old_proxy', $report['routes'][0]['status']);
    }

    public function testTheAdminsAreToldOnceWhenItBreaksAndOnceWhenItIsBack(): void
    {
        $this->answers(fn () => throw new ConnectionException('down'), fn () => Http::response(['error' => 'Forbidden'], 403));
        $this->artisan('payment:proxy-check');
        $this->artisan('payment:proxy-check');

        $sent = $this->messages();
        $this->assertCount(1, $sent, 'one message while it stays broken');
        $report = Cache::get(PaymentProxy::HEALTH_CACHE);
        $this->assertSame('down', $report['state']);
        $this->assertSame(['unreachable', 'secret_rejected'], array_column($report['routes'], 'status'));
        $this->assertStringContainsString('قطع است', PaymentProxy::describe($report));

        $this->answers(fn () => Http::response(['ok' => true, 'gateway' => true]), fn () => Http::response(['ok' => true, 'gateway' => true]));
        $this->artisan('payment:proxy-check');

        $this->assertCount(2, $this->messages(), 'and one when it works again');
        $this->assertSame('ok', Cache::get(PaymentProxy::HEALTH_CACHE)['state']);
    }

    public function testOneWayDownIsReportedAsDegradedWithTheReason(): void
    {
        $this->answers(fn () => Http::response(['ok' => true, 'gateway' => true]), fn () => Http::response(['ok' => true, 'gateway' => false]));

        $this->artisan('payment:proxy-check');

        $report = Cache::get(PaymentProxy::HEALTH_CACHE);
        $this->assertSame('degraded', $report['state']);
        $this->assertSame('gateway_unreachable', $report['routes'][1]['status']);
        $this->assertCount(1, $this->messages());
    }

    public function testSwitchingTheProxyOffIsReportedBecauseZibalThenSeesThisServer(): void
    {
        $this->answers(fn () => Http::response(['ok' => true, 'gateway' => true]), fn () => Http::response(['ok' => true, 'gateway' => true]));
        $this->artisan('payment:proxy-check');
        DB::table('v2_bot_settings')->where('key', 'payment_proxy_enable')->update(['value' => '0']);

        $this->artisan('payment:proxy-check');

        $this->assertSame('off', Cache::get(PaymentProxy::HEALTH_CACHE)['state']);
        $this->assertCount(1, $this->messages());
    }

    public function testThePingCarriesTheSharedKeyAndNeverTouchesZibalsApi(): void
    {
        $seen = [];
        Http::fake(function ($request) use (&$seen) {
            $seen[] = [$request->url(), $request->data()];
            return Http::response(['ok' => true, 'gateway' => true]);
        });

        PaymentProxy::fromSettings()->check();

        $this->assertNotEmpty($seen);
        foreach ($seen as [$url, $body]) {
            $this->assertStringNotContainsString('zibal.ir', $url);
            $this->assertSame('ping', $body['_action']);
            $this->assertSame(hash_hmac('sha256', 'drmobjay-payment-proxy-v1', 'shared'), $body['_secret']);
        }
    }
}
