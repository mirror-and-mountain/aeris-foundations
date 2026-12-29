<?php

namespace Tests\Feature;

use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Fortify;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Users\Models\User;
use PragmaRX\Google2FA\Google2FA;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class ManagementAuthenticationTest extends TestCase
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
        ]);
        $this->requireManagementMfa(true);
        Http::fake();
    }

    public function test_management_routes_and_livewire_require_authentication_and_local_access(): void
    {
        $this->get('/')->assertRedirect('/login');
        $this->get('/settings')->assertRedirect('/login');
        $this->postJson('/livewire/update', [])->assertUnauthorized();
        $this->postJson(route('default-livewire.update'), ['components' => []], ['X-Livewire' => 'true'])->assertNotFound();
        $this->get('/login')->assertOk()->assertSee('<span>Aeris</span>', false)
            ->assertSee('<form class="card"', false)->assertSee('name="email"', false)->assertSee('name="password"', false)->assertSee('Sign in')
            ->assertSee('<h1>Sign In</h1>', false)
            ->assertDontSee('User sign in')->assertDontSee('Sign in to Aeris.');
        $this->withSession(['errors' => (new ViewErrorBag)->put('default', new MessageBag(['email' => 'These credentials do not match our records.']))])
            ->get('/login')->assertOk()->assertSee('These credentials do not match our records.')
            ->assertDontSee('data-notice-dialog', false)->assertDontSee('data-notice-open', false);
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1'])
            ->get('/login')->assertForbidden();
        Http::assertNothingSent();
    }

    /**
     * Keep named portal and API routes distinct while removing the old portal URLs.
     *
     * @return void
     */
    public function test_portal_routes_are_top_level_and_old_urls_are_not_active(): void
    {
        $this->assertSame('/login', parse_url(route('login'), PHP_URL_PATH));
        $this->assertSame('/logout', parse_url(route('logout'), PHP_URL_PATH));
        $this->assertSame('/workers', parse_url(route('workers.index'), PHP_URL_PATH));
        $this->assertSame('/settings', parse_url(route('settings.edit'), PHP_URL_PATH));
        $this->assertSame('/organizations', parse_url(route('organizations.index'), PHP_URL_PATH));
        $this->assertSame('/api/v1/organizations', parse_url(route('api.v1.organizations.index'), PHP_URL_PATH));
        $this->get('/management/login')->assertNotFound();
        $this->post('/management/login')->assertNotFound();
        $this->get('/management/workers')->assertNotFound();
    }

    public function test_legacy_customer_session_and_remember_cookie_cannot_authenticate_a_colliding_operator(): void
    {
        $this->requireManagementMfa(false);
        $manager = $this->manager();
        $manager->forceFill(['remember_token' => str_repeat('a', 60)])->save();
        $legacySessionKey = 'login_web_'.sha1(SessionGuard::class);
        $legacyCookie = 'remember_web_'.sha1(SessionGuard::class);
        $cookieValue = implode('|', [$manager->id, $manager->remember_token, Auth::guard('web')->hashPasswordForCookie($manager->password)]);
        Auth::forgetGuards();

        $this->withCookie($legacyCookie, $cookieValue)
            ->withSession([$legacySessionKey => $manager->id, 'auth.password_confirmed_at' => time()])
            ->get('/')->assertRedirect('/login');
        $this->assertGuest('web');

        $this->post('/login', ['email' => $manager->email, 'password' => 'example-password'])
            ->assertRedirect('/');
        Auth::forgetGuards();
        $this->get('/')->assertOk();
        $this->get('/security')->assertRedirect('/confirm-password');
    }

    public function test_legacy_customer_two_factor_challenge_cannot_sign_in_a_colliding_operator(): void
    {
        $manager = $this->enrolledManager();
        $code = $manager->recoveryCodes()[0];

        $this->withSession(['login.id' => $manager->id, 'login.remember' => false])
            ->post('/two-factor-challenge', ['recovery_code' => $code])
            ->assertRedirect('/login');
        $this->assertGuest('web');
        $this->assertContains($code, $manager->fresh()->recoveryCodes());
    }

    public function test_view_only_portal_user_can_update_only_their_own_account(): void
    {
        $this->requireManagementMfa(false);
        $manager = User::create(['name' => 'Viewer', 'email' => 'viewer@example.test', 'password' => 'example-password', 'role' => PortalRole::ViewOnly]);
        $other = User::create(['name' => 'Other', 'email' => 'other@example.test', 'password' => 'example-password']);
        $this->actingAs($manager, 'web')
            ->put('/security/profile', ['name' => 'Updated', 'email' => 'new@example.test'])
            ->assertRedirect('/confirm-password');
        $this->withSession(['auth.password_confirmed_at' => time()])
            ->put('/security/profile', ['name' => 'Updated', 'email' => 'OTHER@example.test'])
            ->assertSessionHasErrors('email');
        $this->put('/security/profile', ['name' => '', 'email' => 'invalid'])->assertSessionHasErrors(['name', 'email']);
        $this->assertSame('viewer@example.test', $manager->fresh()->email);
        $this->put('/security/profile', ['name' => 'Updated', 'email' => 'NEW@example.test', 'id' => $other->id, 'role' => 'super_admin'])
            ->assertRedirect('/security');
        $this->assertSame('new@example.test', $manager->fresh()->email);
        $this->assertSame('Updated', $manager->fresh()->name);
        $this->assertSame(PortalRole::ViewOnly, $manager->fresh()->role);
        $this->assertSame('other@example.test', $other->fresh()->email);
        $this->get('/security')->assertOk()->assertSee('Manage Aeris account')->assertSee('Save account details');
    }

    public function test_interactive_account_creation_validates_and_hashes_the_password(): void
    {
        $this->artisan('aeris:user')
            ->expectsQuestion('Name', 'Manager')
            ->expectsQuestion('Email', 'MANAGER@example.test')
            ->expectsQuestion('Password (at least 12 characters)', 'long-password-123')
            ->expectsQuestion('Confirm password', 'long-password-123')
            ->assertSuccessful();

        $manager = User::firstOrFail();
        $this->assertSame('manager@example.test', $manager->email);
        $this->assertTrue(password_verify('long-password-123', $manager->password));

        $this->artisan('aeris:user')
            ->expectsQuestion('Name', 'Other')
            ->expectsQuestion('Email', 'manager@example.test')
            ->expectsQuestion('Password (at least 12 characters)', 'short')
            ->expectsQuestion('Confirm password', 'different')
            ->assertFailed();
        $this->artisan('aeris:user')
            ->expectsQuestion('Name', 'Other')
            ->expectsQuestion('Email', 'other@example.test')
            ->expectsQuestion('Password (at least 12 characters)', str_repeat('a', 73))
            ->expectsQuestion('Confirm password', str_repeat('a', 73))
            ->assertFailed();
        $this->assertSame(1, User::count());
    }

    public function test_login_enforces_mfa_enrollment_and_password_confirmation(): void
    {
        $this->manager();
        $this->post('/login', ['email' => 'manager@example.test', 'password' => 'wrong'])
            ->assertSessionHasErrors('email');
        $this->assertGuest('web');

        $this->withSession(['url.intended' => url('/workers')])
            ->post('/login', ['email' => 'manager@example.test', 'password' => 'example-password'])
            ->assertRedirect('/security');
        $this->assertAuthenticatedAs(User::firstOrFail(), 'web');
        $this->get('/')->assertRedirect('/security');
        $this->get('/security')->assertOk()
            ->assertSee('Set up two-factor authentication')
            ->assertSee('Set up two-factor authentication before using Aeris. Complete the steps below to continue.')
            ->assertDontSee('aria-label="Aeris navigation"', false)
            ->assertDontSee('Save account details');

        $this->withSession(['auth.password_confirmed_at' => time() - config('auth.password_timeout') - 1]);
        $this->get('/security')->assertRedirect('/confirm-password');
        $this->post('/security/two-factor')->assertRedirect('/confirm-password');
        $this->get('/confirm-password')->assertOk()->assertSee('<h1>Confirm your password</h1>', false);
        $this->post('/confirm-password', ['password' => 'wrong'])->assertSessionHasErrors();
        $this->post('/confirm-password', ['password' => 'example-password'])->assertRedirect('/security');
        $this->get('/security')->assertOk()->assertSee('Set up two-factor authentication');
        Http::assertNothingSent();
    }

    public function test_optional_mfa_keeps_normal_login_redirects_and_navigation(): void
    {
        $this->manager();
        $this->requireManagementMfa(false);
        $this->withSession(['url.intended' => url('/workers')])
            ->post('/login', ['email' => 'manager@example.test', 'password' => 'example-password'])
            ->assertRedirect('/workers');
        $this->withSession(['auth.password_confirmed_at' => time()])
            ->get('/security')->assertOk()
            ->assertSee('Manage Aeris account')
            ->assertSee('aria-label="Aeris navigation"', false)
            ->assertSee('Save account details')
            ->assertDontSee('Set up two-factor authentication before using Aeris. Complete the steps below to continue.');
    }

    /**
     * The management MFA requirement is a General Settings option that defaults to on.
     *
     * @return void
     */
    public function test_management_mfa_requirement_is_a_general_setting(): void
    {
        PortalSetting::query()->delete();
        $this->assertFalse(PortalSetting::managementMfaRequired());
        $this->signInManager();
        $this->get('/settings')->assertOk()->assertSee('Require two-factor authentication for operator accounts')
            ->assertSee('Off by default; always enable it for production portals.')
            ->assertDontSee('name="management_require_mfa" value="1" checked', false);
        $this->put('/settings/security', ['management_require_mfa' => '1'])->assertRedirect('/settings')
            ->assertSessionHas('status', 'Security settings saved.');
        $this->assertTrue(PortalSetting::managementMfaRequired());
        $this->get('/settings')->assertRedirect('/security');
    }

    public function test_enrollment_requires_a_valid_code_and_blocks_disabling_required_mfa(): void
    {
        $manager = $this->signInManager();
        $this->requireManagementMfa(true);
        $this->withSession(['auth.password_confirmed_at' => time()]);

        $this->post('/security/two-factor')->assertRedirect('/security')
            ->assertSessionHas('status', 'Scan the code and confirm setup to enable two-factor authentication.');
        $manager->refresh();
        $this->get('/security')->assertOk()->assertSee('Setup key')
            ->assertDontSee('two-factor-authentication-enabled')
            ->assertDontSee('Two-factor authentication is enabled.')
            ->assertDontSee('aria-label="Aeris navigation"', false);
        $this->post('/security/two-factor/confirm', ['code' => 'not-a-code'])->assertSessionHasErrors('code');
        $this->assertFalse($manager->fresh()->hasEnabledTwoFactorAuthentication());
        $secret = Fortify::currentEncrypter()->decrypt($manager->two_factor_secret);
        $this->post('/security/two-factor/confirm', ['code' => app(Google2FA::class)->getCurrentOtp($secret)])
            ->assertRedirect('/security');
        $manager->refresh();
        $this->assertTrue($manager->hasEnabledTwoFactorAuthentication());
        $this->assertSame($manager->mfaSessionProof(), session('management_mfa_proof'));
        $this->get('/settings')->assertOk();
        $this->get('/security')->assertOk()->assertSee('Show recovery codes')
            ->assertSee('Manage Aeris account')
            ->assertSee('aria-label="Aeris navigation"', false)
            ->assertSee('Save account details');
        $this->delete('/security/two-factor')->assertForbidden();
        $this->assertTrue($manager->fresh()->hasEnabledTwoFactorAuthentication());
    }

    public function test_recovery_code_completes_challenge_once_and_logout_invalidates_proof(): void
    {
        $manager = $this->enrolledManager();
        $code = $manager->recoveryCodes()[0];

        $this->post('/login', ['email' => $manager->email, 'password' => 'example-password'])
            ->assertRedirect('/two-factor-challenge');
        $this->assertGuest('web');
        $this->get('/two-factor-challenge')->assertOk()
            ->assertDontSee('name="recovery_code"', false)
            ->assertSee('href="'.route('two-factor.recovery').'"', false);
        $this->get('/two-factor-challenge/recovery')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('name="recovery_code"', false)->assertDontSee('name="code"', false);
        $this->from('/two-factor-challenge/recovery')->post('/two-factor-challenge', ['recovery_code' => 'invalid'])
            ->assertRedirect('/two-factor-challenge/recovery')->assertSessionHasErrors('recovery_code');
        $this->post('/two-factor-challenge', ['code' => '000000'])
            ->assertRedirect('/two-factor-challenge')->assertSessionHasErrors('code');
        $this->assertGuest('web');
        $this->post('/two-factor-challenge', ['recovery_code' => $code])->assertRedirect('/');
        $this->assertAuthenticatedAs($manager, 'web');
        $this->assertNotContains($code, $manager->fresh()->recoveryCodes());
        $this->get('/settings')->assertOk();
        $this->post('/logout')->assertRedirect('/login');
        $this->assertGuest('web');
        $this->assertNull(session('management_mfa_proof'));
        $this->post('/login', ['email' => $manager->email, 'password' => 'example-password']);
        $this->post('/two-factor-challenge', ['recovery_code' => $code])->assertSessionHasErrors();
        $this->assertGuest('web');
    }

    /**
     * Send visitors without a pending challenge away from the recovery page.
     *
     * @return void
     */
    public function test_recovery_page_requires_pending_challenge(): void
    {
        $this->get('/two-factor-challenge/recovery')->assertRedirect('/login');
    }

    public function test_authenticator_code_completes_challenge(): void
    {
        $manager = $this->enrolledManager();
        $secret = Fortify::currentEncrypter()->decrypt($manager->two_factor_secret);
        $this->post('/login', ['email' => $manager->email, 'password' => 'example-password']);
        $this->post('/two-factor-challenge', ['code' => app(Google2FA::class)->getCurrentOtp($secret)])
            ->assertRedirect('/');
        $this->assertAuthenticatedAs($manager, 'web');
        $this->get('/settings')->assertOk();
    }

    public function test_enrolled_account_rejects_missing_or_stale_session_proof_even_on_security_and_livewire_routes(): void
    {
        $manager = $this->enrolledManager();
        $this->actingAs($manager, 'web');
        $this->get('/security')->assertRedirect('/login');
        $this->assertGuest('web');

        $this->actingAs($manager, 'web')->withSession(['management_mfa_proof' => 'stale']);
        $this->postJson('/livewire/update', [])->assertRedirect('/login');
        $this->assertGuest('web');

        $this->actingAs($manager, 'web')->withSession(['management_mfa_proof' => $manager->mfaSessionProof()]);
        $this->get('/settings')->assertOk();
        app(EnableTwoFactorAuthentication::class)($manager, true);
        $manager->forceFill(['two_factor_confirmed_at' => now()])->save();
        Auth::forgetGuards();
        $this->get('/settings')->assertRedirect('/login');
    }

    public function test_optional_mfa_can_be_disabled_after_verified_login(): void
    {
        $manager = $this->enrolledManager();
        $this->requireManagementMfa(false);
        $this->actingAs($manager, 'web')->withSession([
            'management_mfa_proof' => $manager->mfaSessionProof(),
            'auth.password_confirmed_at' => time(),
        ]);
        $this->delete('/security/two-factor')->assertRedirect('/security');
        $this->assertFalse($manager->fresh()->hasEnabledTwoFactorAuthentication());
        $this->assertNull(session('management_mfa_proof'));
        $this->get('/settings')->assertOk();
    }

    public function test_two_factor_challenge_is_rate_limited(): void
    {
        $manager = $this->enrolledManager();
        $this->post('/login', ['email' => $manager->email, 'password' => 'example-password']);
        for ($i = 0; $i < 6; $i++) {
            $this->post('/two-factor-challenge', ['recovery_code' => 'invalid'])->assertRedirect();
        }
        $this->post('/two-factor-challenge', ['recovery_code' => $manager->recoveryCodes()[0]])
            ->assertTooManyRequests();
        $this->assertGuest('web');
    }

    public function test_password_login_is_rate_limited(): void
    {
        $this->manager();
        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', ['email' => 'manager@example.test', 'password' => 'wrong'])
                ->assertSessionHasErrors('email');
        }
        $this->post('/login', ['email' => 'manager@example.test', 'password' => 'example-password'])
            ->assertSessionHasErrors('email');
        $this->assertGuest('web');
    }

    public function test_optional_policy_can_be_enabled_for_an_existing_session(): void
    {
        $this->requireManagementMfa(false);
        $this->signInManager();
        $this->get('/settings')->assertOk();
        $this->requireManagementMfa(true);
        $this->get('/settings')->assertRedirect('/security');
        $this->postJson('/livewire/update', [])->assertRedirect('/security');
    }

    private function manager(): User
    {
        return User::create([
            'name' => 'Manager',
            'email' => 'manager@example.test',
            'role' => 'super_admin',
            'password' => 'example-password',
        ]);
    }

    private function enrolledManager(): User
    {
        $manager = $this->manager();
        app(EnableTwoFactorAuthentication::class)($manager);
        $manager->forceFill(['two_factor_confirmed_at' => now()])->save();

        return $manager;
    }
}
