<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Fortify;
use MM\Aeris\CustomerPortal\Controllers\CustomerMfaChallengeController;
use MM\Aeris\CustomerPortal\Controllers\CustomerMfaController;
use MM\Aeris\CustomerPortal\Controllers\CustomerMfaPolicyController;
use MM\Aeris\CustomerPortal\Middleware\CustomerAuthenticated;
use MM\Aeris\CustomerPortal\Middleware\CustomerPortalEnabled;
use MM\Aeris\CustomerPortal\Models\PortalInvitation;
use MM\Aeris\CustomerPortal\Models\PortalMembership;
use MM\Aeris\CustomerPortal\Models\PortalUser;
use MM\Aeris\CustomerPortal\Services\CustomerMfaPolicy;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Users\Models\User;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class CustomerMfaTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Configure customer access and the MFA integration routes.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.aeris_worker.local_portal_enabled' => true]);
        $settings = PortalSetting::current();
        $settings->forceFill(['customer_portals_enabled' => true])->saveOrFail();
        // Register the integration contract independently of routes owned by the host.
        Route::middleware(['web', CustomerPortalEnabled::class])->prefix('c')->name('customer.')->group(function (): void {
            Route::get('/two-factor-challenge', [CustomerMfaChallengeController::class, 'show'])->name('mfa.challenge');
            Route::post('/two-factor-challenge', [CustomerMfaChallengeController::class, 'verify'])->middleware('throttle:6,1')->name('mfa.verify');
            Route::middleware(CustomerAuthenticated::class)->group(function (): void {
                Route::get('/security/two-factor', [CustomerMfaController::class, 'show'])->name('mfa.show');
                Route::post('/security/two-factor/unlock', [CustomerMfaController::class, 'unlock'])->name('mfa.unlock');
                Route::post('/security/two-factor', [CustomerMfaController::class, 'enable'])->name('mfa.enable');
                Route::post('/security/two-factor/confirm', [CustomerMfaController::class, 'confirm'])->name('mfa.confirm');
                Route::delete('/security/two-factor', [CustomerMfaController::class, 'disable'])->name('mfa.disable');
                Route::post('/security/two-factor/recovery', [CustomerMfaController::class, 'regenerate'])->name('mfa.recovery');
                Route::patch('/organizations/{organization}/mfa', [CustomerMfaPolicyController::class, 'update'])->name('organizations.mfa.update');
                Route::get('/mfa-test/{organization}', fn () => response('accessible'));
            });
        });
    }

    /**
     * Exercise enrollment and recovery login without changing the operator.
     *
     * @return void
     */
    public function test_enrollment_and_recovery_login_preserve_operator_identity(): void
    {
        $operator = User::create(['name' => 'Operator', 'email' => 'operator@example.test', 'password' => 'operator-password']);
        $user = $this->customer();
        $this->actingAs($operator, 'web');
        $this->post('/c/login', ['email' => $user->email, 'password' => 'customer-password'])->assertRedirect('/c');
        $this->get('/c/security/two-factor')->assertOk()->assertSee('Confirm your password');
        $this->post('/c/security/two-factor')->assertForbidden();
        $this->post('/c/security/two-factor/unlock', ['current_password' => 'wrong'])->assertSessionHasErrors('current_password');
        $this->post('/c/security/two-factor/unlock', ['current_password' => 'customer-password'])->assertRedirect();
        $this->post('/c/security/two-factor')->assertRedirect();
        $user->refresh();
        $this->assertFalse($user->hasEnabledTwoFactorAuthentication());
        $this->get('/c/security/two-factor')->assertOk()->assertSee('<details>', false)->assertSee('Setup key');
        $this->post('/c/security/two-factor/confirm', ['code' => '000000'])->assertSessionHasErrors('code');
        $secret = Fortify::currentEncrypter()->decrypt($user->two_factor_secret);
        $this->post('/c/security/two-factor/confirm', ['code' => app(Google2FA::class)->getCurrentOtp($secret)])->assertRedirect();
        $user->refresh();
        $this->assertTrue($user->hasEnabledTwoFactorAuthentication());
        $recovery = $user->recoveryCodes()[0];
        $this->withSession(['customer_mfa_manage_until' => null])->get('/c/security/two-factor')
            ->assertOk()->assertDontSee($recovery)->assertDontSee($secret);
        $this->post('/c/logout')->assertRedirect('/c/login');
        $this->assertAuthenticatedAs($operator, 'web');
        $this->post('/c/login', ['email' => $user->email, 'password' => 'customer-password'])->assertRedirect('/c/two-factor-challenge');
        $this->assertGuest('customer');
        $this->get('/c/two-factor-challenge')->assertOk()
            ->assertDontSee('name="recovery_code"', false)
            ->assertSee('href="'.route('customer.mfa.recovery-challenge').'"', false);
        $this->get('/c/two-factor-challenge/recovery')->assertOk()
            ->assertSee('name="recovery_code"', false)->assertDontSee('name="code"', false);
        $this->from('/c/two-factor-challenge/recovery')->post('/c/two-factor-challenge', ['recovery_code' => 'invalid'])
            ->assertRedirect('/c/two-factor-challenge/recovery')->assertSessionHasErrors('recovery_code');
        $this->post('/c/two-factor-challenge', ['recovery_code' => $recovery])->assertRedirect('/c');
        $this->assertAuthenticatedAs($user, 'customer');
        $this->assertAuthenticatedAs($operator, 'web');
        $this->assertNotContains($recovery, $user->fresh()->recoveryCodes());
        $this->post('/c/logout');
        $this->post('/c/login', ['email' => $user->email, 'password' => 'customer-password']);
        $this->post('/c/two-factor-challenge', ['recovery_code' => $recovery])->assertSessionHasErrors();
        $this->post('/c/logout');
        $this->get('/c/two-factor-challenge/recovery')->assertRedirect('/c/login');
    }

    /**
     * Recheck policy across overlapping memberships and existing sessions.
     *
     * @return void
     */
    public function test_existing_sessions_and_overlapping_organizations_enforce_policy(): void
    {
        $user = $this->customer();
        $optional = Organization::create(['name' => 'Optional', 'slug' => 'optional']);
        $required = Organization::create(['name' => 'Required', 'slug' => 'required']);
        foreach ([$optional, $required] as $org) {
            PortalMembership::create(['portal_user_id' => $user->id, 'organization_id' => $org->id, 'role' => 'owner']);
        }
        $this->post('/c/login', ['email' => $user->email, 'password' => 'customer-password']);
        $this->get('/c/mfa-test/'.$required->id)->assertOk();
        $required->forceFill(['require_customer_mfa' => true])->saveOrFail();
        $this->get('/c/mfa-test/'.$required->id)->assertRedirect('/c/security/two-factor');
        $this->get('/c/mfa-test/'.$optional->id)->assertOk();
        $ids = app(CustomerMfaPolicy::class)->accessibleOrganizationIds(request())->pluck('organization_id')->all();
        $this->assertContains($optional->id, $ids);
        $this->assertNotContains($required->id, $ids);
        $this->post('/c/security/two-factor/unlock', ['current_password' => 'customer-password']);
        $this->post('/c/security/two-factor');
        $user->refresh();
        $secret = Fortify::currentEncrypter()->decrypt($user->two_factor_secret);
        $this->post('/c/security/two-factor/confirm', ['code' => app(Google2FA::class)->getCurrentOtp($secret)]);
        $this->get('/c/mfa-test/'.$required->id)->assertOk();
        $this->delete('/c/security/two-factor')->assertForbidden();
        $this->withSession(['customer_mfa_proof' => 'stale'])->get('/c/mfa-test/'.$optional->id)
            ->assertRedirect('/c/two-factor-challenge');
    }

    /**
     * Require owner authorization and bind a challenge to current credentials.
     *
     * @return void
     */
    public function test_policy_is_owner_only_and_challenge_is_bound_to_customer_credentials(): void
    {
        $user = $this->customer();
        $org = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $membership = PortalMembership::create(['portal_user_id' => $user->id, 'organization_id' => $org->id, 'role' => 'reader']);
        $this->post('/c/login', ['email' => $user->email, 'password' => 'customer-password']);
        $this->patch('/c/organizations/'.$org->id.'/mfa', ['require_customer_mfa' => 1, 'current_password' => 'customer-password'])->assertForbidden();
        $membership->update(['role' => 'owner']);
        $this->patch('/c/organizations/'.$org->id.'/mfa', ['require_customer_mfa' => 1, 'current_password' => 'wrong'])->assertSessionHasErrors('current_password');
        $this->patch('/c/organizations/'.$org->id.'/mfa', ['require_customer_mfa' => 1, 'current_password' => 'customer-password'])->assertRedirect();
        $this->assertTrue((bool) $org->fresh()->require_customer_mfa);
        $this->post('/c/logout');
        app(EnableTwoFactorAuthentication::class)($user);
        $user->forceFill(['two_factor_confirmed_at' => now()])->saveOrFail();
        $recovery = $user->recoveryCodes()[0];
        $this->post('/c/login', ['email' => $user->email, 'password' => 'customer-password'])->assertRedirect('/c/two-factor-challenge');
        $user->forceFill(['password' => 'different-password'])->saveOrFail();
        $this->post('/c/two-factor-challenge', ['recovery_code' => $recovery])->assertRedirect('/c/login');
        $this->assertGuest('customer');
        $this->assertContains($recovery, $user->fresh()->recoveryCodes());
    }

    /**
     * Reject replaced recovery codes and expired challenges.
     *
     * @return void
     */
    public function test_recovery_regeneration_revokes_old_codes_and_expired_challenges(): void
    {
        $user = $this->customer();
        app(EnableTwoFactorAuthentication::class)($user);
        $user->forceFill(['two_factor_confirmed_at' => now()])->saveOrFail();
        $oldCode = $user->recoveryCodes()[0];
        $this->post('/c/login', ['email' => $user->email, 'password' => 'customer-password']);
        $this->post('/c/two-factor-challenge', ['recovery_code' => $oldCode])->assertRedirect('/c');
        $this->post('/c/security/two-factor/unlock', ['current_password' => 'customer-password']);
        $before = $user->fresh()->recoveryCodes();
        $this->post('/c/security/two-factor/recovery')->assertRedirect();
        $after = $user->fresh()->recoveryCodes();
        $this->assertEmpty(array_intersect($before, $after));
        $this->post('/c/logout');
        $this->post('/c/login', ['email' => $user->email, 'password' => 'customer-password']);
        $this->post('/c/two-factor-challenge', ['recovery_code' => $before[0]])->assertSessionHasErrors('recovery_code');
        $pending = session('customer_mfa_pending');
        $pending['expires'] = time() - 1;
        $this->withSession(['customer_mfa_pending' => $pending])
            ->post('/c/two-factor-challenge', ['recovery_code' => $after[0]])->assertRedirect('/c/login');
        $this->assertContains($after[0], $user->fresh()->recoveryCodes());
    }

    /**
     * An already signed-in customer must challenge before consuming an invitation.
     *
     * @return void
     */
    public function test_invitation_survives_a_stale_session_challenge_without_affecting_operator(): void
    {
        $user = $this->customer();
        $operator = User::create(['name' => 'Operator', 'email' => 'operator@example.test', 'password' => 'operator-password']);
        $org = Organization::create(['name' => 'Inviting', 'slug' => 'inviting']);
        $owner = PortalUser::create(['name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'customer-password']);
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $owner->id, 'role' => 'owner']);
        $token = str_repeat('a', 64);
        $invite = PortalInvitation::create(['organization_id' => $org->id, 'invited_by' => $owner->id, 'email' => $user->email,
            'role' => 'reader', 'site_ids' => [], 'token_hash' => hash('sha256', $token), 'expires_at' => now()->addHour()]);
        $this->actingAs($operator, 'web');
        $this->post('/c/login', ['email' => $user->email, 'password' => 'customer-password']);
        app(EnableTwoFactorAuthentication::class)($user);
        $user->forceFill(['two_factor_confirmed_at' => now()])->saveOrFail();
        $code = $user->recoveryCodes()[0];

        $this->post('/c/invitations/'.$token)->assertRedirect('/c/two-factor-challenge');
        $this->assertNull($invite->fresh()->accepted_at);
        $this->assertNotSame($token, session('customer_invitation_return.token'));
        $this->assertDatabaseMissing('portal_memberships', ['organization_id' => $org->id, 'portal_user_id' => $user->id]);
        $this->assertGuest('customer');
        $this->assertAuthenticatedAs($operator, 'web');
        $this->get('/c/two-factor-challenge')->assertOk()->assertSee('class="auth-main"', false)
            ->assertSee('href="'.route('customer.organizations.index').'"', false)->assertDontSee('aria-label="Customer navigation"', false);
        $this->post('/c/two-factor-challenge', ['recovery_code' => 'wrong'])->assertSessionHasErrors();
        $this->assertNull($invite->fresh()->accepted_at);
        $this->post('/c/two-factor-challenge', ['recovery_code' => $code])
            ->assertRedirect('/c/invitations/'.$token)->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertAuthenticatedAs($operator, 'web');
        $this->get('/c/invitations/'.$token)->assertOk();
        $this->post('/c/invitations/'.$token)->assertRedirect('/c/organizations/'.$org->id);
        $this->assertNotNull($invite->fresh()->accepted_at);
        $this->assertDatabaseHas('portal_memberships', ['organization_id' => $org->id, 'portal_user_id' => $user->id]);
        $this->get('/c/invitations/'.$token)->assertNotFound();
    }

    /**
     * A guest's link survives authentication but is never redirected to another account.
     *
     * @return void
     */
    public function test_guest_invitation_return_is_bound_to_the_invited_customer(): void
    {
        $user = $this->customer();
        $other = PortalUser::create(['name' => 'Other', 'email' => 'other@example.test', 'password' => 'customer-password']);
        $org = Organization::create(['name' => 'Inviting', 'slug' => 'inviting']);
        $token = str_repeat('b', 64);
        PortalInvitation::create(['organization_id' => $org->id, 'email' => $user->email, 'role' => 'reader',
            'site_ids' => [], 'token_hash' => hash('sha256', $token), 'expires_at' => now()->addHour()]);

        $this->get('/c/invitations/'.$token)->assertOk();
        $this->post('/c/login', ['email' => $other->email, 'password' => 'customer-password'])->assertRedirect('/c');
        $this->post('/c/logout');
        $this->post('/c/login', ['email' => $user->email, 'password' => 'customer-password'])
            ->assertRedirect('/c/invitations/'.$token);
    }

    /**
     * A password reset revokes the old session without consuming its invitation.
     *
     * @return void
     */
    public function test_invitation_survives_revoked_customer_session(): void
    {
        $user = $this->customer();
        $operator = User::create(['name' => 'Operator', 'email' => 'operator@example.test', 'password' => 'operator-password']);
        $org = Organization::create(['name' => 'Inviting', 'slug' => 'inviting']);
        $token = str_repeat('c', 64);
        $invite = PortalInvitation::create(['organization_id' => $org->id, 'email' => $user->email, 'role' => 'reader',
            'site_ids' => [], 'token_hash' => hash('sha256', $token), 'expires_at' => now()->addHour()]);
        $this->actingAs($operator, 'web');
        $this->post('/c/login', ['email' => $user->email, 'password' => 'customer-password']);
        $user->forceFill(['password' => 'new-customer-password'])->saveOrFail();
        $this->post('/c/invitations/'.$token)->assertRedirect('/c/login');
        $this->assertNull($invite->fresh()->accepted_at);
        $this->assertGuest('customer');
        $this->assertAuthenticatedAs($operator, 'web');
        $this->post('/c/login', ['email' => $user->email, 'password' => 'new-customer-password'])
            ->assertRedirect('/c/invitations/'.$token);
    }

    /**
     * Create a verified customer for authentication tests.
     *
     * @return PortalUser
     */
    private function customer(): PortalUser
    {
        $user = PortalUser::create(['name' => 'Customer', 'email' => 'customer@example.test', 'password' => 'customer-password']);
        $user->forceFill(['email_verified_at' => now()])->saveOrFail();

        return $user;
    }
}
