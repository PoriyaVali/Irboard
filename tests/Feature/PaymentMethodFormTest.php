<?php

namespace Tests\Feature;

use App\Models\Payment;
use App\Services\AuthService;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Concerns\PanelFixtures;
use Tests\TestCase;

/** The settings form of a payment method on the admin page: it is where a method is set up. */
class PaymentMethodFormTest extends TestCase
{
    use PanelFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPanel();
        config(['v2board.app_url' => 'https://panel.example.com']);
        $token = bin2hex(random_bytes(16));
        Cache::put(AuthService::authCacheKey($token), $this->makeUser(['is_admin' => 1])->only(['id', 'email', 'is_admin', 'is_staff']), 60);
        $this->withHeaders(['authorization' => $token]);
    }

    private function send(string $action, array $data)
    {
        foreach (app('router')->getRoutes() as $route) {
            if ($route->getActionName() === 'App\\Http\\Controllers\\V1\\Admin\\PaymentController@' . $action) {
                return $this->postJson('/' . $route->uri(), $data);
            }
        }
        $this->fail('Missing admin route');
    }

    /** field => what is filled in, null when nothing is */
    private function form(string $kind, ?int $id = null): array
    {
        $form = $this->send('getPaymentForm', ['payment' => $kind, 'id' => $id])->assertOk()->json('data');
        return array_map(function ($field) {
            $this->assertNotEmpty($field['label']);
            return $field['value'] ?? null;
        }, $form);
    }

    private function method(string $kind, array $config, int $enable): Payment
    {
        return Payment::create(['uuid' => uniqid(), 'payment' => $kind, 'name' => $kind, 'config' => $config, 'enable' => $enable]);
    }

    public function testTheFirstMethodOfAKindCanBeSetUp(): void
    {
        foreach (['ZibalPayment' => 'zibal_merchant', 'Card2Card' => 'card_number'] as $kind => $field) {
            $form = $this->form($kind);
            $this->assertArrayHasKey($field, $form);
            $this->assertSame([], array_filter($form));
        }

        $config = ['zibal_merchant' => 'm-1', 'zibal_callback' => 'https://panel.example.com/payment'];
        $this->send('save', ['name' => 'زیبال', 'payment' => 'ZibalPayment', 'config' => $config])->assertOk();
        // A new method is off until the admin turns it on; its form shows what was saved.
        $method = Payment::firstOrFail();
        $this->assertSame(0, (int)$method->enable);
        $this->assertSame($config, $this->form('ZibalPayment', $method->id));
    }

    public function testAMethodThatIsOffShowsItsOwnSettings(): void
    {
        $off = $this->method('Card2Card', ['card_number' => '6037000000000001'], 0);
        $this->assertSame('6037000000000001', $this->form('Card2Card', $off->id)['card_number']);

        $on = $this->method('Card2Card', ['card_number' => '6037000000000002', 'card_holder' => 'نمونه'], 1);
        $form = $this->form('Card2Card', $off->id);
        $this->assertSame(['6037000000000001', null], [$form['card_number'], $form['card_holder']]);
        $this->assertSame('6037000000000002', $this->form('Card2Card', $on->id)['card_number']);
    }

    public function testAnotherMethodsSettingsAreNeverShown(): void
    {
        $zibal = $this->method('ZibalPayment', ['zibal_merchant' => 'm-1', 'zibal_callback' => 'https://x'], 1);
        $this->method('Card2Card', ['card_number' => '6037000000000001'], 1);

        $this->assertSame([], array_filter($this->form('ZibalPayment')), 'a second method starts empty');
        // The kind of an existing method is changed in its form.
        $this->assertSame([], array_filter($this->form('Card2Card', $zibal->id)));
        $this->send('getPaymentForm', ['payment' => 'NoSuchGateway'])->assertStatus(500);
    }
}
