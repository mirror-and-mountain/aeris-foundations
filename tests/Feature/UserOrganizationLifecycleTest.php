<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use MM\Aeris\Mail\UserEmailVerificationMail;
use MM\Aeris\Models\Organization;
use MM\Aeris\Models\User;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class UserOrganizationLifecycleTest extends TestCase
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
            'aeris.user_organization_creation_enabled' => true,
        ]);
    }

    public function test_verified_user_creates_an_organization_as_owner(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user, 'web')->get('/user/organizations/create')->assertRedirect('/user/confirm-password');
        $this->withSession(['user.password_confirmed_at' => time()]);
        $this->get('/user/organizations/create')->assertOk()->assertSee('Create an organization');
        $this->post('/user/organizations', ['name' => 'Example', 'slug' => 'example'])->assertRedirect();
        $organization = Organization::where('slug', 'example')->firstOrFail();
        $this->assertSame('owner', $user->organizations()->firstOrFail()->pivot->role->value);
        $this->assertSame('Example', $organization->name);
        $this->post('/user/organizations', ['name' => 'Duplicate', 'slug' => 'example'])->assertSessionHasErrors('slug');
    }

    public function test_independent_user_can_register_verify_email_and_create_an_organization(): void
    {
        Mail::fake();
        config(['mail.default' => 'smtp']);
        $this->get('/register')->assertOk()->assertSee('Create an account');
        $this->post('/register', ['name' => 'New user', 'email' => 'USER@example.test',
            'password' => 'initial-password', 'password_confirmation' => 'initial-password'])->assertRedirect('/login');
        $user = User::where('email', 'user@example.test')->firstOrFail();
        $this->assertFalse($user->organizations()->exists());
        $this->assertNull($user->email_verified_at);
        $this->post('/login', ['email' => $user->email, 'password' => 'initial-password'])->assertRedirect('/user');
        $this->get('/user')->assertOk()->assertSee('Send verification email');
        $this->post('/user/email/verification')->assertSessionHas('status');
        $url = null;
        Mail::assertSent(UserEmailVerificationMail::class, function ($mail) use (&$url): bool {
            $url = $mail->verificationUrl;

            return $mail->hasTo('user@example.test');
        });
        $this->assertIsString($url);
        $other = User::factory()->create();
        $this->actingAs($other, 'web')->get($url)->assertForbidden();
        $this->actingAs($user, 'web')->get($url.'&tampered=1')->assertForbidden();
        $this->get($url)->assertRedirect('/user')->assertHeader('Cache-Control', 'no-store, private');
        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->withSession(['user.password_confirmed_at' => time()])
            ->post('/user/organizations', ['name' => 'My organization', 'slug' => 'my-organization'])->assertRedirect();
        $this->assertSame('owner', $user->organizations()->firstOrFail()->pivot->role->value);
    }

    public function test_registration_and_verification_are_feature_and_transport_gated(): void
    {
        config(['aeris.user_organization_creation_enabled' => false]);
        $this->get('/register')->assertNotFound();
        $this->post('/register', [])->assertNotFound();
        $user = User::factory()->unverified()->create();
        config(['mail.default' => 'log']);
        $this->actingAs($user, 'web')->post('/user/email/verification')->assertSessionHasErrors('email');
        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_duplicate_registration_and_expired_verification_are_rejected(): void
    {
        $user = User::factory()->unverified()->create(['email' => 'user@example.test']);
        $this->post('/register', ['name' => 'Duplicate', 'email' => 'USER@example.test',
            'password' => 'initial-password', 'password_confirmation' => 'initial-password'])->assertSessionHasErrors('email');
        $url = URL::temporarySignedRoute('user.verification.verify', now()->subMinute(), [
            'user' => $user->id, 'hash' => sha1($user->email),
        ]);
        $this->actingAs($user, 'web')->get($url)->assertForbidden();
        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_unverified_user_cannot_create_an_organization(): void
    {
        $user = User::factory()->unverified()->create();
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()])
            ->post('/user/organizations', ['name' => 'Example', 'slug' => 'example'])->assertForbidden();
        $this->assertDatabaseCount('organizations', 0);
    }

    public function test_organization_creation_rechecks_verification_after_an_email_change(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        User::query()->whereKey($user->id)->update(['email' => 'changed@example.test', 'email_verified_at' => null]);

        $this->post('/user/organizations', ['name' => 'Example', 'slug' => 'example'])->assertForbidden();
        $this->assertDatabaseCount('organizations', 0);
    }

    public function test_invited_user_can_create_their_own_organization_but_cannot_change_existing_role(): void
    {
        $existing = Organization::create(['name' => 'Existing', 'slug' => 'existing']);
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $owner->organizations()->attach($existing, ['role' => 'owner']);
        $member->organizations()->attach($existing, ['role' => 'member']);
        $this->actingAs($member, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $this->post('/user/organizations', ['name' => 'Mine', 'slug' => 'mine'])->assertRedirect();
        $mine = Organization::where('slug', 'mine')->firstOrFail();
        $this->assertSame('owner', $member->organizations()->whereKey($mine->id)->firstOrFail()->pivot->role->value);
        $this->put("/user/organizations/{$existing->id}/members/{$member->id}", ['role' => 'owner'])->assertForbidden();
        $this->actingAs($owner, 'web')
            ->put("/user/organizations/{$existing->id}/members/{$member->id}", ['role' => 'admin'])->assertRedirect();
        $this->assertSame('admin', $member->organizations()->whereKey($existing->id)->firstOrFail()->pivot->role->value);
        $this->assertSame('owner', $member->organizations()->whereKey($mine->id)->firstOrFail()->pivot->role->value);
    }

    public function test_user_organization_creation_can_be_disabled(): void
    {
        config(['aeris.user_organization_creation_enabled' => false]);
        $user = User::factory()->create();
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $this->get('/user')->assertOk()->assertDontSee('Create an organization');
        $this->get('/user/organizations/create')->assertNotFound();
        $this->post('/user/organizations', ['name' => 'Example', 'slug' => 'example'])->assertNotFound();
        $this->assertDatabaseCount('organizations', 0);
    }

    public function test_only_owner_can_edit_or_delete_and_user_accounts_are_retained(): void
    {
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $owner = User::factory()->create();
        $admin = User::factory()->create();
        $owner->organizations()->attach($organization, ['role' => 'owner']);
        $admin->organizations()->attach($organization, ['role' => 'admin']);
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $admin->organizations()->attach($other, ['role' => 'member']);
        $path = "/user/organizations/{$organization->id}/settings";
        $this->actingAs($admin, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $this->get($path)->assertForbidden();
        $this->put($path, ['name' => 'Changed', 'slug' => 'changed'])->assertForbidden();
        $this->delete($path, ['confirmation' => 'example'])->assertForbidden();
        $this->actingAs($owner, 'web');
        $this->get($path)->assertOk();
        $this->put($path, ['name' => 'Changed', 'slug' => 'changed'])->assertRedirect();
        $this->delete($path, ['confirmation' => 'example'])->assertSessionHasErrors('confirmation');
        $this->delete($path, ['confirmation' => 'changed', 'delete_last_accounts' => 1])->assertSessionHasErrors('delete_last_accounts');
        $this->delete($path, ['confirmation' => 'changed'])->assertRedirect('/user');
        $this->assertDatabaseMissing('organizations', ['id' => $organization->id]);
        $this->assertDatabaseHas('users', ['id' => $owner->id]);
        $this->assertDatabaseHas('users', ['id' => $admin->id]);
        $this->assertTrue($admin->organizations()->whereKey($other->id)->exists());
        $this->assertAuthenticatedAs($owner, 'web');
    }
}
