<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AuthService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Concerns\PanelFixtures;
use Tests\TestCase;

class GoogleAuthTest extends TestCase
{
    use PanelFixtures;

    private const CALLBACK = '/api/v1/passport/auth/google/callback';
    private const TOKEN = 'https://oauth2.googleapis.com/token';
    private const PROFILE = 'https://www.googleapis.com/oauth2/v2/userinfo';

    protected function setUp(): void
    {
        parent::setUp();
        $this->createInstallTables(['v2_user']);
        config([
            'services.google.client_id' => 'unit-test-client',
            'services.google.client_secret' => 'unit-test-secret',
            'services.google.redirect' => 'https://panel.example.test' . self::CALLBACK,
            'v2board.frontend_url' => 'https://frontend.example.test',
            'v2board.frontend_login_path' => 'index.html',
            'v2board.try_out_plan_id' => 0,
            'v2board.stop_register' => 0,
            'v2board.email_whitelist_enable' => 0,
            'app.key' => 'base64:' . base64_encode(random_bytes(32)),
        ]);
    }

    private function googleProfile(array $profile): void
    {
        Http::fake([
            self::TOKEN => Http::response(['access_token' => 'test-access-token']),
            self::PROFILE => Http::response($profile),
            '*' => Http::response(null, 404),
        ]);
    }

    public function test_google_login_url_generation()
    {
        $response = $this->getJson('/api/v1/passport/auth/google/url?platform=app')->assertOk();
        $url = parse_url($response->json('data'));
        $this->assertSame('accounts.google.com', $url['host']);
        parse_str($url['query'], $query);
        $this->assertSame(config('services.google.redirect'), $query['redirect_uri']);
        $this->assertSame('app', $query['state']);
        $this->assertSame('unit-test-client', $query['client_id']);
    }

    public function test_google_callback_with_existing_user()
    {
        $user = $this->makeUser();
        $this->googleProfile(['email' => $user->email, 'verified_email' => true]);
        $response = $this->postJson(self::CALLBACK, [
            'code' => 'test-code',
            'redirect_uri' => 'https://client.example.test/ignored',
        ])->assertOk();
        Http::assertSent(function ($request) {
            return $request->url() === self::TOKEN && $request['code'] === 'test-code'
                && $request['redirect_uri'] === config('services.google.redirect');
        });
        $response->assertJsonStructure(['data' => ['token', 'is_admin', 'auth_data']]);
        $this->assertSame($user->token, $response->json('data.token'));
        $this->assertSame($user->id, AuthService::decryptAuthData($response->json('data.auth_data'))['id']);
        $this->assertNotNull($user->fresh()->last_login_at);
        $this->assertSame(1, User::count());
    }

    public function test_google_callback_creates_new_user()
    {
        $email = 'newuser@example.test';
        $this->googleProfile(['email' => $email, 'verified_email' => true]);
        $response = $this->postJson(self::CALLBACK, ['code' => 'test-code'])->assertOk();
        $response->assertJsonStructure(['data' => ['token', 'is_admin', 'auth_data']]);
        $this->assertDatabaseHas('v2_user', ['email' => $email, 'token' => $response->json('data.token')]);
    }

    public function test_google_and_password_registration_share_one_time_invitations()
    {
        config(['v2board.invite_force' => 1]);
        $this->createInstallTables(['v2_invite_code']);
        $inviter = $this->makeUser();
        $email = 'newmember@example.test';
        $this->googleProfile(['email' => $email, 'verified_email' => true]);
        $invite = ['user_id' => $inviter->id, 'code' => 'test-invite', 'created_at' => time(), 'updated_at' => time()];
        DB::table('v2_invite_code')->insert($invite);

        $this->postJson(self::CALLBACK, ['code' => 'google-code'])->assertForbidden();
        $this->assertDatabaseMissing('v2_user', ['email' => $email]);

        $this->postJson(self::CALLBACK, ['code' => 'google-code', 'invite_code' => 'test-invite'])->assertOk();
        $this->assertDatabaseHas('v2_user', ['email' => $email, 'invite_user_id' => $inviter->id]);
        $this->assertDatabaseHas('v2_invite_code', ['code' => 'test-invite', 'status' => 1]);

        $this->postJson('/api/v1/passport/auth/register', [
            'email' => 'second@example.test', 'password' => 'test-password', 'invite_code' => 'test-invite',
        ])->assertStatus(500)->assertJsonFragment(['message' => __('Invalid invitation code')]);
        $this->assertDatabaseMissing('v2_user', ['email' => 'second@example.test']);
        $this->postJson(self::CALLBACK, ['code' => 'new-login-code'])->assertOk();
    }

    public function test_an_unsaved_account_leaves_its_invitation_available()
    {
        config(['v2board.invite_force' => 1]);
        $this->createInstallTables(['v2_invite_code']);
        $inviter = $this->makeUser();
        DB::table('v2_invite_code')->insert([
            'user_id' => $inviter->id, 'code' => 'retry-invite', 'created_at' => time(), 'updated_at' => time(),
        ]);
        User::creating(function () { return false; });
        $this->postJson('/api/v1/passport/auth/register', [
            'email' => 'retry@example.test', 'password' => 'test-password', 'invite_code' => 'retry-invite',
        ])->assertStatus(500);
        $this->assertDatabaseHas('v2_invite_code', ['code' => 'retry-invite', 'status' => 0]);
        $this->assertDatabaseMissing('v2_user', ['email' => 'retry@example.test']);
    }

    public function test_google_signup_counts_toward_the_same_ip_limit_as_password_signup()
    {
        config(['v2board.register_limit_by_ip_enable' => 1, 'v2board.register_limit_count' => 1]);
        $this->googleProfile(['email' => 'first@example.test', 'verified_email' => true]);
        $this->postJson(self::CALLBACK, ['code' => 'test-code'])->assertOk();
        $this->postJson('/api/v1/passport/auth/register', [
            'email' => 'second@example.test', 'password' => 'test-password',
        ])->assertStatus(500);
        $this->assertSame(1, User::count());
        $this->postJson(self::CALLBACK, ['code' => 'existing-user'])->assertOk();
    }

    /** @dataProvider registrationRestrictions */
    public function test_only_new_google_accounts_are_subject_to_registration_rules(string $option)
    {
        config(["v2board.$option" => 1]);
        $email = 'some.alias@example.test';
        $this->googleProfile(['email' => $email, 'verified_email' => true]);
        $this->postJson(self::CALLBACK, ['code' => 'test-code'])->assertForbidden();
        $this->assertSame(0, User::count());
        $this->makeUser(['email' => $email]);
        $this->postJson(self::CALLBACK, ['code' => 'existing-user'])->assertOk();
    }

    public static function registrationRestrictions(): array
    {
        return [['recaptcha_enable'], ['email_gmail_limit_enable'], ['stop_register']];
    }

    public function test_browser_and_mobile_receive_login_redirects()
    {
        $user = $this->makeUser();
        $this->googleProfile(['email' => $user->email, 'verified_email' => true]);
        $web = $this->get(self::CALLBACK . '?code=browser')->assertRedirect();
        $mobile = $this->post(self::CALLBACK, ['code' => 'mobile', 'state' => 'app'])->assertRedirect();

        $this->assertStringStartsWith('https://frontend.example.test/index.html?auth_data=', $web->headers->get('Location'));
        $this->assertStringEndsWith('#/login', $web->headers->get('Location'));
        $this->assertStringStartsWith('drmobile://auth?auth_data=', $mobile->headers->get('Location'));
        foreach ([$web, $mobile] as $response) {
            parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);
            $this->assertSame($user->id, AuthService::decryptAuthData($query['auth_data'])['id']);
        }
    }

    public function test_google_callback_validation_fails()
    {
        Http::fake();
        $this->postJson(self::CALLBACK, ['code' => '', 'redirect_uri' => 'invalid-url'])
            ->assertStatus(422)->assertJsonValidationErrors(['code', 'redirect_uri']);
        Http::assertNothingSent();
    }

    public function test_banned_user_cannot_login()
    {
        $user = $this->makeUser(['banned' => 1]);
        $this->googleProfile(['email' => $user->email, 'verified_email' => true]);
        $this->postJson(self::CALLBACK, ['code' => 'test-code'])->assertForbidden();
        $this->assertNull($user->fresh()->last_login_at);
    }

    /** @dataProvider unverifiedProfiles */
    public function test_google_must_confirm_the_email(array $claims)
    {
        $this->googleProfile(['email' => 'user@example.test'] + $claims);
        $this->postJson(self::CALLBACK, ['code' => 'test-code'])->assertForbidden();
        $this->assertSame(0, User::count());
    }

    public static function unverifiedProfiles(): array
    {
        return [[[]], [['verified_email' => false]], [['verified_email' => 'false']]];
    }

    public function test_an_interrupted_exchange_stops_before_requesting_a_profile()
    {
        Http::fake([self::TOKEN => Http::response('Unavailable', 503), '*' => Http::response(null, 404)]);
        $response = $this->get(self::CALLBACK . '?code=test-code')->assertRedirect();
        $this->assertStringStartsWith('https://frontend.example.test/index.html?error=', $response->headers->get('Location'));
        Http::assertSentCount(1);
        $this->assertSame(0, User::count());
    }

    public function test_missing_access_token_stops_the_exchange()
    {
        Http::fake([self::TOKEN => Http::response([]), '*' => Http::response(null, 404)]);
        $this->postJson(self::CALLBACK, ['code' => 'test-code'])->assertUnauthorized();
        Http::assertSentCount(1);
    }

    public function test_incomplete_configuration_does_not_offer_a_broken_login_url()
    {
        config(['services.google.client_id' => null]);
        Http::fake();
        $this->getJson('/api/v1/passport/auth/google/url')->assertStatus(500);
        Http::assertNothingSent();
    }

    public function test_provider_cancellation_returns_to_the_app()
    {
        Http::fake();
        $response = $this->get(self::CALLBACK . '?error=access_denied&state=app')->assertRedirect();
        $this->assertStringStartsWith('drmobile://auth?error=', $response->headers->get('Location'));
        Http::assertNothingSent();
    }
}
