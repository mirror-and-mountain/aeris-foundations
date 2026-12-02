<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use MM\Aeris\Mail\OrganizationInvitationMail;
use MM\Aeris\Models\Organization;
use MM\Aeris\Models\OrganizationInvitation;
use MM\Aeris\Models\Site;
use MM\Aeris\Models\User;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class OrganizationInvitationTest extends TestCase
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

    public function test_management_creates_a_user_with_a_membership_without_sending_email(): void
    {
        Mail::fake();
        $this->signInManager();
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $path = "/management/organizations/{$organization->id}/members";
        $data = ['name' => 'User', 'email' => 'User@Example.test', 'role' => 'owner',
            'password' => 'initial-password', 'password_confirmation' => 'initial-password'];
        $this->post($path, $data)->assertRedirect('/management/confirm-password');
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->get("/management/organizations/{$organization->id}/people/add")->assertOk()->assertSee('Create a user account')->assertSee('Invite a user');
        $this->post($path, $data)->assertRedirect()->assertSessionHas('status');
        $user = User::where('email', 'user@example.test')->firstOrFail();
        $this->assertNull($user->email_verified_at);
        $this->assertTrue(Hash::check('initial-password', $user->password));
        $this->assertSame('owner', $user->organizations()->firstOrFail()->pivot->role->value);
        $this->assertDatabaseCount('organization_invitations', 0);
        Mail::assertNothingSent();
        $this->post($path, $data)->assertSessionHasErrors('email');
        $this->assertSame(1, User::count());
    }

    public function test_super_admin_can_add_an_existing_user_without_changing_other_memberships(): void
    {
        Mail::fake();
        $this->signInManager();
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $user = User::factory()->unverified()->create(['email' => 'user@example.test']);
        $user->organizations()->attach($other, ['role' => 'owner']);
        $path = "/management/organizations/{$organization->id}/existing-members";
        $data = ['user_email' => 'USER@example.test', 'user_role' => 'member'];
        $this->post($path, $data)->assertRedirect('/management/confirm-password');
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->get("/management/organizations/{$organization->id}/people/add")->assertOk()->assertSee('Add an existing user');
        $this->post($path, $data)->assertRedirect()->assertSessionHas('status');
        $this->assertSame('member', $user->organizations()->whereKey($organization->id)->firstOrFail()->pivot->role->value);
        $this->assertSame('owner', $user->organizations()->whereKey($other->id)->firstOrFail()->pivot->role->value);
        $this->assertNull($user->fresh()->email_verified_at);
        $this->post($path, ['user_email' => $user->email, 'user_role' => 'owner'])->assertSessionHasErrors('user_email');
        $this->assertSame('member', $user->organizations()->whereKey($organization->id)->firstOrFail()->pivot->role->value);
        $this->post($path, ['user_email' => 'missing@example.test', 'user_role' => 'member'])->assertSessionHasErrors('user_email');
        $this->post($path, ['user_email' => $user->email, 'user_role' => 'invalid'])->assertSessionHasErrors('user_role');
        Mail::assertNothingSent();
        config(['aeris.users_enabled' => false]);
        $this->post($path, $data)->assertNotFound();
    }

    public function test_direct_association_rejects_case_insensitive_duplicate_accounts(): void
    {
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        User::factory()->create(['email' => 'user@example.test']);
        User::factory()->create(['email' => 'USER@example.test']);
        $this->post("/management/organizations/{$organization->id}/existing-members", [
            'user_email' => 'user@example.test', 'user_role' => 'member',
        ])->assertSessionHasErrors('user_email');
        $this->assertFalse($organization->users()->exists());
    }

    public function test_only_organization_owners_can_create_users_and_membership_is_scoped(): void
    {
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $owner = User::factory()->create();
        $admin = User::factory()->create();
        $viewer = User::factory()->create();
        $organization->users()->attach($owner, ['role' => 'owner']);
        $organization->users()->attach($admin, ['role' => 'admin']);
        $organization->users()->attach($viewer, ['role' => 'viewer']);
        $data = ['name' => 'New user', 'email' => 'new@example.test', 'role' => 'admin',
            'password' => 'initial-password', 'password_confirmation' => 'initial-password'];
        $path = "/user/organizations/{$organization->id}/members";
        $this->actingAs($owner, 'web')->post($path, $data)->assertRedirect('/user/confirm-password');
        $this->withSession(['user.password_confirmed_at' => time()]);
        $this->get($path.'/add')->assertOk()->assertSee('Create a user account')->assertSee('Invite a user');
        $this->get($path.'?member_role=viewer')->assertOk()->assertSee($viewer->email)->assertDontSee($owner->email);
        $this->post("/user/organizations/{$other->id}/members", $data)->assertNotFound();
        $this->actingAs($admin, 'web')->get($path)->assertOk()->assertDontSee('Create a user account');
        $this->post($path, $data)->assertForbidden();
        $this->actingAs($viewer, 'web')->post($path, $data)->assertForbidden();
        $this->actingAs($owner, 'web');
        $organization->update(['require_mfa' => true]);
        $this->post($path, $data)->assertForbidden();
        $organization->update(['require_mfa' => false]);
        $this->post($path, $data)->assertRedirect()->assertSessionHas('status');
        $user = User::where('email', 'new@example.test')->firstOrFail();
        $this->assertSame('admin', $user->organizations()->firstOrFail()->pivot->role->value);
        $this->assertSame(1, $user->organizations()->count());
        $this->assertSame($organization->id, $user->organizations()->firstOrFail()->id);
    }

    public function test_direct_user_creation_rejects_bad_inputs_and_case_insensitive_existing_email(): void
    {
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $existing = User::factory()->create(['email' => 'Existing@Example.test']);
        $data = ['name' => 'New', 'email' => 'existing@example.test', 'role' => 'member',
            'password' => 'initial-password', 'password_confirmation' => 'initial-password'];
        $path = "/management/organizations/{$organization->id}/members";
        $this->post($path, $data)->assertSessionHasErrors('email');
        $this->assertFalse($existing->organizations()->exists());
        $this->post($path, array_replace($data, ['email' => 'new@example.test', 'role' => 'invalid', 'password' => 'short']))
            ->assertSessionHasErrors(['role', 'password']);
        $longPassword = str_repeat('a', 73);
        $this->post($path, array_replace($data, ['email' => 'new@example.test', 'password' => $longPassword, 'password_confirmation' => $longPassword]))
            ->assertSessionHasErrors('password');
        $nullPassword = "initial-\0password";
        $this->post($path, array_replace($data, ['email' => 'new@example.test', 'password' => $nullPassword, 'password_confirmation' => $nullPassword]))
            ->assertSessionHasErrors('password');
        $this->assertNull(session('_old_input.password'));
        $this->assertNull(session('_old_input.password_confirmation'));
        config(['aeris.users_enabled' => false]);
        $this->post($path, $data)->assertNotFound();
        $this->assertSame(1, User::count());
    }

    public function test_directly_created_user_can_sign_in_and_change_their_password(): void
    {
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $this->post("/management/organizations/{$organization->id}/members", [
            'name' => 'User', 'email' => 'user@example.test', 'role' => 'viewer',
            'password' => 'initial-password', 'password_confirmation' => 'initial-password',
        ])->assertRedirect();
        $this->post('/login', ['email' => 'user@example.test', 'password' => 'initial-password'])->assertRedirect('/user');
        $user = User::where('email', 'user@example.test')->firstOrFail();
        $this->get("/user/organizations/{$organization->id}")->assertOk();
        $this->withSession(['user.password_confirmed_at' => time()]);
        $path = '/user/security/password';
        $data = ['current_password' => 'wrong', 'password' => 'replacement-password', 'password_confirmation' => 'replacement-password'];
        $this->put($path, $data)->assertSessionHasErrors('current_password');
        $this->assertTrue(Hash::check('initial-password', $user->fresh()->password));
        $data['current_password'] = 'initial-password';
        $this->put($path, ['current_password' => 'initial-password', 'password' => str_repeat('a', 73), 'password_confirmation' => str_repeat('a', 73)])
            ->assertSessionHasErrors('password');
        $this->put($path, ['current_password' => 'initial-password', 'password' => "initial-\0password", 'password_confirmation' => "initial-\0password"])
            ->assertSessionHasErrors('password');
        $this->put($path, $data)->assertRedirect('/user/security')->assertSessionHas('status');
        $this->assertTrue(Hash::check('replacement-password', $user->fresh()->password));
        $this->assertNull(session('user.password_confirmed_at'));
        $this->post('/user/logout');
        $this->post('/login', ['email' => $user->email, 'password' => 'replacement-password'])->assertRedirect('/user');
    }

    public function test_manager_sends_a_hashed_single_use_invitation_for_a_new_user(): void
    {
        Mail::fake();
        config(['mail.default' => 'smtp']);
        $this->signInManager();
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->post("/management/organizations/{$organization->id}/invitations", [
            'email' => 'User@example.test', 'role' => 'member',
        ])->assertRedirect();
        $invitation = OrganizationInvitation::firstOrFail();
        $token = null;
        Mail::assertSent(OrganizationInvitationMail::class, function ($mail) use (&$token): bool {
            $token = parse_url($mail->invitationUrl, PHP_URL_FRAGMENT);

            return $mail->hasTo('User@example.test');
        });
        $this->assertIsString($token);
        $this->assertSame(hash('sha256', $token), $invitation->token_hash);
        $this->assertSame('user@example.test', $invitation->email);
        $this->get('/user/invitation')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->post('/user/invitation', [
            'token' => $token, 'name' => 'User', 'password' => 'a-strong-password', 'password_confirmation' => 'a-strong-password',
        ])->assertRedirect('/login');
        $user = User::where('email', 'user@example.test')->firstOrFail();
        $this->assertNotNull($user->email_verified_at);
        $this->assertSame('member', $user->organizations()->firstOrFail()->pivot->role->value);
        $this->assertNotNull($invitation->fresh()->accepted_at);
        $this->post('/user/invitation', [
            'token' => $token, 'name' => 'User', 'password' => 'a-strong-password', 'password_confirmation' => 'a-strong-password',
        ])->assertNotFound();
    }

    public function test_existing_user_must_sign_in_with_matching_verified_account_and_role_is_not_overwritten(): void
    {
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $user = User::factory()->create(['email' => 'user@example.test']);
        $user->organizations()->attach($organization, ['role' => 'owner']);
        $other = User::factory()->create();
        $token = str_repeat('a', 64);
        $invitation = OrganizationInvitation::create([
            'organization_id' => $organization->id, 'email' => $user->email, 'role' => 'viewer',
            'token_hash' => hash('sha256', $token), 'expires_at' => now()->addHour(),
        ]);
        $this->post('/user/invitation', [
            'token' => $token, 'name' => 'Attacker', 'password' => 'a-strong-password', 'password_confirmation' => 'a-strong-password',
        ])->assertForbidden();
        $this->actingAs($other, 'web')->post('/user/invitation', ['token' => $token])->assertForbidden();
        $this->actingAs($user, 'web')->post('/user/invitation', ['token' => $token])->assertRedirect('/user');
        $this->assertSame('owner', $user->organizations()->firstOrFail()->pivot->role->value);
        $this->assertNotNull($invitation->fresh()->accepted_at);
    }

    public function test_existing_account_invitation_rejects_unverified_and_mfa_unproven_sessions(): void
    {
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $user = User::factory()->unverified()->create();
        $token = str_repeat('d', 64);
        $invitation = OrganizationInvitation::create([
            'organization_id' => $organization->id, 'email' => $user->email, 'role' => 'member',
            'token_hash' => hash('sha256', $token), 'expires_at' => now()->addHour(),
        ]);
        $this->actingAs($user, 'web')->post('/user/invitation', ['token' => $token])->assertForbidden();
        $user->forceFill(['email_verified_at' => now()])->save();
        app(EnableTwoFactorAuthentication::class)($user);
        $user->forceFill(['two_factor_confirmed_at' => now()])->save();
        $this->post('/user/invitation', ['token' => $token])->assertForbidden();
        $this->assertNull($invitation->fresh()->accepted_at);
        $this->assertFalse($user->organizations()->exists());
        $this->withSession(['user_mfa_proof' => $user->mfaSessionProof()])
            ->post('/user/invitation', ['token' => $token])->assertRedirect('/user');
        $this->assertTrue($user->organizations()->whereKey($organization->id)->exists());
    }

    public function test_invitation_rechecks_verification_after_an_email_change(): void
    {
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $user = User::factory()->create(['email_verified_at' => now()]);
        $token = str_repeat('e', 64);
        $invitation = OrganizationInvitation::create([
            'organization_id' => $organization->id, 'email' => 'changed@example.test', 'role' => 'member',
            'token_hash' => hash('sha256', $token), 'expires_at' => now()->addHour(),
        ]);
        $this->actingAs($user, 'web');
        User::query()->whereKey($user->id)->update(['email' => 'changed@example.test', 'email_verified_at' => null]);

        $this->post('/user/invitation', ['token' => $token])->assertForbidden();
        $this->assertNull($invitation->fresh()->accepted_at);
    }

    public function test_expired_revoked_and_invalid_invitations_cannot_be_used(): void
    {
        $this->signInManager();
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $token = str_repeat('b', 64);
        $invitation = OrganizationInvitation::create([
            'organization_id' => $organization->id, 'email' => 'user@example.test', 'role' => 'member',
            'token_hash' => hash('sha256', $token), 'expires_at' => now()->subSecond(),
        ]);
        $data = ['token' => $token, 'name' => 'User', 'password' => 'a-strong-password', 'password_confirmation' => 'a-strong-password'];
        $this->post('/user/invitation', $data)->assertNotFound();
        $invitation->update(['expires_at' => now()->addHour()]);
        $this->withSession(['auth.password_confirmed_at' => time()])
            ->delete("/management/organizations/{$organization->id}/invitations/{$invitation->id}")->assertRedirect();
        $this->post('/user/invitation', $data)->assertNotFound();
        $this->post('/user/invitation', array_merge($data, ['token' => 'invalid']))->assertNotFound();
        $this->assertDatabaseCount('users', 0);
    }

    public function test_invitation_errors_do_not_flash_token_or_password_and_logging_transport_is_refused(): void
    {
        $this->signInManager();
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        config(['mail.default' => 'log']);
        $this->withSession(['auth.password_confirmed_at' => time()])
            ->post("/management/organizations/{$organization->id}/invitations", ['email' => 'user@example.test', 'role' => 'member'])
            ->assertSessionHasErrors('email');
        $this->assertDatabaseCount('organization_invitations', 0);
        $token = str_repeat('c', 64);
        $this->post('/user/invitation', ['token' => $token, 'name' => '', 'password' => 'short'])
            ->assertStatus(422)->assertDontSee($token)->assertDontSee('value="short"');
        $this->assertNotSame($token, session('_old_input.token'));
    }

    public function test_organization_site_access_requires_membership_and_organization_mfa(): void
    {
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example', 'require_mfa' => true]);
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $site = new Site(['title' => 'Private site', 'slug' => 'private']);
        $organization->sites()->save($site);
        $site->environments()->create(['name' => 'development', 'status' => 'ready']);
        $otherSite = $other->sites()->create(['title' => 'Other site', 'slug' => 'other-site']);
        $user = User::factory()->create();
        $user->organizations()->attach($organization, ['role' => 'viewer']);
        $this->actingAs($user, 'web');
        $this->get("/user/organizations/{$other->id}")->assertNotFound();
        $this->get("/user/organizations/{$organization->id}")->assertOk()->assertSee('Two-factor authentication required')->assertDontSee('Private site');
        $this->get("/user/organizations/{$organization->id}/sites/{$site->id}")->assertOk()
            ->assertSee('Two-factor authentication required')->assertDontSee('Private site');
        app(EnableTwoFactorAuthentication::class)($user);
        $user->forceFill(['two_factor_confirmed_at' => now()])->save();
        $this->withSession(['user_mfa_proof' => $user->mfaSessionProof(), 'user.password_confirmed_at' => time()]);
        $this->get("/user/organizations/{$organization->id}")->assertOk()->assertSee('Private site')->assertSee('Development');
        $this->get("/user/organizations/{$organization->id}/sites/{$site->id}")->assertOk()
            ->assertSee('Environments')->assertDontSee('<h2>Site record</h2>', false)->assertSee('Private site')->assertSee('Development');
        $this->get("/user/organizations/{$organization->id}/sites/{$otherSite->id}")->assertNotFound();
        $this->get("/user/organizations/{$other->id}/sites/{$otherSite->id}")->assertNotFound();
        $this->delete('/user/security/two-factor')->assertForbidden();
    }

    public function test_organization_administrators_are_scoped_and_cannot_grant_privileged_roles(): void
    {
        Mail::fake();
        config(['mail.default' => 'smtp']);
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $admin = User::factory()->create(['password' => 'user-password']);
        $admin->organizations()->attach($organization, ['role' => 'admin']);
        $this->actingAs($admin, 'web');
        $this->get("/user/organizations/{$organization->id}/members")->assertRedirect('/user/confirm-password');
        $this->post('/user/confirm-password', ['password' => 'user-password'])
            ->assertRedirect("/user/organizations/{$organization->id}/members");
        $this->get("/user/organizations/{$organization->id}/members")->assertOk();
        $this->get("/user/organizations/{$organization->id}/members/add")->assertForbidden();
        $this->get("/user/organizations/{$other->id}/members")->assertNotFound();
        $this->get("/user/organizations/{$other->id}/members/add")->assertNotFound();
        $this->post("/user/organizations/{$organization->id}/invitations", ['email' => 'new@example.test', 'role' => 'owner'])
            ->assertForbidden();
        $this->post("/user/organizations/{$organization->id}/invitations", ['email' => 'new@example.test', 'role' => 'member'])
            ->assertForbidden();
        $this->assertDatabaseMissing('organization_invitations', ['organization_id' => $organization->id, 'email' => 'new@example.test']);
        $this->put("/user/organizations/{$organization->id}/security", ['require_mfa' => 1])->assertSessionHasErrors('require_mfa');
        $this->assertFalse($organization->fresh()->require_mfa);
    }

    public function test_viewer_cannot_manage_members_and_admin_cannot_revoke_owner_invitation(): void
    {
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $viewer = User::factory()->create();
        $admin = User::factory()->create();
        $viewer->organizations()->attach($organization, ['role' => 'viewer']);
        $admin->organizations()->attach($organization, ['role' => 'admin']);
        $invitation = OrganizationInvitation::create([
            'organization_id' => $organization->id, 'email' => 'owner@example.test', 'role' => 'owner',
            'token_hash' => hash('sha256', str_repeat('e', 64)), 'expires_at' => now()->addHour(),
        ]);
        $this->actingAs($viewer, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $this->get("/user/organizations/{$organization->id}/members")->assertForbidden();
        $this->get("/user/organizations/{$organization->id}/members/add")->assertForbidden();
        $this->put("/user/organizations/{$organization->id}/security", ['require_mfa' => 0])->assertForbidden();
        $this->actingAs($admin, 'web')
            ->delete("/user/organizations/{$organization->id}/invitations/{$invitation->id}")->assertForbidden();
        $this->assertDatabaseHas('organization_invitations', ['id' => $invitation->id]);
    }

    public function test_member_changes_are_role_scoped_and_preserve_the_last_owner(): void
    {
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $owner = User::factory()->create();
        $admin = User::factory()->create();
        $viewer = User::factory()->create();
        $owner->organizations()->attach($organization, ['role' => 'owner']);
        $admin->organizations()->attach($organization, ['role' => 'admin']);
        $viewer->organizations()->attach($organization, ['role' => 'viewer']);
        $this->actingAs($admin, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $path = "/user/organizations/{$organization->id}/members/";
        $this->put($path.$owner->id, ['role' => 'remove'])->assertForbidden();
        $this->put($path.$viewer->id, ['role' => 'admin'])->assertForbidden();
        $this->put($path.$viewer->id, ['role' => 'member'])->assertForbidden();
        $this->assertSame('viewer', $viewer->organizations()->firstOrFail()->pivot->role->value);
        $this->actingAs($owner, 'web');
        $this->put($path.$owner->id, ['role' => 'remove'])->assertSessionHasErrors('role');
        $this->put($path.$admin->id, ['role' => 'owner'])->assertRedirect('/user');
        $this->put($path.$owner->id, ['role' => 'viewer'])->assertRedirect('/user');
        $this->assertSame('viewer', $owner->organizations()->firstOrFail()->pivot->role->value);
        $this->assertSame('owner', $admin->organizations()->firstOrFail()->pivot->role->value);
    }

    public function test_removing_a_member_preserves_their_independent_account(): void
    {
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $owner = User::factory()->create();
        $last = User::factory()->create();
        $shared = User::factory()->create();
        $owner->organizations()->attach($organization, ['role' => 'owner']);
        $last->organizations()->attach($organization, ['role' => 'member']);
        $last->socialAccounts()->create(['provider' => 'github', 'provider_id' => 'external-id']);
        $shared->organizations()->attach($organization, ['role' => 'member']);
        $shared->organizations()->attach($other, ['role' => 'viewer']);
        $this->actingAs($owner, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $path = "/user/organizations/{$organization->id}/members/";

        $this->put($path.$last->id, ['role' => 'remove', 'delete_last_account' => 1])->assertSessionHasErrors('delete_last_account');
        $this->put($path.$shared->id, ['role' => 'remove'])->assertRedirect('/user');
        $this->assertDatabaseHas('users', ['id' => $shared->id]);
        $this->assertTrue($shared->organizations()->whereKey($other->id)->exists());
        $this->put($path.$last->id, ['role' => 'remove'])->assertRedirect('/user');
        $this->assertDatabaseHas('users', ['id' => $last->id]);
        $this->assertFalse($last->organizations()->exists());
        $this->assertDatabaseHas('user_social_accounts', ['user_id' => $last->id]);
    }

    public function test_owner_removing_their_last_membership_keeps_their_account(): void
    {
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $owner = User::factory()->create();
        $otherOwner = User::factory()->create();
        $owner->organizations()->attach($organization, ['role' => 'owner']);
        $otherOwner->organizations()->attach($organization, ['role' => 'owner']);
        $this->actingAs($owner, 'web')->withSession(['user.password_confirmed_at' => time()])
            ->put("/user/organizations/{$organization->id}/members/{$owner->id}", ['role' => 'remove'])
            ->assertRedirect('/user');
        $this->assertDatabaseHas('users', ['id' => $owner->id]);
        $this->assertAuthenticatedAs($owner, 'web');
    }
}
