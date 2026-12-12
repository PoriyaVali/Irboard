<?php

namespace Tests\Feature;

use App\Services\AuthService;
use App\Utils\CacheKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Concerns\PanelFixtures;
use Tests\TestCase;

class PasswordSessionTest extends TestCase
{
    use PanelFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createInstallTables(['v2_user']);
        config(['app.key' => 'base64:' . base64_encode(random_bytes(32))]);
    }

    public function test_default_login_limit_records_errors_and_respects_an_explicit_opt_out()
    {
        $user = $this->makeUser(['email' => 'member@example.test']);
        $settings = config('v2board', []);
        unset($settings['password_limit_enable']);
        config(['v2board' => $settings]);
        $credentials = ['email' => $user->email, 'password' => 'incorrect'];
        $this->postJson('/api/v1/passport/auth/login', $credentials)->assertStatus(500);
        $key = AuthService::passwordLimitKey($user->email);
        $this->assertSame(1, Cache::get($key));

        config(['v2board.password_limit_enable' => 0]);
        $this->postJson('/api/v1/passport/auth/login', $credentials)->assertStatus(500);
        $this->assertSame(1, Cache::get($key));
    }

    public function test_reset_revokes_cached_sessions_and_allows_login_with_the_new_password()
    {
        $user = $this->makeUser(['email' => 'member@example.test']);
        $service = new AuthService($user);
        $token = $service->generateAuthData(Request::create('/'))['auth_data'];
        $this->assertSame($user->id, AuthService::decryptAuthData($token)['id']);
        config(['v2board.password_limit_enable' => 1, 'v2board.password_limit_count' => 3]);
        Cache::put(AuthService::passwordLimitKey($user->email), 3, 300);
        $codeKey = CacheKey::get('EMAIL_VERIFY_CODE', $user->email);
        Cache::put($codeKey, '012345', 300);
        $login = ['email' => $user->email, 'password' => 'new-test-password'];
        $this->postJson('/api/v1/passport/auth/forget', $login + ['email_code' => '012345'])->assertOk();
        $this->assertFalse(Cache::has($codeKey));
        $this->assertFalse(AuthService::decryptAuthData($token));
        $this->postJson('/api/v1/passport/auth/login', $login)->assertOk();
    }

    public function test_changing_password_clears_the_counter_only_after_success()
    {
        $user = $this->makeUser();
        $token = (new AuthService($user))->generateAuthData(Request::create('/'))['auth_data'];
        $this->withHeaders(['authorization' => $token]);
        $key = AuthService::passwordLimitKey($user->email);
        Cache::put($key, 2, 300);
        $path = '/api/v1/user/changePassword';
        $this->postJson($path, ['old_password' => 'incorrect', 'new_password' => 'new-test-password'])->assertStatus(500);
        $this->assertSame(2, Cache::get($key));
        $this->postJson($path, ['old_password' => 'secret123', 'new_password' => 'new-test-password'])->assertOk();
        $this->assertFalse(Cache::has($key));
        $this->assertFalse(AuthService::decryptAuthData($token));
        $this->assertTrue(password_verify('new-test-password', $user->fresh()->password));
    }

    public function test_non_string_passwords_are_rejected_by_request_validation()
    {
        foreach (['login', 'register', 'forget'] as $action) {
            $this->postJson('/api/v1/passport/auth/' . $action, [
                'email' => 'member@example.test', 'password' => range(1, 8), 'email_code' => '123456',
            ])->assertStatus(422)->assertJsonValidationErrors('password');
        }
    }

    public function test_invalid_session_id_is_rejected_without_removing_a_session()
    {
        $user = $this->makeUser();
        $service = new AuthService($user);
        $token = $service->generateAuthData(Request::create('/'))['auth_data'];
        $this->withHeaders(['authorization' => $token])
            ->postJson('/api/v1/user/removeActiveSession', ['session_id' => ['invalid']])
            ->assertStatus(422)->assertJsonValidationErrors('session_id');
        $this->assertSame($user->id, AuthService::decryptAuthData($token)['id']);
    }
}
