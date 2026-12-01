<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Fortify;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Models\PortalUser;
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
            'aeris.management_require_mfa' => true,
        ]);
        Http::fake();
    }

    public function test_management_routes_and_livewire_require_authentication_and_local_access(): void
    {
        $this->get('/management')->assertRedirect('/management/login');
        $this->get('/management/settings')->assertRedirect('/management/login');
        $this->postJson('/management/livewire/update', [])->assertUnauthorized();
        $this->get('/management/login')->assertOk()->assertSee('Portal user sign in');
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1'])
            ->get('/management/login')->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_view_only_portal_user_can_update_only_their_own_account(): void
    {
        config(['aeris.management_require_mfa' => false]);
        $manager = PortalUser::create(['name' => 'Viewer', 'email' => 'viewer@example.test', 'password' => 'example-password', 'role' => PortalRole::ViewOnly]);
        $other = PortalUser::create(['name' => 'Other', 'email' => 'other@example.test', 'password' => 'example-password']);
        $this->actingAs($manager, 'management')
            ->put('/management/security/profile', ['name' => 'Updated', 'email' => 'new@example.test'])
            ->assertRedirect('/management/confirm-password');
        $this->withSession(['auth.password_confirmed_at' => time()])
            ->put('/management/security/profile', ['name' => 'Updated', 'email' => 'OTHER@example.test'])
            ->assertSessionHasErrors('email');
        $this->put('/management/security/profile', ['name' => '', 'email' => 'invalid'])->assertSessionHasErrors(['name', 'email']);
        $this->assertSame('viewer@example.test', $manager->fresh()->email);
        $this->put('/management/security/profile', ['name' => 'Updated', 'email' => 'NEW@example.test', 'id' => $other->id, 'role' => 'super_admin'])
            ->assertRedirect('/management/security');
        $this->assertSame('new@example.test', $manager->fresh()->email);
        $this->assertSame('Updated', $manager->fresh()->name);
        $this->assertSame(PortalRole::ViewOnly, $manager->fresh()->role);
        $this->assertSame('other@example.test', $other->fresh()->email);
        $this->get('/management/security')->assertOk()->assertSee('Manage portal account')->assertSee('Save account details');
    }

    public function test_interactive_account_creation_validates_and_hashes_the_password(): void
    {
        $this->artisan('aeris:portal-user')
            ->expectsQuestion('Name', 'Manager')
            ->expectsQuestion('Email', 'MANAGER@example.test')
            ->expectsQuestion('Password (at least 12 characters)', 'long-password-123')
            ->expectsQuestion('Confirm password', 'long-password-123')
            ->assertSuccessful();

        $manager = PortalUser::firstOrFail();
        $this->assertSame('manager@example.test', $manager->email);
        $this->assertTrue(password_verify('long-password-123', $manager->password));

        $this->artisan('aeris:portal-user')
            ->expectsQuestion('Name', 'Other')
            ->expectsQuestion('Email', 'manager@example.test')
            ->expectsQuestion('Password (at least 12 characters)', 'short')
            ->expectsQuestion('Confirm password', 'different')
            ->assertFailed();
        $this->artisan('aeris:portal-user')
            ->expectsQuestion('Name', 'Other')
            ->expectsQuestion('Email', 'other@example.test')
            ->expectsQuestion('Password (at least 12 characters)', str_repeat('a', 73))
            ->expectsQuestion('Confirm password', str_repeat('a', 73))
            ->assertFailed();
        $this->assertSame(1, PortalUser::count());
    }

    public function test_login_enforces_mfa_enrollment_and_password_confirmation(): void
    {
        $this->manager();
        $this->post('/management/login', ['email' => 'manager@example.test', 'password' => 'wrong'])
            ->assertSessionHasErrors('email');
        $this->assertGuest('management');

        $this->withSession(['url.intended' => url('/management/workers')])
            ->post('/management/login', ['email' => 'manager@example.test', 'password' => 'example-password'])
            ->assertRedirect('/management/security');
        $this->assertAuthenticatedAs(PortalUser::firstOrFail(), 'management');
        $this->get('/management')->assertRedirect('/management/security');
        $this->get('/management/security')->assertOk()
            ->assertSee('Set up two-factor authentication')
            ->assertSee('Complete setup below to unlock portal navigation.')
            ->assertDontSee('aria-label="Portal navigation"', false)
            ->assertDontSee('Save account details');

        $this->withSession(['auth.password_confirmed_at' => time() - config('auth.password_timeout') - 1]);
        $this->get('/management/security')->assertRedirect('/management/confirm-password');
        $this->post('/management/security/two-factor')->assertRedirect('/management/confirm-password');
        $this->get('/management/confirm-password')->assertOk();
        $this->post('/management/confirm-password', ['password' => 'wrong'])->assertSessionHasErrors();
        $this->post('/management/confirm-password', ['password' => 'example-password'])->assertRedirect('/management/security');
        $this->get('/management/security')->assertOk()->assertSee('Set up two-factor authentication');
        Http::assertNothingSent();
    }

    public function test_optional_mfa_keeps_normal_login_redirects_and_navigation(): void
    {
        $this->manager();
        config(['aeris.management_require_mfa' => false]);
        $this->withSession(['url.intended' => url('/management/workers')])
            ->post('/management/login', ['email' => 'manager@example.test', 'password' => 'example-password'])
            ->assertRedirect('/management/workers');
        $this->withSession(['auth.password_confirmed_at' => time()])
            ->get('/management/security')->assertOk()
            ->assertSee('Manage portal account')
            ->assertSee('aria-label="Portal navigation"', false)
            ->assertSee('Save account details')
            ->assertDontSee('Complete setup below to unlock portal navigation.');
    }

    public function test_enrollment_requires_a_valid_code_and_blocks_disabling_required_mfa(): void
    {
        $manager = $this->signInManager();
        config(['aeris.management_require_mfa' => true]);
        $this->withSession(['auth.password_confirmed_at' => time()]);

        $this->post('/management/security/two-factor')->assertRedirect('/management/security')
            ->assertSessionHas('status', 'Scan the code and confirm setup to enable two-factor authentication.');
        $manager->refresh();
        $this->get('/management/security')->assertOk()->assertSee('Setup key')
            ->assertDontSee('two-factor-authentication-enabled')
            ->assertDontSee('Two-factor authentication is enabled.')
            ->assertDontSee('aria-label="Portal navigation"', false);
        $this->post('/management/security/two-factor/confirm', ['code' => 'not-a-code'])->assertSessionHasErrors('code');
        $this->assertFalse($manager->fresh()->hasEnabledTwoFactorAuthentication());
        $secret = Fortify::currentEncrypter()->decrypt($manager->two_factor_secret);
        $this->post('/management/security/two-factor/confirm', ['code' => app(Google2FA::class)->getCurrentOtp($secret)])
            ->assertRedirect('/management/security');
        $manager->refresh();
        $this->assertTrue($manager->hasEnabledTwoFactorAuthentication());
        $this->assertSame($manager->mfaSessionProof(), session('management_mfa_proof'));
        $this->get('/management/settings')->assertOk();
        $this->get('/management/security')->assertOk()->assertSee('Show recovery codes')
            ->assertSee('Manage portal account')
            ->assertSee('aria-label="Portal navigation"', false)
            ->assertSee('Save account details');
        $this->delete('/management/security/two-factor')->assertForbidden();
        $this->assertTrue($manager->fresh()->hasEnabledTwoFactorAuthentication());
    }

    public function test_recovery_code_completes_challenge_once_and_logout_invalidates_proof(): void
    {
        $manager = $this->enrolledManager();
        $code = $manager->recoveryCodes()[0];

        $this->post('/management/login', ['email' => $manager->email, 'password' => 'example-password'])
            ->assertRedirect('/management/two-factor-challenge');
        $this->assertGuest('management');
        $this->get('/management/two-factor-challenge')->assertOk();
        $this->post('/management/two-factor-challenge', ['recovery_code' => 'invalid'])->assertSessionHasErrors();
        $this->assertGuest('management');
        $this->post('/management/two-factor-challenge', ['recovery_code' => $code])->assertRedirect('/management');
        $this->assertAuthenticatedAs($manager, 'management');
        $this->assertNotContains($code, $manager->fresh()->recoveryCodes());
        $this->get('/management/settings')->assertOk();
        $this->post('/management/logout')->assertRedirect('/management/login');
        $this->assertGuest('management');
        $this->assertNull(session('management_mfa_proof'));
        $this->post('/management/login', ['email' => $manager->email, 'password' => 'example-password']);
        $this->post('/management/two-factor-challenge', ['recovery_code' => $code])->assertSessionHasErrors();
        $this->assertGuest('management');
    }

    public function test_authenticator_code_completes_challenge(): void
    {
        $manager = $this->enrolledManager();
        $secret = Fortify::currentEncrypter()->decrypt($manager->two_factor_secret);
        $this->post('/management/login', ['email' => $manager->email, 'password' => 'example-password']);
        $this->post('/management/two-factor-challenge', ['code' => app(Google2FA::class)->getCurrentOtp($secret)])
            ->assertRedirect('/management');
        $this->assertAuthenticatedAs($manager, 'management');
        $this->get('/management/settings')->assertOk();
    }

    public function test_enrolled_account_rejects_missing_or_stale_session_proof_even_on_security_and_livewire_routes(): void
    {
        $manager = $this->enrolledManager();
        $this->actingAs($manager, 'management');
        $this->get('/management/security')->assertRedirect('/management/login');
        $this->assertGuest('management');

        $this->actingAs($manager, 'management')->withSession(['management_mfa_proof' => 'stale']);
        $this->postJson('/management/livewire/update', [])->assertRedirect('/management/login');
        $this->assertGuest('management');

        $this->actingAs($manager, 'management')->withSession(['management_mfa_proof' => $manager->mfaSessionProof()]);
        $this->get('/management/settings')->assertOk();
        app(EnableTwoFactorAuthentication::class)($manager, true);
        $manager->forceFill(['two_factor_confirmed_at' => now()])->save();
        Auth::forgetGuards();
        $this->get('/management/settings')->assertRedirect('/management/login');
    }

    public function test_optional_mfa_can_be_disabled_after_verified_login(): void
    {
        $manager = $this->enrolledManager();
        config(['aeris.management_require_mfa' => false]);
        $this->actingAs($manager, 'management')->withSession([
            'management_mfa_proof' => $manager->mfaSessionProof(),
            'auth.password_confirmed_at' => time(),
        ]);
        $this->delete('/management/security/two-factor')->assertRedirect('/management/security');
        $this->assertFalse($manager->fresh()->hasEnabledTwoFactorAuthentication());
        $this->assertNull(session('management_mfa_proof'));
        $this->get('/management/settings')->assertOk();
    }

    public function test_two_factor_challenge_is_rate_limited(): void
    {
        $manager = $this->enrolledManager();
        $this->post('/management/login', ['email' => $manager->email, 'password' => 'example-password']);
        for ($i = 0; $i < 6; $i++) {
            $this->post('/management/two-factor-challenge', ['recovery_code' => 'invalid'])->assertRedirect();
        }
        $this->post('/management/two-factor-challenge', ['recovery_code' => $manager->recoveryCodes()[0]])
            ->assertTooManyRequests();
        $this->assertGuest('management');
    }

    public function test_password_login_is_rate_limited(): void
    {
        $this->manager();
        for ($i = 0; $i < 5; $i++) {
            $this->post('/management/login', ['email' => 'manager@example.test', 'password' => 'wrong'])
                ->assertSessionHasErrors('email');
        }
        $this->post('/management/login', ['email' => 'manager@example.test', 'password' => 'example-password'])
            ->assertSessionHasErrors('email');
        $this->assertGuest('management');
    }

    public function test_optional_policy_can_be_enabled_for_an_existing_session(): void
    {
        $this->signInManager();
        $this->get('/management/settings')->assertOk();
        config(['aeris.management_require_mfa' => true]);
        $this->get('/management/settings')->assertRedirect('/management/security');
        $this->postJson('/management/livewire/update', [])->assertRedirect('/management/security');
    }

    private function manager(): PortalUser
    {
        return PortalUser::create([
            'name' => 'Manager',
            'email' => 'manager@example.test',
            'password' => 'example-password',
        ]);
    }

    private function enrolledManager(): PortalUser
    {
        $manager = $this->manager();
        app(EnableTwoFactorAuthentication::class)($manager);
        $manager->forceFill(['two_factor_confirmed_at' => now()])->save();

        return $manager;
    }
}
