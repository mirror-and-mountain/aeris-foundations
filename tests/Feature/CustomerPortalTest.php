<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;
use MM\Aeris\CustomerPortal\Models\PortalInvitation;
use MM\Aeris\CustomerPortal\Models\PortalMembership;
use MM\Aeris\CustomerPortal\Models\PortalPlan;
use MM\Aeris\CustomerPortal\Models\PortalSiteRequest;
use MM\Aeris\CustomerPortal\Models\PortalUser;
use MM\Aeris\CustomerPortal\Notifications\ResetPassword;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Features\Models\FeatureConfiguration;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareR2Storage;
use MM\Aeris\Integrations\Models\Integration;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Services\EnvironmentSizes;
use MM\Aeris\Users\Models\User;
use MM\Aeris\Workers\Models\WorkerConnection;
use Mockery;
use Symfony\Component\Mime\Email;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class CustomerPortalTest extends TestCase
{
    use RefreshDatabase;
    use UsesPortalAuthentication;

    /**
     * Configure an isolated portal and fake outgoing services.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.aeris_worker.local_portal_enabled' => true, 'aeris.management_require_mfa' => false, 'aeris.organizations_enabled' => true]);
        Mail::fake();
        Http::preventStrayRequests();
    }

    /**
     * The feature gates all customer routes and operator catalogue navigation.
     *
     * @return void
     */
    public function test_feature_is_off_by_default_and_gates_customer_and_plan_routes(): void
    {
        $this->get('/customer/login')->assertNotFound();
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->get('/customer-plans')->assertNotFound();
        $this->get('/settings/extensions/aeris.customer-portals')->assertNotFound();
        $this->get('/settings')->assertDontSee('href="'.route('customer-plans.index').'"', false);
        $this->put('/settings/features', ['organizations_enabled' => 'enabled', 'customer_portals_enabled' => 'enabled'])->assertSessionHasNoErrors();
        $this->get('/customer/login')->assertOk();
        $this->get('/customer-plans')->assertOk();
        $this->get('/settings/extensions/aeris.customer-portals')->assertOk()->assertSee('<select', false)->assertSee('Purchase');
        $this->put('/settings/extensions/aeris.customer-portals', ['feature_settings' => ['self_registration' => '1', 'plan_mode' => 'invalid']])
            ->assertSessionHasErrors('feature_settings.plan_mode');
        $this->put('/settings/extensions/aeris.customer-portals', ['feature_settings' => ['self_registration' => '1', 'plan_mode' => 'request']])
            ->assertSessionHasNoErrors();
        $this->get('/customer/register')->assertOk();
    }

    /**
     * Registration requires a verified email, and password reset revokes the existing session.
     *
     * @return void
     */
    public function test_registration_verification_reset_and_guard_isolation(): void
    {
        $this->enable(['self_registration' => true, 'plan_mode' => 'request']);
        Notification::fake();
        $operator = $this->signInManager();
        $this->post('/customer/register', ['name' => 'Customer', 'email' => 'CUSTOMER@example.test',
            'password' => 'customer-password', 'password_confirmation' => 'customer-password'])->assertRedirect('/customer/verify-email');
        $customer = PortalUser::where('email', 'customer@example.test')->firstOrFail();
        $this->assertAuthenticatedAs($operator, 'web');
        $this->get('/customer')->assertRedirect('/customer/verify-email');
        $url = URL::temporarySignedRoute('customer.verification.verify', now()->addHour(), ['user' => $customer->id, 'hash' => sha1($customer->email)]);
        $this->get($url)->assertRedirect('/customer');
        $this->get('/customer')->assertOk();
        $this->post('/customer/forgot-password', ['email' => $customer->email])->assertSessionHasNoErrors();
        Notification::assertSentTo($customer, ResetPassword::class);
        $token = Password::broker('customers')->createToken($customer);
        $this->post('/customer/reset-password', ['email' => $customer->email, 'token' => $token,
            'password' => 'new-customer-password', 'password_confirmation' => 'new-customer-password'])->assertRedirect('/customer/login');
        $this->get('/customer')->assertRedirect('/customer/login');
        $this->assertAuthenticatedAs($operator, 'web');
        $this->post('/customer/login', ['email' => $customer->email, 'password' => 'customer-password'])->assertSessionHasErrors('email');
        $this->post('/customer/login', ['email' => $customer->email, 'password' => 'new-customer-password'])->assertRedirect('/customer');
        $this->post('/customer/logout')->assertRedirect('/customer/login');
        $this->assertAuthenticatedAs($operator, 'web');
    }

    /**
     * Membership scope, site assignments and last-owner invariants fail closed.
     *
     * @return void
     */
    public function test_site_scoping_and_last_owner_invariant(): void
    {
        $this->enable();
        $owner = $this->customer('owner@example.test');
        $this->signInCustomer($owner);
        $this->post('/customer/organizations', ['name' => 'Alpha'])->assertSessionHasNoErrors();
        $membership = $owner->memberships()->firstOrFail();
        $org = $membership->organization;
        $allowed = $org->sites()->create(['title' => 'Allowed site', 'slug' => 'allowed-site']);
        $hidden = $org->sites()->create(['title' => 'Hidden site', 'slug' => 'hidden-site']);
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $foreign = $other->sites()->create(['title' => 'Foreign site', 'slug' => 'foreign-site']);
        $admin = $this->customer('admin@example.test');
        $adminMembership = PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $admin->id, 'role' => 'site_admin']);
        $adminMembership->sites()->attach($allowed);
        $this->patch("/customer/organizations/{$org->id}/members/{$membership->id}", ['role' => 'reader'])->assertSessionHasErrors('role');
        $this->delete("/customer/organizations/{$org->id}/members/{$membership->id}")->assertSessionHasErrors('role');
        $this->patch("/customer/organizations/{$org->id}/members/{$adminMembership->id}", ['role' => 'site_admin', 'site_ids' => [$foreign->id]])->assertSessionHasErrors('site_ids');
        $this->signInCustomer($admin);
        $this->get("/customer/organizations/{$org->id}")->assertOk()->assertSee('Allowed site')->assertDontSee('Hidden site');
        $this->get("/customer/organizations/{$org->id}/sites/{$hidden->id}")->assertNotFound();
        $this->get("/customer/organizations/{$other->id}/sites/{$foreign->id}")->assertNotFound();
        $this->post("/customer/organizations/{$org->id}/requests", [])->assertForbidden();
    }

    /**
     * Site deletion cannot strand an administrator assignment or race a new assignment.
     *
     * @return void
     */
    public function test_site_administrator_assignments_are_fenced_during_deletion(): void
    {
        $this->enable();
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('w', 32)]);
        $site = $org->sites()->create(['title' => 'Example', 'slug' => 'example']);
        $environment = $site->environments()->create(['name' => 'development', 'worker_site_slug' => 'example',
            'worker_connection_id' => $worker->id, 'worker_claim_confirmed' => true, 'status' => 'ready']);
        $owner = $this->customer('owner@example.test');
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $owner->id, 'role' => 'owner']);
        $admin = $this->customer('admin@example.test');
        $membership = PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $admin->id, 'role' => 'site_admin']);
        $membership->sites()->attach($site);
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->delete("/organizations/{$org->id}/sites/{$site->id}", ['confirmation' => 'example'])->assertSessionHasErrors('site');
        $this->assertNull($environment->fresh()->worker_action_pending);
        Http::assertNothingSent();
        $environment->update(['worker_action_pending' => 'cleanup:example']);
        $this->signInCustomer($owner);
        $this->patch("/customer/organizations/{$org->id}/members/{$membership->id}", ['role' => 'site_admin', 'site_ids' => [$site->id]])
            ->assertSessionHasErrors('site_ids');
    }

    /**
     * Invitations are one-time, email-bound and invalidated when their issuer loses ownership.
     *
     * @return void
     */
    public function test_invitation_acceptance_and_revoked_issuer(): void
    {
        $this->enable();
        $owner = $this->customer('owner@example.test');
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $ownerMembership = PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $owner->id, 'role' => 'owner']);
        $token = str_repeat('a', 64);
        $invitation = PortalInvitation::create(['organization_id' => $org->id, 'invited_by' => $owner->id,
            'email' => 'new@example.test', 'role' => 'reader', 'site_ids' => [], 'token_hash' => hash('sha256', $token), 'expires_at' => now()->addDay()]);
        $this->get("/customer/invitations/$token")->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->post("/customer/invitations/$token", ['name' => 'New customer', 'password' => 'customer-password',
            'password_confirmation' => 'customer-password'])->assertRedirect("/customer/organizations/{$org->id}");
        $this->assertNotNull($invitation->fresh()->accepted_at);
        $this->get("/customer/invitations/$token")->assertNotFound();
        $second = str_repeat('b', 64);
        PortalInvitation::create(['organization_id' => $org->id, 'invited_by' => $owner->id,
            'email' => 'other@example.test', 'role' => 'reader', 'site_ids' => [], 'token_hash' => hash('sha256', $second), 'expires_at' => now()->addDay()]);
        $ownerMembership->update(['role' => 'reader']);
        auth('customer')->logout();
        $this->post("/customer/invitations/$second", ['name' => 'Other', 'password' => 'customer-password',
            'password_confirmation' => 'customer-password'])->assertStatus(409);
        $this->assertDatabaseMissing('portal_users', ['email' => 'other@example.test']);
    }

    /**
     * Invitation issuance requires valid same-organization assignments and owners.
     *
     * @return void
     */
    public function test_invitation_issuance_scopes_assignments_and_blocks_other_roles(): void
    {
        $this->enable();
        $owner = $this->customer('owner@example.test');
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $owner->id, 'role' => 'owner']);
        $site = $org->sites()->create(['title' => 'Example', 'slug' => 'example']);
        $this->signInCustomer($owner);
        $this->post("/customer/organizations/{$org->id}/invitations", ['email' => 'other@example.test', 'role' => 'site_admin'])
            ->assertSessionHasErrors('site_ids');
        $this->post("/customer/organizations/{$org->id}/invitations", ['email' => 'other@example.test', 'role' => 'site_admin', 'site_ids' => [$site->id]])
            ->assertSessionHasNoErrors();
        $invitation = PortalInvitation::firstOrFail();
        $this->assertSame([$site->id], $invitation->site_ids);
        $this->assertSame(64, strlen($invitation->token_hash));
        $reader = $this->customer('reader@example.test');
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $reader->id, 'role' => 'reader']);
        $this->signInCustomer($reader);
        $this->post("/customer/organizations/{$org->id}/invitations", ['email' => 'other@example.test', 'role' => 'reader'])
            ->assertForbidden();
    }

    /**
     * Operators can add an existing customer without sending an invitation.
     *
     * @return void
     */
    public function test_operator_adds_existing_customer_with_scoped_sites(): void
    {
        $this->enable();
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $site = $org->sites()->create(['title' => 'Example', 'slug' => 'example']);
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $foreign = $other->sites()->create(['title' => 'Foreign', 'slug' => 'foreign']);
        $customer = $this->customer('existing@example.test');
        $url = "/organizations/{$org->id}/users";
        $this->get("/organizations/{$org->id}")->assertOk()->assertSee('Users')->assertDontSee('Add an organisation user');
        $this->get($url)->assertOk()->assertSee('Organisation Users')->assertSee('No organisation users are assigned.');
        $this->post($url, ['email' => 'EXISTING@example.test', 'role' => 'site_admin', 'site_ids' => [$foreign->id]])->assertSessionHasErrors('site_ids');
        $this->post($url, ['email' => 'EXISTING@example.test', 'role' => 'site_admin', 'site_ids' => [$site->id]])->assertSessionHasNoErrors();
        $member = PortalMembership::where('organization_id', $org->id)->where('portal_user_id', $customer->id)->firstOrFail();
        $this->assertSame('site_admin', $member->role);
        $this->assertSame([$site->id], $member->sites()->pluck('sites.id')->all());
        $this->assertDatabaseCount('portal_invitations', 0);
        $this->get($url)->assertSee('existing@example.test')->assertSee('Site Administrator');
        $this->post($url, ['email' => 'existing@example.test', 'role' => 'owner'])->assertSessionHasErrors('email');
        $this->assertSame('site_admin', $member->fresh()->role);
    }

    /**
     * An operator invitation creates a customer only after the email link is used.
     *
     * @return void
     */
    public function test_operator_invites_new_customer_with_self_registration_disabled(): void
    {
        $this->enable();
        $operator = $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $token = null;
        Mail::shouldReceive('raw')->once()->andReturnUsing(function (string $body, callable $address) use (&$token): void {
            $message = new Message(new Email);
            $address($message);
            $this->assertSame('new@example.test', $message->getSymfonyMessage()->getTo()[0]->getAddress());
            $this->assertSame(1, preg_match('~/customer/invitations/([a-f0-9]{64})~', $body, $matches));
            $token = $matches[1];
        });
        $this->post("/organizations/{$org->id}/users", ['email' => 'NEW@example.test', 'role' => 'owner'])->assertSessionHasNoErrors();
        $invite = PortalInvitation::firstOrFail();
        $this->assertSame('operator', $invite->issuer_type);
        $this->assertSame($operator->id, $invite->operator_invited_by);
        $this->assertSame(hash('sha256', $token), $invite->token_hash);
        $this->assertDatabaseMissing('portal_users', ['email' => 'new@example.test']);
        $this->get("/organizations/{$org->id}/users")->assertSee('new@example.test');
        $this->post("/customer/invitations/$token", ['name' => 'New customer', 'password' => 'customer-password',
            'password_confirmation' => 'customer-password'])->assertRedirect("/customer/organizations/{$org->id}");
        $customer = PortalUser::where('email', 'new@example.test')->firstOrFail();
        $this->assertNotNull($customer->email_verified_at);
        $this->assertDatabaseHas('portal_memberships', ['organization_id' => $org->id, 'portal_user_id' => $customer->id, 'role' => 'owner']);
        $this->get("/customer/invitations/$token")->assertNotFound();
    }

    /**
     * Invitations cease to be authorized after an operator loses organization access.
     *
     * @return void
     */
    public function test_operator_invitation_is_revoked_when_issuer_loses_access(): void
    {
        $this->enable();
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $operator = User::create(['name' => 'Manager', 'email' => 'manager@example.test', 'role' => PortalRole::OrganizationManager, 'password' => 'example-password']);
        $operator->organizationAssignments()->create(['organization_id' => $org->id]);
        $this->actingAs($operator, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        $token = null;
        Mail::shouldReceive('raw')->once()->andReturnUsing(function (string $body) use (&$token): void {
            $this->assertSame(1, preg_match('~/customer/invitations/([a-f0-9]{64})~', $body, $matches));
            $token = $matches[1];
        });
        $this->post("/organizations/{$org->id}/users", ['email' => 'new@example.test', 'role' => 'reader'])->assertSessionHasNoErrors();
        $operator->organizationAssignments()->delete();
        $this->post("/customer/invitations/$token", ['name' => 'New', 'password' => 'customer-password',
            'password_confirmation' => 'customer-password'])->assertStatus(409);
        $this->assertDatabaseMissing('portal_users', ['email' => 'new@example.test']);
        $this->assertNull(PortalInvitation::firstOrFail()->accepted_at);
    }

    /**
     * Failed delivery is explicit and replacing an invitation invalidates its old link.
     *
     * @return void
     */
    public function test_operator_invitation_delivery_failure_and_retry(): void
    {
        $this->enable();
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $url = "/organizations/{$org->id}/users";
        $oldToken = str_repeat('a', 64);
        $old = PortalInvitation::create(['organization_id' => $org->id, 'invited_by' => null, 'email' => 'new@example.test',
            'role' => 'reader', 'site_ids' => [], 'token_hash' => hash('sha256', $oldToken), 'expires_at' => now()->addDay()]);
        Mail::shouldReceive('raw')->once()->andThrow(new \RuntimeException('mail unavailable'));
        $this->post($url, ['email' => 'new@example.test', 'role' => 'owner'])->assertSessionHasErrors('email');
        $this->assertTrue($old->fresh()->expires_at->isPast());
        $this->get("/customer/invitations/$oldToken")->assertNotFound();
        $this->assertDatabaseCount('portal_invitations', 2);
        $this->assertDatabaseMissing('portal_users', ['email' => 'new@example.test']);
    }

    /**
     * Resending replaces the token while preserving the role and site assignments.
     *
     * @return void
     */
    public function test_operator_resends_invitation_with_a_new_link(): void
    {
        $this->enable();
        $operator = $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $site = $org->sites()->create(['title' => 'Example', 'slug' => 'example']);
        $owner = $this->customer('owner@example.test');
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $owner->id, 'role' => 'owner']);
        $oldToken = str_repeat('a', 64);
        $invite = PortalInvitation::create(['organization_id' => $org->id, 'invited_by' => $owner->id,
            'email' => 'new@example.test', 'role' => 'site_admin', 'site_ids' => [$site->id],
            'token_hash' => hash('sha256', $oldToken), 'expires_at' => now()->addHour()]);
        $url = "/organizations/{$org->id}/users/invitations/{$invite->id}";
        $this->get("/organizations/{$org->id}/users")->assertSee('Resend invitation to new@example.test')
            ->assertSee('Cancel invitation to new@example.test');
        $token = null;
        Mail::shouldReceive('raw')->once()->andReturnUsing(function (string $body, callable $address) use (&$token): void {
            $message = new Message(new Email);
            $address($message);
            $this->assertSame('new@example.test', $message->getSymfonyMessage()->getTo()[0]->getAddress());
            $this->assertSame(1, preg_match('~/customer/invitations/([a-f0-9]{64})~', $body, $matches));
            $token = $matches[1];
        });
        $this->post($url.'/resend')->assertSessionHasNoErrors()->assertSessionHas('status', 'Invitation resent.');
        $invite->refresh();
        $this->assertSame(hash('sha256', $token), $invite->token_hash);
        $this->assertNotSame($oldToken, $token);
        $this->assertSame('operator', $invite->issuer_type);
        $this->assertSame($operator->id, $invite->operator_invited_by);
        $this->assertNull($invite->invited_by);
        $this->assertSame([$site->id], $invite->site_ids);
        $this->assertTrue($invite->expires_at->gt(now()->addDays(6)));
        $this->get("/customer/invitations/$oldToken")->assertNotFound();
        $this->post("/customer/invitations/$token", ['name' => 'New', 'password' => 'customer-password',
            'password_confirmation' => 'customer-password'])->assertRedirect("/customer/organizations/{$org->id}");
        $member = PortalUser::where('email', 'new@example.test')->firstOrFail()->memberships()->firstOrFail();
        $this->assertSame('site_admin', $member->role);
        $this->assertSame([$site->id], $member->sites()->pluck('sites.id')->all());
        $this->post($url.'/resend')->assertNotFound();
    }

    /**
     * Cancellation invalidates only the scoped pending invitation.
     *
     * @return void
     */
    public function test_operator_cancels_pending_invitation_and_rejects_foreign_or_expired_records(): void
    {
        $this->enable();
        $operator = $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $operator->update(['role' => PortalRole::OrganizationManager]);
        $operator->organizationAssignments()->create(['organization_id' => $org->id]);
        $operator->organizationAssignments()->create(['organization_id' => $other->id]);
        $token = str_repeat('a', 64);
        $invite = PortalInvitation::create(['organization_id' => $org->id, 'email' => 'new@example.test', 'role' => 'reader',
            'site_ids' => [], 'token_hash' => hash('sha256', $token), 'expires_at' => now()->addDay()]);
        $url = "/organizations/{$org->id}/users/invitations/{$invite->id}";
        $this->delete("/organizations/{$other->id}/users/invitations/{$invite->id}")->assertNotFound();
        $this->post("/organizations/{$other->id}/users/invitations/{$invite->id}/resend")->assertNotFound();
        $this->delete($url)->assertSessionHasNoErrors()->assertSessionHas('status', 'Invitation cancelled.');
        $this->get("/customer/invitations/$token")->assertNotFound();
        $this->get("/organizations/{$org->id}/users")->assertDontSee('new@example.test');
        $this->delete($url)->assertNotFound();
        $this->post($url.'/resend')->assertNotFound();
        $this->assertNull($invite->fresh()->accepted_at);
    }

    /**
     * A failed resend leaves a retryable invitation but never revives its old link.
     *
     * @return void
     */
    public function test_failed_resend_is_visible_and_can_be_retried(): void
    {
        $this->enable();
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $oldToken = str_repeat('a', 64);
        $invite = PortalInvitation::create(['organization_id' => $org->id, 'email' => 'new@example.test', 'role' => 'reader',
            'site_ids' => [], 'token_hash' => hash('sha256', $oldToken), 'expires_at' => now()->addDay()]);
        $url = "/organizations/{$org->id}/users/invitations/{$invite->id}/resend";
        $token = null;
        Mail::shouldReceive('raw')->twice()->andReturnUsing(function (string $body) use (&$token): void {
            if ($token === null) {
                $token = '';
                throw new \RuntimeException('mail unavailable');
            }
            $this->assertSame(1, preg_match('~/customer/invitations/([a-f0-9]{64})~', $body, $matches));
            $token = $matches[1];
        });
        $this->post($url)->assertSessionHasErrors('invitation');
        $this->get("/customer/invitations/$oldToken")->assertNotFound();
        $this->get("/organizations/{$org->id}/users")->assertSee('new@example.test');
        $failedHash = $invite->fresh()->token_hash;
        $this->post($url)->assertSessionHasNoErrors();
        $this->assertNotSame($failedHash, $invite->fresh()->token_hash);
        $this->get("/customer/invitations/$token")->assertOk();
    }

    /**
     * Resending must revalidate site assignments without invalidating the old link.
     *
     * @return void
     */
    public function test_resend_rejects_site_assignment_that_no_longer_exists(): void
    {
        $this->enable();
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $token = str_repeat('a', 64);
        $invite = PortalInvitation::create(['organization_id' => $org->id, 'email' => 'new@example.test', 'role' => 'site_admin',
            'site_ids' => [999], 'token_hash' => hash('sha256', $token), 'expires_at' => now()->addDay()]);
        $this->post("/organizations/{$org->id}/users/invitations/{$invite->id}/resend")->assertSessionHasErrors('site_ids');
        $this->assertSame(hash('sha256', $token), $invite->fresh()->token_hash);
        $this->assertTrue($invite->fresh()->expires_at->isFuture());
        Mail::assertNothingSent();
    }

    /**
     * An already-read token cannot be consumed after it has been rotated.
     *
     * @return void
     */
    public function test_rotated_invitation_token_is_rechecked_under_lock(): void
    {
        $this->enable();
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $owner = $this->customer('owner@example.test');
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $owner->id, 'role' => 'owner']);
        $token = str_repeat('a', 64);
        $invite = PortalInvitation::create(['organization_id' => $org->id, 'invited_by' => $owner->id,
            'email' => 'new@example.test', 'role' => 'reader', 'site_ids' => [],
            'token_hash' => hash('sha256', $token), 'expires_at' => now()->addDay()]);
        $rotated = false;
        PortalInvitation::retrieved(function (PortalInvitation $record) use ($invite, &$rotated): void {
            if (! $rotated && $record->id === $invite->id) {
                $rotated = true;
                DB::table('portal_invitations')->where('id', $invite->id)->update(['token_hash' => hash('sha256', str_repeat('b', 64))]);
            }
        });
        try {
            $this->post("/customer/invitations/$token", ['name' => 'New', 'password' => 'customer-password',
                'password_confirmation' => 'customer-password'])->assertNotFound();
        } finally {
            PortalInvitation::flushEventListeners();
        }
        $this->assertTrue($rotated);
        $this->assertDatabaseMissing('portal_users', ['email' => 'new@example.test']);
        $this->assertNull($invite->fresh()->accepted_at);
    }

    /**
     * Only authorized operators may add customer identities, and the feature is gated.
     *
     * @return void
     */
    public function test_operator_customer_management_respects_role_assignment_and_feature_gate(): void
    {
        $this->enable();
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $manager = User::create(['name' => 'Manager', 'email' => 'manager@example.test', 'role' => PortalRole::OrganizationManager, 'password' => 'example-password']);
        $manager->organizationAssignments()->create(['organization_id' => $other->id]);
        $this->actingAs($manager, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        $url = "/organizations/{$org->id}/users";
        $invite = PortalInvitation::create(['organization_id' => $org->id, 'email' => 'pending@example.test', 'role' => 'reader',
            'site_ids' => [], 'token_hash' => hash('sha256', str_repeat('d', 64)), 'expires_at' => now()->addDay()]);
        $invitationUrl = "$url/invitations/{$invite->id}";
        $this->post($url, ['email' => 'new@example.test', 'role' => 'reader'])->assertNotFound();
        $this->post($invitationUrl.'/resend')->assertNotFound();
        $this->delete($invitationUrl)->assertNotFound();
        $manager->update(['role' => PortalRole::ViewOnly]);
        $this->get($url)->assertForbidden();
        $this->post($url, ['email' => 'new@example.test', 'role' => 'reader'])->assertForbidden();
        $this->post($invitationUrl.'/resend')->assertForbidden();
        $this->delete($invitationUrl)->assertForbidden();
        $manager->update(['role' => PortalRole::SuperAdmin]);
        $settings = PortalSetting::current();
        $settings->forceFill(['customer_portals_enabled' => false])->saveOrFail();
        $this->post($url, ['email' => 'new@example.test', 'role' => 'reader'])->assertNotFound();
        $this->post($invitationUrl.'/resend')->assertNotFound();
        $this->delete($invitationUrl)->assertNotFound();
        $this->get($url)->assertNotFound();
        $this->get("/organizations/{$org->id}")->assertDontSee('Add an organisation user');
        $this->assertDatabaseCount('portal_invitations', 1);
        $this->assertTrue($invite->fresh()->expires_at->isFuture());
    }

    /**
     * Plan edits never change recorded requests and purchase mode fails explicitly.
     *
     * @return void
     */
    public function test_plan_catalogue_and_immutable_request_terms(): void
    {
        $this->enable();
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->post('/customer-plans', ['name' => 'Launch', 'enabled' => '1', 'currency' => 'usd',
            'monthly_price' => 1200, 'yearly_price' => null, 'environments' => ['production' => 'basic']])->assertSessionHasNoErrors();
        $plan = PortalPlan::firstOrFail();
        $this->assertSame('USD', $plan->currency);
        $customer = $this->customer('owner@example.test');
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $customer->id, 'role' => 'owner']);
        $this->signInCustomer($customer);
        $this->post("/customer/organizations/{$org->id}/requests", ['plan' => $plan->id, 'period' => 'monthly',
            'title' => 'Example', 'slug' => 'example', 'admin_user' => 'admin', 'admin_email' => 'admin@example.test'])->assertSessionHasNoErrors();
        $record = PortalSiteRequest::firstOrFail();
        $this->assertSame(1200, $record->plan_snapshot['price']);
        $this->assertSame(['production'], array_keys($record->plan_snapshot['environments']));
        $this->assertSame('sent', $record->notification_status);
        $plan->update(['monthly_price' => 5000, 'name' => 'Changed']);
        $this->assertSame(1200, $record->fresh()->plan_snapshot['price']);
        $this->assertSame('Launch', $record->fresh()->plan_snapshot['name']);
        $this->settings(['self_registration' => false, 'plan_mode' => 'purchase']);
        $this->post("/customer/organizations/{$org->id}/requests", [])->assertSessionHasErrors('plan');
        $this->assertDatabaseCount('portal_site_requests', 1);
    }

    /**
     * Provision the recorded production-only allocation without storing the password.
     *
     * @return void
     */
    public function test_operator_provisions_the_recorded_production_only_snapshot(): void
    {
        $this->enable();
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $storage = Mockery::mock(CloudflareR2Storage::class);
        $storage->shouldReceive('availableLocations')->andReturn(['aeris' => 'Aeris', 'aeris-r2:one' => 'Private bucket']);
        $storage->shouldReceive('defaultLocation')->andReturn('aeris');
        $storage->shouldReceive('verifiedLocations')->andReturn(['aeris-r2:one' => 'Private bucket']);
        $this->app->instance(CloudflareR2Storage::class, $storage);
        Integration::create(['provider' => 'cloudflare', 'enabled' => true, 'settings' => [
            'connected' => true, 'storage_enabled' => true, 'backup_storage' => 'aeris',
        ]]);
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('w', 32)]);
        $org->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        $plan = PortalPlan::create(['name' => 'Launch', 'enabled' => true, 'currency' => 'USD', 'monthly_price' => 1200, 'environments' => ['production' => 'basic']]);
        $snapshot = $plan->snapshot() + ['price' => 1200, 'period' => 'monthly'];
        $record = PortalSiteRequest::create(['organization_id' => $org->id, 'portal_plan_id' => $plan->id,
            'title' => 'Example', 'slug' => 'example', 'admin_user' => 'admin', 'admin_email' => 'admin@example.test', 'plan_snapshot' => $snapshot]);
        $allocation = EnvironmentSizes::allocation(EnvironmentSizes::find('production', 'basic'), 'production');
        Http::fake(function ($request) use ($allocation) {
            if (str_ends_with($request->url(), '/v1/worker')) {
                return Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'resources' => $this->workerCapacity()]);
            }

            return Http::response(['slug' => 'example', 'title' => 'Example', 'port' => 45678, 'url' => 'http://localhost:45678',
                'status' => 'provisioning', 'environment' => 'production', 'resources' => $allocation], 202);
        });
        $this->get("/customer-requests/{$record->id}")->assertOk()->assertSee('Worker')->assertSee('Private bucket');
        $this->post("/customer-requests/{$record->id}/provision", ['worker_connection_id' => $worker->id,
            'password' => 'example-password', 'password_confirmation' => 'example-password',
            'backup_location' => 'aeris-r2:missing'])->assertSessionHasErrors('backup_location');
        Http::assertNothingSent();
        $this->post("/customer-requests/{$record->id}/provision", ['worker_connection_id' => $worker->id,
            'password' => 'example-password', 'password_confirmation' => 'example-password',
            'backup_location' => 'aeris-r2:one'])->assertSessionHasNoErrors();
        $record->refresh();
        $this->assertSame('submitted', $record->status);
        $site = Site::findOrFail($record->site_id);
        $this->assertSame('aeris-r2:one', $site->backup_location);
        $this->assertSame(['production'], array_keys($site->resource_plan));
        $this->assertSame('production', $site->rootEnvironment->name);
        $this->assertStringNotContainsString('example-password', json_encode($record->toArray()));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/v1/sites') && $request['environment'] === 'production' && $request['resources'] === $allocation);
        $this->post("/customer-requests/{$record->id}/provision", ['worker_connection_id' => $worker->id,
            'password' => 'example-password', 'password_confirmation' => 'example-password'])->assertStatus(409);
    }

    /**
     * A failed worker call leaves a durable site and a visible recovery requirement.
     *
     * @return void
     */
    public function test_failed_worker_provisioning_retains_the_request_for_recovery(): void
    {
        $this->enable();
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('w', 32)]);
        $org->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        $plan = PortalPlan::create(['name' => 'Launch', 'enabled' => true, 'currency' => 'USD', 'monthly_price' => 1200, 'environments' => ['production' => 'basic']]);
        $record = PortalSiteRequest::create(['organization_id' => $org->id, 'portal_plan_id' => $plan->id,
            'title' => 'Example', 'slug' => 'example', 'admin_user' => 'admin', 'admin_email' => 'admin@example.test',
            'plan_snapshot' => $plan->snapshot() + ['price' => 1200, 'period' => 'monthly']]);
        Http::fake(function ($request) {
            if (str_ends_with($request->url(), '/v1/worker')) {
                return Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'resources' => $this->workerCapacity()]);
            }

            throw new ConnectionException('Connection failed.');
        });
        $this->post("/customer-requests/{$record->id}/provision", ['worker_connection_id' => $worker->id,
            'password' => 'example-password', 'password_confirmation' => 'example-password'])->assertSessionHasErrors('worker');
        $record->refresh();
        $this->assertSame('recovery_required', $record->status);
        $this->assertNotNull($record->site_id);
        $this->assertSame('failed', Site::findOrFail($record->site_id)->rootEnvironment->status);
        $this->get("/customer-requests/{$record->id}")->assertOk()->assertSee('Inspect retained site');
        $this->post("/customer-requests/{$record->id}/provision", ['worker_connection_id' => $worker->id,
            'password' => 'example-password', 'password_confirmation' => 'example-password'])->assertStatus(409);
    }

    /**
     * Email failures must not erase the request or report successful notification.
     *
     * @return void
     */
    public function test_failed_operator_notification_is_visible_and_request_is_durable(): void
    {
        $this->enable();
        $this->signInManager();
        $owner = $this->customer('owner@example.test');
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $owner->id, 'role' => 'owner']);
        $plan = PortalPlan::create(['name' => 'Launch', 'enabled' => true, 'currency' => 'USD', 'monthly_price' => 1200, 'environments' => ['production' => 'basic']]);
        $this->signInCustomer($owner);
        Mail::shouldReceive('raw')->once()->andThrow(new \RuntimeException('Mail failed.'));
        $this->post("/customer/organizations/{$org->id}/requests", ['plan' => $plan->id, 'period' => 'monthly',
            'title' => 'Example', 'slug' => 'example', 'admin_user' => 'admin', 'admin_email' => 'admin@example.test'])
            ->assertSessionHasErrors('notification');
        $this->assertDatabaseHas('portal_site_requests', ['organization_id' => $org->id, 'status' => 'pending', 'notification_status' => 'failed']);
    }

    /**
     * Customer-only authentication must not grant access to operator routes.
     *
     * @return void
     */
    public function test_customer_cannot_authenticate_to_operator_routes_or_change_password_without_proof(): void
    {
        $this->enable();
        $customer = $this->customer('owner@example.test');
        $this->signInCustomer($customer);
        $this->get('/customer-plans')->assertRedirect('/login');
        $this->get('/customer/account')->assertOk();
        $this->put('/customer/account/password', ['current_password' => 'incorrect',
            'password' => 'new-customer-password', 'password_confirmation' => 'new-customer-password'])
            ->assertSessionHasErrors('current_password');
        $this->put('/customer/account/password', ['current_password' => 'customer-password',
            'password' => 'new-customer-password', 'password_confirmation' => 'new-customer-password'])
            ->assertSessionHasNoErrors();
        $this->get('/customer/account')->assertOk();
    }

    /**
     * A site's later environments must use the recorded size and existing worker.
     *
     * @return void
     */
    public function test_customer_site_environment_uses_snapshot_not_edited_catalogue(): void
    {
        $this->enable();
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('w', 32)]);
        $other = WorkerConnection::create(['name' => 'Other', 'url' => 'https://other.example', 'token' => str_repeat('z', 32)]);
        $org->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        $org->workerAssignments()->create(['worker_connection_id' => $other->id]);
        $plan = PortalPlan::create(['name' => 'Launch', 'enabled' => true, 'currency' => 'USD', 'monthly_price' => 1200,
            'environments' => ['development' => 'basic', 'production' => 'advanced']]);
        $snapshot = $plan->snapshot() + ['price' => 1200, 'period' => 'monthly'];
        $resources = array_map(fn ($size) => $size['allocation'], $snapshot['environments']);
        $site = $org->sites()->create(['slug' => 'example', 'title' => 'Example', 'resource_plan' => $resources]);
        $site->environments()->create(['name' => 'development', 'worker_site_slug' => 'example', 'worker_connection_id' => $worker->id,
            'worker_claim_confirmed' => true, 'status' => 'ready', 'resource_allocation' => $resources['development']]);
        PortalSiteRequest::create(['organization_id' => $org->id, 'portal_plan_id' => $plan->id, 'site_id' => $site->id,
            'title' => 'Example', 'slug' => 'example', 'admin_user' => 'admin', 'admin_email' => 'admin@example.test', 'plan_snapshot' => $snapshot]);
        $url = "/organizations/{$org->id}/sites/{$site->id}/environments";
        $this->get($url.'/create')->assertOk()->assertSee('Advanced')->assertDontSee('Other');
        $this->post($url, ['name' => 'production', 'admin_user' => 'admin', 'admin_email' => 'admin@example.test',
            'password' => 'example-password', 'password_confirmation' => 'example-password', 'resource_disk_mb' => 0])->assertSessionHasErrors('resources');
        $this->assertDatabaseMissing('site_environments', ['site_id' => $site->id, 'name' => 'production']);
        Http::assertNothingSent();
    }

    /**
     * Enable the portal and configure its operator settings.
     *
     * @param  array<string, mixed>  $settings  Customer feature settings.
     * @return void
     */
    private function enable(array $settings = ['self_registration' => false, 'plan_mode' => 'request']): void
    {
        $portal = PortalSetting::current();
        $portal->id = 1;
        $portal->customer_portals_enabled = true;
        $portal->saveOrFail();
        $this->settings($settings);
    }

    /**
     * Replace the customer feature configuration.
     *
     * @param  array<string, mixed>  $settings  Customer feature settings.
     * @return void
     */
    private function settings(array $settings): void
    {
        FeatureConfiguration::updateOrCreate(['feature' => 'aeris.customer-portals', 'scope_key' => 'operator'], ['settings' => $settings]);
    }

    /**
     * Create a verified customer identity.
     *
     * @param  string  $email  Unique email.
     * @return PortalUser
     */
    private function customer(string $email): PortalUser
    {
        $user = PortalUser::create(['name' => 'Customer', 'email' => $email, 'password' => 'customer-password']);
        $user->forceFill(['email_verified_at' => now()])->saveOrFail();

        return $user;
    }

    /**
     * Authenticate in the separate customer session.
     *
     * @param  PortalUser  $user  Verified customer.
     * @return void
     */
    private function signInCustomer(PortalUser $user): void
    {
        $this->actingAs($user, 'customer')->withSession(['customer_password_version' => hash_hmac('sha256', $user->password, config('app.key'))]);
    }
}
