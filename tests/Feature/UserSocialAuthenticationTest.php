<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialUser;
use MM\Aeris\Models\PortalUser;
use MM\Aeris\Models\User;
use MM\Aeris\Models\UserSocialAccount;
use Mockery;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class UserSocialAuthenticationTest extends TestCase
{
    use RefreshDatabase;
    use UsesPortalAuthentication;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortalAuthentication();
        config([
            'services.aeris_worker.local_portal_enabled' => true,
            'services.aeris_worker.url' => 'http://127.0.0.1:8081',
            'aeris.organizations_enabled' => true,
            'aeris.users_enabled' => true,
            'aeris.social_login_enabled' => true,
            'aeris.social_providers.github' => true,
            'services.github.client_id' => 'test-id',
            'services.github.client_secret' => 'test-secret',
            'services.github.redirect' => route('user.social.callback', ['provider' => 'github']),
        ]);
    }

    public function test_social_redirect_uses_state_and_invalid_state_is_rejected(): void
    {
        $response = $this->get('/user/social/github')->assertRedirect();
        $this->assertStringStartsWith('https://github.com/login/oauth/authorize?', $response->headers->get('Location'));
        $this->assertNotEmpty(session('state'));
        $this->get('/user/social/github/callback?state=incorrect&code=example')
            ->assertRedirect('/login')->assertSessionHasErrors('social')
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertGuest('web');
    }

    public function test_social_identity_can_only_be_linked_by_a_recently_confirmed_user(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user, 'web')->post('/user/security/social/github')->assertRedirect('/user/confirm-password');
        $provider = Mockery::mock();
        $provider->shouldReceive('user')->once()->andReturn(SocialUser::fake(['id' => 12345, 'token' => 'provider-secret']));
        Socialite::shouldReceive('driver')->once()->with('github')->andReturn($provider);
        $this->withSession([
            'user.password_confirmed_at' => time(),
            'user.social_intent' => ['provider' => 'github', 'mode' => 'link', 'user_id' => $user->id],
        ])->get('/user/social/github/callback')->assertRedirect('/user/security');
        $this->assertDatabaseHas('user_social_accounts', ['user_id' => $user->id, 'provider' => 'github', 'provider_id' => '12345']);
        $this->assertDatabaseMissing('user_social_accounts', ['provider_id' => 'provider-secret']);
        $this->delete('/user/security/social/github')->assertRedirect('/user/security');
        $this->assertDatabaseCount('user_social_accounts', 0);
    }

    public function test_social_login_requires_existing_link_and_cannot_bypass_user_mfa(): void
    {
        $user = User::factory()->create();
        UserSocialAccount::create(['user_id' => $user->id, 'provider' => 'github', 'provider_id' => '12345']);
        app(EnableTwoFactorAuthentication::class)($user);
        $user->forceFill(['two_factor_confirmed_at' => now()])->save();
        $manager = PortalUser::create(['name' => 'Manager', 'email' => 'manager@example.test', 'password' => 'password-example']);
        $provider = Mockery::mock();
        $provider->shouldReceive('user')->once()->andReturn(SocialUser::fake(['id' => 12345]));
        Socialite::shouldReceive('driver')->once()->with('github')->andReturn($provider);
        $this->withSession([
            'login.id' => $manager->id,
            'user.social_intent' => ['provider' => 'github', 'mode' => 'login'],
        ])->get('/user/social/github/callback')->assertRedirect('/user/two-factor-challenge');
        $this->assertGuest('web');
        $this->assertGuest('management');
        $this->assertSame($manager->id, session('login.id'));
        $this->post('/user/two-factor-challenge', ['recovery_code' => $user->recoveryCodes()[0]])->assertRedirect('/user');
        $this->assertAuthenticatedAs($user, 'web');
        $this->assertGuest('management');
    }

    public function test_unlinked_social_identity_never_creates_or_attaches_an_account(): void
    {
        $existing = User::factory()->create(['email' => 'matching@example.test']);
        $provider = Mockery::mock();
        $provider->shouldReceive('user')->once()->andReturn(SocialUser::fake(['id' => 'unknown', 'email' => $existing->email]));
        Socialite::shouldReceive('driver')->once()->with('github')->andReturn($provider);
        $this->withSession(['user.social_intent' => ['provider' => 'github', 'mode' => 'login']])
            ->get('/user/social/github/callback')->assertRedirect('/login')->assertSessionHasErrors('email');
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('user_social_accounts', 0);
        $this->assertGuest('web');
    }

    public function test_social_flags_and_callback_configuration_are_enforced(): void
    {
        config(['aeris.social_login_enabled' => false]);
        $this->get('/user/social/github')->assertNotFound();
        config(['aeris.social_login_enabled' => true, 'aeris.social_providers.github' => false]);
        $this->get('/user/social/github')->assertNotFound();
        config(['aeris.social_providers.github' => true, 'services.github.redirect' => 'https://other.example/callback']);
        $this->get('/user/social/github')->assertServiceUnavailable();
    }

    public function test_google_and_microsoft_providers_generate_stateful_redirects(): void
    {
        foreach (['google' => 'accounts.google.com', 'microsoft' => 'login.microsoftonline.com'] as $name => $host) {
            config([
                "aeris.social_providers.$name" => true,
                "services.$name.client_id" => 'test-id',
                "services.$name.client_secret" => 'test-secret',
                "services.$name.redirect" => route('user.social.callback', ['provider' => $name]),
            ]);
            $response = $this->get("/user/social/$name")->assertRedirect();
            $this->assertSame($host, parse_url($response->headers->get('Location'), PHP_URL_HOST));
            $this->assertNotEmpty(session('state'));
        }
    }

    public function test_link_callback_rechecks_account_confirmation_and_mfa(): void
    {
        $user = User::factory()->create();
        app(EnableTwoFactorAuthentication::class)($user);
        $user->forceFill(['two_factor_confirmed_at' => now()])->save();
        Socialite::shouldReceive('driver')->never();
        $intent = ['provider' => 'github', 'mode' => 'link', 'user_id' => $user->id];
        $this->actingAs($user, 'web')->withSession(['user.social_intent' => $intent, 'user.password_confirmed_at' => time()])
            ->get('/user/social/github/callback')->assertForbidden();
        $this->withSession(['user.social_intent' => $intent, 'user_mfa_proof' => $user->mfaSessionProof(), 'user.password_confirmed_at' => 1])
            ->get('/user/social/github/callback')->assertForbidden();
        $this->assertDatabaseCount('user_social_accounts', 0);
    }
}
