<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Fortify;
use MM\Aeris\Models\PortalUser;
use MM\Aeris\Models\User;
use PragmaRX\Google2FA\Google2FA;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class UserAuthenticationTest extends TestCase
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
        ]);
    }

    public function test_user_access_is_feature_gated_and_requires_user_authentication(): void
    {
        $this->get('/user')->assertRedirect('/login');
        $this->get('/login')->assertOk()->assertSee('User sign in');
        $this->get('/user/login')->assertRedirect('/login');
        config(['aeris.users_enabled' => false]);
        $this->get('/login')->assertNotFound();
        config(['aeris.users_enabled' => true, 'aeris.organizations_enabled' => false]);
        $this->get('/login')->assertNotFound();
        config(['aeris.organizations_enabled' => true]);
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1'])->get('/login')->assertForbidden();
    }

    public function test_user_password_login_does_not_authenticate_management(): void
    {
        $user = User::factory()->create(['email' => 'user@example.test', 'password' => 'user-password']);
        $this->post('/login', ['email' => $user->email, 'password' => 'wrong'])->assertSessionHasErrors('email');
        $this->assertGuest('web');
        $this->post('/login', ['email' => $user->email, 'password' => 'user-password'])->assertRedirect('/user');
        $this->assertAuthenticatedAs($user, 'web');
        $this->assertGuest('management');
        $this->get('/management')->assertRedirect('/management/login');
        $this->get('/user')->assertOk()->assertSee('Your dashboard');
        $this->post('/user/logout')->assertRedirect('/login');
        $this->assertGuest('web');
    }

    public function test_user_and_management_navigation_show_only_the_current_realm(): void
    {
        config(['aeris.management_require_mfa' => false]);
        $manager = PortalUser::create(['name' => 'Manager Example', 'email' => 'manager@example.test', 'password' => 'manager-password']);
        $user = User::factory()->create(['name' => 'User Example']);
        $this->actingAs($manager, 'management')->actingAs($user, 'web');

        $this->get('/user')->assertOk()->assertSee('User Example')->assertSee('User account')
            ->assertSee('Your organizations')->assertDontSee('Manager Example')->assertDontSee('Portal navigation');
        $this->get('/management')->assertOk()->assertSee('Manager Example')->assertSee('Portal user account')
            ->assertSee('Portal navigation')->assertDontSee('User Example')->assertDontSee('User navigation');
    }

    public function test_user_enrollment_uses_its_own_password_confirmation_and_session_proof(): void
    {
        $user = User::factory()->create(['password' => 'user-password']);
        $this->actingAs($user, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        $this->get('/user/security')->assertRedirect('/user/confirm-password');
        $this->post('/user/confirm-password', ['password' => 'wrong'])->assertSessionHasErrors('password');
        $this->post('/user/confirm-password', ['password' => 'user-password'])->assertRedirect('/user/security');
        $this->post('/user/security/two-factor')->assertRedirect('/user/security');
        $user->refresh();
        $this->get('/user/security')->assertOk()->assertSee('Setup key');
        $secret = Fortify::currentEncrypter()->decrypt($user->two_factor_secret);
        $this->post('/user/security/two-factor/confirm', ['code' => app(Google2FA::class)->getCurrentOtp($secret)])
            ->assertRedirect('/user/security');
        $this->assertTrue($user->fresh()->hasEnabledTwoFactorAuthentication());
        $this->assertSame($user->fresh()->mfaSessionProof(), session('user_mfa_proof'));
        $this->get('/user/security')->assertOk()->assertSee('Show recovery codes');
        $this->delete('/user/security/two-factor')->assertRedirect('/user/security');
        $this->assertFalse($user->fresh()->hasEnabledTwoFactorAuthentication());
    }

    public function test_user_can_update_their_account_and_must_verify_a_changed_email(): void
    {
        $user = User::factory()->create(['email' => 'original@example.test', 'email_verified_at' => now(), 'password' => 'user-password']);
        $oldLink = URL::temporarySignedRoute('user.verification.verify', now()->addHour(), [
            'user' => $user->id, 'hash' => sha1($user->email),
        ]);
        $this->actingAs($user, 'web')->put('/user/security/profile', ['name' => 'New name', 'email' => 'NEW@example.test'])
            ->assertRedirect('/user/confirm-password');
        $this->withSession(['user.password_confirmed_at' => time()])
            ->put('/user/security/profile', ['name' => 'New name', 'email' => 'NEW@example.test'])
            ->assertRedirect('/user/security')->assertSessionHas('status');
        $this->assertSame('New name', $user->fresh()->name);
        $this->assertSame('new@example.test', $user->fresh()->email);
        $this->assertNull($user->fresh()->email_verified_at);
        $this->get($oldLink)->assertForbidden();
        $this->get('/user/security')->assertOk()->assertSee('Manage account')->assertSee('Send verification email');
        $newLink = URL::temporarySignedRoute('user.verification.verify', now()->addHour(), [
            'user' => $user->id, 'hash' => sha1('new@example.test'),
        ]);
        $this->get($newLink)->assertRedirect('/user');
        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->post('/user/logout')->assertRedirect('/login');
        $this->post('/login', ['email' => 'original@example.test', 'password' => 'user-password'])->assertSessionHasErrors('email');
        $this->post('/login', ['email' => 'new@example.test', 'password' => 'user-password'])->assertRedirect('/user');
    }

    public function test_user_profile_rejects_duplicate_email_and_preserves_verification_for_same_address(): void
    {
        $user = User::factory()->create(['email' => 'original@example.test', 'email_verified_at' => now()]);
        User::factory()->create(['email' => 'other@example.test']);
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $this->put('/user/security/profile', ['name' => 'New name', 'email' => 'OTHER@example.test'])
            ->assertSessionHasErrors('email');
        $this->assertSame('original@example.test', $user->fresh()->email);
        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->put('/user/security/profile', ['name' => 'New name', 'email' => 'ORIGINAL@example.test'])
            ->assertRedirect('/user/security');
        $this->assertSame('New name', $user->fresh()->name);
        $this->assertNotNull($user->fresh()->email_verified_at);
    }

    public function test_challenge_state_is_bound_to_the_correct_realm_even_when_account_ids_match(): void
    {
        $manager = PortalUser::create(['name' => 'Manager', 'email' => 'manager@example.test', 'password' => 'manager-password']);
        $user = User::factory()->create(['email' => 'user@example.test', 'password' => 'user-password']);
        $this->assertSame($manager->id, $user->id);
        foreach ([$manager, $user] as $user) {
            app(EnableTwoFactorAuthentication::class)($user);
            $user->forceFill(['two_factor_confirmed_at' => now()])->save();
        }
        $this->post('/management/login', ['email' => $manager->email, 'password' => 'manager-password'])
            ->assertRedirect('/management/two-factor-challenge');
        $this->get('/user/two-factor-challenge')->assertRedirect('/login');
        $this->post('/user/two-factor-challenge', ['recovery_code' => $user->recoveryCodes()[0]])
            ->assertRedirect('/user/two-factor-challenge');
        $this->assertGuest('web');
        $this->assertSame($manager->id, session('login.id'));

        $this->post('/login', ['email' => $user->email, 'password' => 'user-password'])
            ->assertRedirect('/user/two-factor-challenge');
        $this->assertSame($manager->id, session('login.id'));
        $this->assertSame($user->id, session('user.fortify_challenge')['login.id']);
        $code = $user->recoveryCodes()[0];
        $this->post('/user/two-factor-challenge', ['recovery_code' => $code])->assertRedirect('/user');
        $this->assertAuthenticatedAs($user, 'web');
        $this->assertGuest('management');
        $this->assertNotContains($code, $user->fresh()->recoveryCodes());
        $this->assertSame($manager->id, session('login.id'));
        $this->post('/management/two-factor-challenge', ['recovery_code' => $manager->recoveryCodes()[0]])
            ->assertRedirect('/management');
        $this->assertAuthenticatedAs($manager, 'management');
        $this->assertAuthenticatedAs($user, 'web');
    }

    public function test_enrolled_user_with_stale_proof_is_signed_out_without_signing_out_manager(): void
    {
        $user = User::factory()->create();
        app(EnableTwoFactorAuthentication::class)($user);
        $user->forceFill(['two_factor_confirmed_at' => now()])->save();
        $manager = PortalUser::create(['name' => 'Manager', 'email' => 'manager@example.test', 'password' => 'manager-password']);
        $this->actingAs($manager, 'management');
        $this->actingAs($user, 'web')->withSession(['user_mfa_proof' => 'stale']);
        $this->get('/user/security')->assertRedirect('/login');
        $this->assertGuest('web');
        $this->assertAuthenticatedAs($manager, 'management');
    }

    public function test_user_first_factor_cannot_complete_a_management_challenge(): void
    {
        $manager = PortalUser::create(['name' => 'Manager', 'email' => 'manager@example.test', 'password' => 'manager-password']);
        $user = User::factory()->create(['email' => 'user@example.test', 'password' => 'user-password']);
        $this->assertSame($manager->id, $user->id);
        foreach ([$manager, $user] as $user) {
            app(EnableTwoFactorAuthentication::class)($user);
            $user->forceFill(['two_factor_confirmed_at' => now()])->save();
        }

        $this->post('/login', ['email' => $user->email, 'password' => 'user-password'])
            ->assertRedirect('/user/two-factor-challenge');
        $this->get('/management/two-factor-challenge')->assertRedirect('/management/login');
        $this->post('/management/two-factor-challenge', ['recovery_code' => $manager->recoveryCodes()[0]])
            ->assertSessionHasErrors();
        $this->assertGuest('management');
        $this->assertGuest('web');
        $this->assertSame($user->id, session('user.fortify_challenge')['login.id']);
        $this->post('/user/two-factor-challenge', ['recovery_code' => $user->recoveryCodes()[0]])
            ->assertRedirect('/user');
        $this->assertAuthenticatedAs($user, 'web');
        $this->assertGuest('management');
    }

    public function test_user_json_requests_require_authentication_and_mfa_and_are_throttled(): void
    {
        $this->getJson('/user')->assertUnauthorized();
        $user = User::factory()->create(['password' => 'user-password']);
        app(EnableTwoFactorAuthentication::class)($user);
        $user->forceFill(['two_factor_confirmed_at' => now()])->save();
        $this->postJson('/login', ['email' => $user->email, 'password' => 'user-password'])
            ->assertOk()->assertJson(['two_factor' => true]);
        for ($i = 0; $i < 6; $i++) {
            $this->postJson('/user/two-factor-challenge', ['code' => '000000'])->assertUnprocessable();
        }
        $this->postJson('/user/two-factor-challenge', ['code' => '000000'])->assertTooManyRequests();
        $this->assertGuest('web');
    }

    public function test_user_can_complete_an_authenticator_challenge(): void
    {
        $user = User::factory()->create(['password' => 'user-password']);
        app(EnableTwoFactorAuthentication::class)($user);
        $user->forceFill(['two_factor_confirmed_at' => now()])->save();
        $this->post('/login', ['email' => $user->email, 'password' => 'user-password'])
            ->assertRedirect('/user/two-factor-challenge');
        $secret = Fortify::currentEncrypter()->decrypt($user->two_factor_secret);
        $this->post('/user/two-factor-challenge', ['code' => app(Google2FA::class)->getCurrentOtp($secret)])
            ->assertRedirect('/user');
        $this->get('/user')->assertOk();
        $this->assertAuthenticatedAs($user, 'web');
    }

    public function test_stale_user_mfa_proof_returns_json_unauthorized(): void
    {
        $user = User::factory()->create();
        app(EnableTwoFactorAuthentication::class)($user);
        $user->forceFill(['two_factor_confirmed_at' => now()])->save();
        $this->actingAs($user, 'web')->getJson('/user')->assertUnauthorized();
        $this->assertGuest('web');
    }

    public function test_user_login_failures_are_throttled(): void
    {
        $user = User::factory()->create(['password' => 'user-password']);
        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', ['email' => $user->email, 'password' => 'wrong'])->assertSessionHasErrors('email');
        }
        $this->post('/login', ['email' => $user->email, 'password' => 'user-password'])
            ->assertSessionHasErrors('email');
        $this->assertGuest('web');
    }
}
