<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Mail\Message;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use MM\Aeris\CustomerPortal\Models\PortalInvitation;
use MM\Aeris\CustomerPortal\Models\PortalMembership;
use MM\Aeris\CustomerPortal\Models\PortalPlan;
use MM\Aeris\CustomerPortal\Models\PortalPurchase;
use MM\Aeris\CustomerPortal\Models\PortalSiteRequest;
use MM\Aeris\CustomerPortal\Models\PortalUser;
use MM\Aeris\CustomerPortal\Models\ServiceOffer;
use MM\Aeris\CustomerPortal\Models\ServiceSubscription;
use MM\Aeris\CustomerPortal\Notifications\ResetPassword;
use MM\Aeris\CustomerPortal\Services\CustomerMail;
use MM\Aeris\CustomerPortal\Services\CustomerRequestBilling;
use MM\Aeris\CustomerPortal\Services\CustomerSettings;
use MM\Aeris\CustomerPortal\Services\StripePlanCatalog;
use MM\Aeris\CustomerPortal\ServiceTypes\WebHosting;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Features\Features;
use MM\Aeris\Features\FeatureSettings;
use MM\Aeris\Features\Models\FeatureConfiguration;
use MM\Aeris\Integrations\Models\Integration;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Organizations\Services\DomainDns;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Models\SiteAddressClaim;
use MM\Aeris\Sites\Services\EnvironmentSizes;
use MM\Aeris\Support\Copy;
use MM\Aeris\Users\Models\User;
use MM\Aeris\Workers\Models\Location;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Models\WorkerPool;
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
        config(['services.aeris_worker.local_portal_enabled' => true]);
        $this->requireManagementMfa(false);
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
        $this->get('/c/login')->assertNotFound();
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->get('/customer-plans')->assertNotFound();
        $this->get('/settings/extensions/aeris.customer-services')->assertNotFound();
        $this->get('/settings')->assertDontSee('href="'.route('customer-plans.index', 'web-hosting').'"', false);
        $this->get('/settings/integrations')->assertSee('href="'.route('settings.integrations.stripe').'"', false);
        $this->put('/settings/features', ['customer_portals_enabled' => 'enabled'])
            ->assertSessionHasErrors(['customer_portals_enabled' => 'Configure the Stripe integration under Settings → Integrations before enabling Customer Services.']);
        $this->assertFalse((bool) PortalSetting::current()->customer_portals_enabled);
        $this->enableStripeIntegration();
        $this->put('/settings/features', ['customer_portals_enabled' => 'enabled'])->assertSessionHasNoErrors();
        $this->get('/c/login')->assertOk();
        $this->get('/customer-plans')->assertNotFound();
        $this->put(route('settings.extensions.services.update', ['aeris.customer-services', 'web-hosting']), [
            'feature_settings' => ['application_meros' => '1', 'retention_days' => '30'],
        ])->assertSessionHasNoErrors();
        $this->get('/customer-plans')->assertRedirect(route('customer-plans.index', 'web-hosting'));
        $this->get(route('customer-plans.index', 'web-hosting'))->assertOk()
            ->assertSee('<h2>Web Hosting Plans</h2>', false)->assertSee('Create Web Hosting Plan')
            ->assertSee('Services');
        $this->get(route('customer-plans.create', 'web-hosting'))->assertOk()->assertSee('<h1>Create Web Hosting Plan', false);
        $this->get('/customer-plans/support')->assertNotFound();
        $this->get('/settings/extensions/aeris.customer-services')->assertOk()
            ->assertSee('<h2>Customer Services</h2>', false)
            ->assertSee('<nav class="section-nav" aria-label="Customer Services settings sections">', false)
            ->assertSee('Allow pay by card subscription')->assertSee('Allow pay by invoice')->assertSee('value="14"', false)
            ->assertDontSee('Site retention after cancellation')
            ->assertSee('href="'.route('settings.extensions.services.edit', ['aeris.customer-services', 'web-hosting']).'"', false);
        $settings = ['self_registration' => '1', 'allow_pay_by_subscription' => '0', 'allow_pay_by_invoice' => '0',
            'invoice_due_days' => '14'];
        $this->put('/settings/extensions/aeris.customer-services', ['feature_settings' => $settings])
            ->assertSessionHasErrors(['feature_settings.allow_pay_by_invoice' => 'Enable at least one payment method for Customer Services.']);
        $settings['allow_pay_by_invoice'] = '1';
        $settings['invoice_due_days'] = '14.5';
        $this->put('/settings/extensions/aeris.customer-services', ['feature_settings' => $settings])
            ->assertSessionHasErrors('feature_settings.invoice_due_days');
        $settings['invoice_due_days'] = '14';
        $this->put('/settings/extensions/aeris.customer-services', ['feature_settings' => $settings])
            ->assertSessionHasNoErrors();
        $values = app(FeatureSettings::class)->values(app(Features::class)->get('aeris.customer-services'));
        $this->assertSame(14, $values['invoice_due_days']);
        $this->assertSame(['invoice'], app(CustomerSettings::class)->paymentMethods());
        $this->assertArrayNotHasKey('retention_days', $values);
        $this->get('/c/register')->assertOk()->assertSee('Already have an account?')
            ->assertSee('<a href="'.route('customer.login').'">Sign in</a>', false);
    }

    /**
     * Web Hosting owns site retention on its own Customer Services settings tab.
     *
     * @return void
     */
    public function test_web_hosting_settings_hold_site_retention(): void
    {
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        PortalSetting::current()->forceFill(['customer_portals_enabled' => true])->save();
        $route = route('settings.extensions.services.edit', ['aeris.customer-services', 'web-hosting']);
        $this->assertSame(30, app(CustomerSettings::class)->retentionDays());
        $this->get($route)->assertOk()->assertSee('Site retention after cancellation or nonpayment (days)')
            ->assertSee('value="30"', false)->assertDontSee('Allow pay by invoice')
            ->assertSee('<nav class="section-nav" aria-label="Customer Services settings sections">', false)
            ->assertSee('href="'.route('settings.extensions.edit', 'aeris.customer-services').'"', false)
            ->assertSee('aria-current="page" >Web Hosting</a>', false);
        $this->put(route('settings.extensions.services.update', ['aeris.customer-services', 'web-hosting']), ['feature_settings' => ['retention_days' => '0']])
            ->assertSessionHasErrors('feature_settings.retention_days');
        $this->put(route('settings.extensions.services.update', ['aeris.customer-services', 'web-hosting']), ['feature_settings' => ['retention_days' => '45']])
            ->assertRedirect($route)->assertSessionHasNoErrors();
        $this->assertSame(45, app(CustomerSettings::class)->retentionDays());
        $this->get(route('settings.extensions.services.edit', ['aeris.customer-services', 'support']))->assertNotFound();
        PortalSetting::current()->forceFill(['customer_portals_enabled' => false])->save();
        $this->get($route)->assertNotFound();
    }

    /**
     * Customer hosting is opt-in and cannot be enabled while portal hosting is disabled.
     *
     * @return void
     */
    public function test_customer_hosting_requires_portal_hosting_and_can_be_enabled_separately(): void
    {
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $settings = PortalSetting::current();
        $settings->forceFill(['customer_portals_enabled' => true, 'web_hosting_enabled' => false])->saveOrFail();
        $path = route('settings.extensions.services.edit', ['aeris.customer-services', 'web-hosting']);
        $update = route('settings.extensions.services.update', ['aeris.customer-services', 'web-hosting']);
        $this->get($path)->assertOk()->assertSee('Enable Web Hosting in portal features')->assertSee('Meros (WP) Hosting')
            ->assertSee('x-show="hostingEnabled"', false);
        $this->put($update, ['feature_settings' => ['application_meros' => '1', 'retention_days' => '30']])
            ->assertSessionHasErrors('feature_settings.application_meros');
        $this->assertArrayNotHasKey('web-hosting', app(Features::class)->serviceTypes());
        $settings->update(['web_hosting_enabled' => true]);
        $this->assertArrayNotHasKey('web-hosting', app(Features::class)->serviceTypes());
        $this->put($update, ['feature_settings' => ['application_meros' => '1', 'retention_days' => '45']])
            ->assertSessionHasNoErrors();
        $this->assertArrayHasKey('web-hosting', app(Features::class)->serviceTypes());
        $this->assertSame(45, app(CustomerSettings::class)->retentionDays());
        $this->put($update, ['feature_settings' => ['application_meros' => '0', 'retention_days' => '45']])
            ->assertSessionHasNoErrors();
        $this->assertArrayNotHasKey('web-hosting', app(Features::class)->serviceTypes());
        $this->assertSame(45, app(CustomerSettings::class)->retentionDays());
    }

    /**
     * Registration requires a verified email, and password reset revokes the existing session.
     *
     * @return void
     */
    public function test_registration_verification_reset_and_guard_isolation(): void
    {
        $this->enable(['self_registration' => true]);
        Notification::fake();
        $operator = $this->signInManager();
        $this->post('/c/register', ['name' => 'Customer', 'email' => 'CUSTOMER@example.test',
            'password' => 'customer-password', 'password_confirmation' => 'customer-password'])->assertRedirect('/c/verify-email');
        $customer = PortalUser::where('email', 'customer@example.test')->firstOrFail();
        $this->assertAuthenticatedAs($operator, 'web');
        $this->get('/c')->assertRedirect('/c/verify-email');
        $url = URL::temporarySignedRoute('customer.verification.verify', now()->addHour(), ['user' => $customer->id, 'hash' => sha1($customer->email)]);
        $this->get($url)->assertRedirect('/c');
        $this->get('/c')->assertOk();
        $this->post('/c/forgot-password', ['email' => $customer->email])->assertSessionHasNoErrors();
        Notification::assertSentTo($customer, ResetPassword::class);
        $token = Password::broker('customers')->createToken($customer);
        $this->post('/c/reset-password', ['email' => $customer->email, 'token' => $token,
            'password' => 'new-customer-password', 'password_confirmation' => 'new-customer-password'])->assertRedirect('/c/login');
        $this->get('/c')->assertRedirect('/c/login');
        $this->assertAuthenticatedAs($operator, 'web');
        $this->post('/c/login', ['email' => $customer->email, 'password' => 'customer-password'])->assertSessionHasErrors('email');
        $this->post('/c/login', ['email' => $customer->email, 'password' => 'new-customer-password'])->assertRedirect('/c');
        $this->post('/c/logout')->assertRedirect('/c/login');
        $this->assertAuthenticatedAs($operator, 'web');
    }

    /**
     * Organization creation has a dedicated authenticated page and retains validation input.
     *
     * @return void
     */
    public function test_organization_creation_has_a_dedicated_page(): void
    {
        $this->enable();
        $this->get(route('customer.organizations.create'))->assertRedirect(route('customer.login'));
        $owner = $this->customer('owner@example.test');
        $this->signInCustomer($owner);

        $this->get(route('customer.organizations.index'))->assertOk()
            ->assertSee(route('customer.organizations.create'))
            ->assertDontSee('name="billing_name"', false);
        $this->get(route('customer.organizations.create'))->assertOk()
            ->assertSee(route('customer.organizations.index'))
            ->assertSee('name="billing_name"', false)
            ->assertSee('value="'.$owner->email.'"', false);
        $this->get(route('customer.legacy.organizations.create'))->assertOk();
        $this->from(route('customer.organizations.create'))
            ->post(route('customer.organizations.store'), ['name' => 'Alpha', 'billing_name' => 'Accounts', 'billing_email' => 'invalid'])
            ->assertRedirect(route('customer.organizations.create'))->assertSessionHasErrors('billing_email');
        $this->get(route('customer.organizations.create'))->assertSee('value="Alpha"', false)
            ->assertSee('value="Accounts"', false)->assertSee('value="invalid"', false);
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
        $this->post('/c/organizations', ['name' => 'Alpha'])->assertSessionHasErrors(['billing_name', 'billing_email']);
        $this->post('/c/organizations', ['name' => 'Alpha', 'billing_name' => ' Accounts ', 'billing_email' => 'Accounts@Example.test'])
            ->assertSessionHasNoErrors();
        $membership = $owner->memberships()->firstOrFail();
        $org = $membership->organization;
        $this->assertSame(['Accounts', 'accounts@example.test'], [$org->billing_name, $org->billing_email]);
        $this->assertNotNull($org->billing_contact_updated_at);
        $allowed = $org->sites()->create(['application' => 'meros', 'title' => 'Allowed site', 'slug' => 'allowed-site']);
        $hidden = $org->sites()->create(['application' => 'meros', 'title' => 'Hidden site', 'slug' => 'hidden-site']);
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $foreign = $other->sites()->create(['application' => 'meros', 'title' => 'Foreign site', 'slug' => 'foreign-site']);
        $admin = $this->customer('admin@example.test');
        $adminMembership = PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $admin->id, 'role' => 'site_admin']);
        $adminMembership->sites()->attach($allowed);
        $this->patch("/c/organizations/{$org->id}/members/{$membership->id}", ['role' => 'reader'])->assertSessionHasErrors('role');
        $this->delete("/c/organizations/{$org->id}/members/{$membership->id}")->assertSessionHasErrors('role');
        $this->patch("/c/organizations/{$org->id}/members/{$adminMembership->id}", ['role' => 'site_admin', 'site_ids' => [$foreign->id]])->assertSessionHasErrors('site_ids');
        $this->signInCustomer($admin);
        $this->get("/c/organizations/{$org->id}")->assertOk()->assertSee('Allowed site')->assertDontSee('Hidden site');
        $this->get("/c/organizations/{$org->id}/sites/{$hidden->id}")->assertNotFound();
        $this->get("/c/organizations/{$other->id}/sites/{$foreign->id}")->assertNotFound();
        $this->post("/c/organizations/{$org->id}/checkout", [])->assertForbidden();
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
        $site = $org->sites()->create(['application' => 'meros', 'title' => 'Example', 'slug' => 'example']);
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
        $this->patch("/c/organizations/{$org->id}/members/{$membership->id}", ['role' => 'site_admin', 'site_ids' => [$site->id]])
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
        $this->get("/c/invitations/$token")->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->post("/c/invitations/$token", ['name' => 'New customer', 'password' => 'customer-password',
            'password_confirmation' => 'customer-password'])->assertRedirect("/c/organizations/{$org->id}");
        $this->assertNotNull($invitation->fresh()->accepted_at);
        $this->get("/c/invitations/$token")->assertNotFound();
        $second = str_repeat('b', 64);
        PortalInvitation::create(['organization_id' => $org->id, 'invited_by' => $owner->id,
            'email' => 'other@example.test', 'role' => 'reader', 'site_ids' => [], 'token_hash' => hash('sha256', $second), 'expires_at' => now()->addDay()]);
        $ownerMembership->update(['role' => 'reader']);
        auth('customer')->logout();
        $this->post("/c/invitations/$second", ['name' => 'Other', 'password' => 'customer-password',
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
        $site = $org->sites()->create(['application' => 'meros', 'title' => 'Example', 'slug' => 'example']);
        $this->signInCustomer($owner);
        $this->post("/c/organizations/{$org->id}/invitations", ['email' => 'unassigned@example.test', 'role' => 'site_admin'])
            ->assertSessionHasNoErrors();
        $this->assertSame([], PortalInvitation::where('email', 'unassigned@example.test')->firstOrFail()->site_ids);
        $this->post("/c/organizations/{$org->id}/invitations", ['email' => 'other@example.test', 'role' => 'site_admin', 'site_ids' => [$site->id]])
            ->assertSessionHasNoErrors();
        $invitation = PortalInvitation::where('email', 'other@example.test')->firstOrFail();
        $this->assertSame([$site->id], $invitation->site_ids);
        $this->assertSame(64, strlen($invitation->token_hash));
        $reader = $this->customer('reader@example.test');
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $reader->id, 'role' => 'reader']);
        $this->signInCustomer($reader);
        $this->post("/c/organizations/{$org->id}/invitations", ['email' => 'other@example.test', 'role' => 'reader'])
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
        $site = $org->sites()->create(['application' => 'meros', 'title' => 'Example', 'slug' => 'example']);
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $foreign = $other->sites()->create(['application' => 'meros', 'title' => 'Foreign', 'slug' => 'foreign']);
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
        $this->mock(CustomerMail::class)->shouldReceive('raw')->once()->andReturnUsing(function (string $body, callable $address) use (&$token): void {
            $message = new Message(new Email);
            $address($message);
            $this->assertSame('new@example.test', $message->getSymfonyMessage()->getTo()[0]->getAddress());
            $this->assertSame(1, preg_match('~/c/invitations/([a-f0-9]{64})~', $body, $matches));
            $token = $matches[1];
        });
        $this->post("/organizations/{$org->id}/users", ['email' => 'NEW@example.test', 'role' => 'owner'])->assertSessionHasNoErrors();
        $invite = PortalInvitation::firstOrFail();
        $this->assertSame('operator', $invite->issuer_type);
        $this->assertSame($operator->id, $invite->operator_invited_by);
        $this->assertSame(hash('sha256', $token), $invite->token_hash);
        $this->assertDatabaseMissing('portal_users', ['email' => 'new@example.test']);
        $this->get("/organizations/{$org->id}/users")->assertSee('new@example.test');
        $this->post("/c/invitations/$token", ['name' => 'New customer', 'password' => 'customer-password',
            'password_confirmation' => 'customer-password'])->assertRedirect("/c/organizations/{$org->id}");
        $customer = PortalUser::where('email', 'new@example.test')->firstOrFail();
        $this->assertNotNull($customer->email_verified_at);
        $this->assertDatabaseHas('portal_memberships', ['organization_id' => $org->id, 'portal_user_id' => $customer->id, 'role' => 'owner']);
        $this->get("/c/invitations/$token")->assertNotFound();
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
        $this->mock(CustomerMail::class)->shouldReceive('raw')->once()->andReturnUsing(function (string $body) use (&$token): void {
            $this->assertSame(1, preg_match('~/c/invitations/([a-f0-9]{64})~', $body, $matches));
            $token = $matches[1];
        });
        $this->post("/organizations/{$org->id}/users", ['email' => 'new@example.test', 'role' => 'reader'])->assertSessionHasNoErrors();
        $operator->organizationAssignments()->delete();
        $this->post("/c/invitations/$token", ['name' => 'New', 'password' => 'customer-password',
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
        $this->mock(CustomerMail::class)->shouldReceive('raw')->once()->andThrow(new \RuntimeException('mail unavailable'));
        $this->post($url, ['email' => 'new@example.test', 'role' => 'owner'])->assertSessionHasErrors('email');
        $this->assertTrue($old->fresh()->expires_at->isPast());
        $this->get("/c/invitations/$oldToken")->assertNotFound();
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
        $site = $org->sites()->create(['application' => 'meros', 'title' => 'Example', 'slug' => 'example']);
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
        $this->mock(CustomerMail::class)->shouldReceive('raw')->once()->andReturnUsing(function (string $body, callable $address) use (&$token): void {
            $message = new Message(new Email);
            $address($message);
            $this->assertSame('new@example.test', $message->getSymfonyMessage()->getTo()[0]->getAddress());
            $this->assertSame(1, preg_match('~/c/invitations/([a-f0-9]{64})~', $body, $matches));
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
        $this->get("/c/invitations/$oldToken")->assertNotFound();
        $this->post("/c/invitations/$token", ['name' => 'New', 'password' => 'customer-password',
            'password_confirmation' => 'customer-password'])->assertRedirect("/c/organizations/{$org->id}");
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
        $this->get("/c/invitations/$token")->assertNotFound();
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
        $this->mock(CustomerMail::class)->shouldReceive('raw')->twice()->andReturnUsing(function (string $body) use (&$token): void {
            if ($token === null) {
                $token = '';
                throw new \RuntimeException('mail unavailable');
            }
            $this->assertSame(1, preg_match('~/c/invitations/([a-f0-9]{64})~', $body, $matches));
            $token = $matches[1];
        });
        $this->post($url)->assertSessionHasErrors('invitation');
        $this->get("/c/invitations/$oldToken")->assertNotFound();
        $this->get("/organizations/{$org->id}/users")->assertSee('new@example.test');
        $failedHash = $invite->fresh()->token_hash;
        $this->post($url)->assertSessionHasNoErrors();
        $this->assertNotSame($failedHash, $invite->fresh()->token_hash);
        $this->get("/c/invitations/$token")->assertOk();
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
            $this->post("/c/invitations/$token", ['name' => 'New', 'password' => 'customer-password',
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
     * Plan edits never change recorded order terms and ordering fails closed without a payment method.
     *
     * @return void
     */
    public function test_plan_catalogue_and_immutable_request_terms(): void
    {
        $this->enable();
        $manager = $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->enableStripeIntegration();
        $this->fakeStripeCatalog();
        $this->get(route('customer-plans.create', 'web-hosting'))->assertOk()
            ->assertSee('Production is included and provisioned at purchase.')
            ->assertSee('name="environments[production]"', false)
            ->assertSee('required', false);
        $placement = $this->hostingPlacement();
        $this->post(route('customer-plans.store', 'web-hosting'), ['name' => 'Launch', 'enabled' => '1', 'currency' => 'usd',
            'monthly_price' => 1200, 'yearly_price' => null, 'environments' => ['staging' => 'basic']] + $placement)
            ->assertSessionHasErrors('environments.production');
        $this->assertDatabaseCount('portal_plans', 0);
        $this->post(route('customer-plans.store', 'web-hosting'), ['name' => 'Launch', 'enabled' => '1', 'currency' => 'usd',
            'monthly_price' => 1200, 'yearly_price' => null, 'environments' => ['production' => 'basic']] + $placement)->assertSessionHasNoErrors();
        $plan = PortalPlan::firstOrFail();
        $this->assertSame('USD', $plan->currency);
        $this->assertSame('Web Hosting: Launch', $plan->name);
        $this->get(route('customer-plans.index', 'web-hosting'))->assertOk()
            ->assertSee('<a href="'.route('customer-plans.edit', $plan->id).'">Web Hosting: Launch</a>', false);
        $customer = $this->customer('owner@example.test');
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $customer->id, 'role' => 'owner']);
        $this->signInCustomer($customer);
        $record = PortalSiteRequest::create(['application' => 'meros', 'organization_id' => $org->id, 'portal_plan_id' => $plan->id,
            'title' => 'Example', 'slug' => 'example', 'admin_user' => 'admin', 'admin_email' => 'admin@example.test',
            'plan_snapshot' => $plan->snapshot() + ['price' => 1200, 'period' => 'monthly']]);
        $plan->update(['monthly_price' => 5000, 'name' => 'Changed']);
        $this->assertSame(1200, $record->fresh()->plan_snapshot['price']);
        $this->assertSame('Web Hosting: Launch', $record->fresh()->plan_snapshot['name']);
        $this->settings(['self_registration' => false, 'allow_pay_by_subscription' => false, 'allow_pay_by_invoice' => true]);
        $this->post("/c/organizations/{$org->id}/checkout", ['plan' => $plan->id, 'period' => 'monthly',
            'title' => 'Other', 'slug' => 'other', 'payment_method' => 'subscription'])->assertSessionHasErrors('payment_method');
        $this->settings(['self_registration' => false, 'allow_pay_by_subscription' => false, 'allow_pay_by_invoice' => false]);
        $this->post("/c/organizations/{$org->id}/checkout", [])->assertNotFound();
        $this->assertDatabaseCount('portal_site_requests', 1);
    }

    /**
     * Plans must include registered applications, stored in registry order, and flag applications not offered to customers.
     *
     * @return void
     */
    public function test_plan_applications_are_validated_and_ordered(): void
    {
        $this->enable();
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->enableStripeIntegration();
        $this->fakeStripeCatalog();
        $this->registerTestApplication('laravel');
        $placement = $this->hostingPlacement();
        $this->get(route('customer-plans.create', 'web-hosting'))->assertOk()
            ->assertSee('name="applications[]" value="meros"', false)->assertSee('name="applications[]" value="laravel"', false)
            ->assertSee(Copy::text('pages.services.web-hosting-plan.application-not-offered'));
        $input = ['name' => 'Launch', 'enabled' => '1', 'currency' => 'USD', 'monthly_price' => 1200,
            'environments' => ['production' => 'basic']] + $placement;
        $this->post(route('customer-plans.store', 'web-hosting'), ['applications' => []] + $input)
            ->assertSessionHasErrors(['applications' => Copy::text('messages.plans.application-required')]);
        $this->post(route('customer-plans.store', 'web-hosting'), ['applications' => ['unknown']] + $input)
            ->assertSessionHasErrors('applications.0');
        $this->assertDatabaseCount('portal_plans', 0);
        $this->post(route('customer-plans.store', 'web-hosting'), ['applications' => ['laravel', 'meros']] + $input)
            ->assertSessionHasNoErrors();
        $this->assertSame(['meros', 'laravel'], PortalPlan::sole()->applications);
    }

    /**
     * Domain inclusion requires an offered environment and remains fixed in purchased terms.
     *
     * @return void
     */
    public function test_plan_domain_inclusions_are_validated_and_snapshotted(): void
    {
        $this->enable();
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $input = ['name' => 'Launch', 'enabled' => '1', 'currency' => 'USD',
            'monthly_price' => 1200, 'yearly_price' => 12000, 'environments' => ['production' => 'basic'],
            'domain_enabled' => ['production' => '1']] + $this->hostingPlacement();
        $this->enableStripeIntegration();
        $this->fakeStripeCatalog();
        $this->post(route('customer-plans.store', 'web-hosting'), $input)->assertSessionHasNoErrors();
        $plan = PortalPlan::firstOrFail();
        $this->get(route('customer-plans.edit', $plan->id))->assertOk()
            ->assertSee('Edit Web Hosting Plan')->assertSee('value="Launch"', false)
            ->assertSee('Price the plan accordingly.')
            ->assertDontSee('name="domain_prices[production][yearly]"', false);
        $snapshot = $plan->snapshot();
        $this->assertSame(['production'], $snapshot['included_domains']);
        $plan->update(['included_domains' => []]);
        $this->assertSame(['production'], $snapshot['included_domains']);
        $this->assertNotSame($plan->checkoutTermsToken($snapshot), $plan->checkoutTermsToken($plan->snapshot()));

        $input['domain_enabled'] = ['staging' => '1'];
        $this->post(route('customer-plans.store', 'web-hosting'), $input)->assertSessionHasErrors('domain_enabled.staging');
        $this->assertDatabaseCount('portal_plans', 1);
    }

    /**
     * Analytics inclusion is a validated plan term that purchased terms keep.
     *
     * @return void
     */
    public function test_plan_analytics_inclusion_is_validated_and_snapshotted(): void
    {
        $this->enable();
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->enableStripeIntegration();
        $this->fakeStripeCatalog();
        $input = ['name' => 'Launch', 'enabled' => '1', 'currency' => 'USD', 'monthly_price' => 1200,
            'environments' => ['production' => 'basic']] + $this->hostingPlacement();
        $this->get(route('customer-plans.create', 'web-hosting'))->assertOk()
            ->assertSee('name="includes_analytics" value="1"', false);
        $this->post(route('customer-plans.store', 'web-hosting'), ['includes_analytics' => 'maybe'] + $input)
            ->assertSessionHasErrors('includes_analytics');
        $this->post(route('customer-plans.store', 'web-hosting'), ['includes_analytics' => '1'] + $input)->assertSessionHasNoErrors();
        $plan = PortalPlan::sole();
        $this->assertTrue($plan->includes_analytics);
        $snapshot = $plan->snapshot();
        $this->assertTrue($snapshot['includes_analytics']);
        $this->assertStringContainsString('Analytics', WebHosting::describe($plan->only(['applications', 'environments', 'included_domains', 'includes_analytics'])));
        $plan->update(['includes_analytics' => false]);
        $this->assertFalse($plan->snapshot()['includes_analytics']);
        $this->assertNotSame($plan->checkoutTermsToken($snapshot), $plan->checkoutTermsToken($plan->snapshot()));
    }

    /**
     * A plan needs a machine size and offered locations, and sells only where an enabled pool serves that size.
     *
     * @return void
     */
    public function test_plan_sells_only_in_locations_served_by_a_pool_of_its_machine_size(): void
    {
        $this->enable();
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->enableStripeIntegration();
        $this->fakeStripeCatalog();
        $this->get(route('customer-plans.create', 'web-hosting'))->assertOk()
            ->assertSee(Copy::text('pages.worker-pools.prerequisites'));
        $size = DB::table('provider_sizes')->insertGetId([
            'provider' => 'Katapult', 'name' => 'Rock 8', 'memory_gb' => 8, 'cpu_cores' => 4,
            'storage_gb' => 125, 'usage' => 'shared',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $london = Location::create(['name' => 'London']);
        $input = ['name' => 'Launch', 'enabled' => '1', 'currency' => 'USD', 'monthly_price' => 1200,
            'environments' => ['production' => 'basic'], 'applications' => ['meros']];
        $response = $this->get(route('customer-plans.create', 'web-hosting'))->assertOk()
            ->assertSee('Rock 8')->assertSee('name="location_ids[]" value="'.$london->id.'"', false)
            ->assertDontSee(Copy::text('pages.worker-pools.prerequisites'))->assertDontSee('name="worker_pool_id"', false)
            ->assertSee('How this plan uses infrastructure');
        $document = new \DOMDocument;
        $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($document);
        $this->assertCount(1, $xpath->query('//h1//button[@data-aeris-guide and @aria-label="Help with Create Web Hosting Plan"]'));
        $guide = $xpath->query('//h1//template')->item(0);
        $this->assertNotNull($guide);
        $form = $xpath->query('//form[@action="'.route('customer-plans.store', 'web-hosting').'"]')->item(0);
        $this->assertNotNull($form);
        foreach ([
            'Choose a required production size and any development or staging sizes to include.',
            'Production is included and provisioned at purchase.',
            'Custom domains are included in the hosting price, not billed separately.',
        ] as $text) {
            $this->assertStringContainsString($text, $guide->textContent);
            $this->assertStringNotContainsString($text, $form->textContent);
        }
        $this->assertCount(1, $xpath->query('//section[h3[contains(text(), "How this plan uses infrastructure")]]/div[contains(@class, "bg-surface-muted") and contains(@class, "border")]'));

        $this->post(route('customer-plans.store', 'web-hosting'), $input)->assertSessionHasErrors(['provider_size_id', 'location_ids']);
        $this->post(route('customer-plans.store', 'web-hosting'), $input + ['provider_size_id' => $size, 'location_ids' => [$london->id, $london->id]])
            ->assertSessionHasErrors('location_ids.1');
        $this->assertDatabaseCount('portal_plans', 0);
        $this->post(route('customer-plans.store', 'web-hosting'), $input + ['provider_size_id' => $size, 'location_ids' => [$london->id]])
            ->assertSessionHasNoErrors();
        $plan = PortalPlan::firstOrFail();
        $this->assertSame([$size, [$london->id]], [$plan->provider_size_id, $plan->locations->pluck('id')->all()]);
        $this->assertFalse($plan->choice(EnvironmentSizes::current())['available']);
        $this->get(route('customer-plans.index', 'web-hosting'))
            ->assertSee(Copy::text('pages.provider-sizes.plan-unserved', ['locations' => 'London']));
        $this->put(route('infrastructure.provider-sizes.update'), [
            'catalog_ready' => 1, 'version' => 0,
        ])->assertSessionHasErrors('sizes');
        $this->assertDatabaseHas('provider_sizes', ['id' => $size]);
        try {
            $plan->snapshot();
            $this->fail('A plan must not be purchased where no pool serves its machine size.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('location', $exception->errors());
        }

        WorkerPool::create(['name' => 'Rock 8 · London', 'mode' => 'shared', 'provider_size_id' => $size, 'location_id' => $london->id]);
        $plan = $plan->fresh();
        $this->assertTrue($plan->choice(EnvironmentSizes::current())['available']);
        $snapshot = $plan->snapshot();
        $this->assertSame([$size, $london->id], [$snapshot['provider_size']['id'], $snapshot['location']['id']]);
        $this->assertArrayNotHasKey('max_environments', $snapshot['provider_size']);
        $this->get(route('customer-plans.index', 'web-hosting'))
            ->assertDontSee(Copy::text('pages.provider-sizes.plan-unserved', ['locations' => 'London']));
        $plan->update(['environments' => ['production' => 'advanced', 'staging' => 'advanced', 'development' => 'advanced']]);
        $this->assertFalse($plan->fresh()->choice(EnvironmentSizes::current())['available']);
        $this->get(route('customer-plans.index', 'web-hosting'))->assertSee(Copy::text('pages.provider-sizes.plan-inactive'));
        try {
            $plan->fresh()->snapshot();
            $this->fail('A plan must fit the usable capacity of its machine size.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('plan', $exception->errors());
        }
    }

    /**
     * Repricing a plan uses the instance currency and requires newly entered amounts.
     *
     * @return void
     */
    public function test_plan_repricing_uses_the_instance_currency(): void
    {
        $this->enable();
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->enableStripeIntegration();
        $calls = $this->fakeStripeCatalog();
        $placement = $this->hostingPlacement();
        $plan = PortalPlan::create(['applications' => ['meros'], 'name' => 'Launch', 'service_type' => 'web-hosting',
            'enabled' => true, 'currency' => 'USD', 'monthly_price' => 1200, 'environments' => ['production' => 'basic']] + $placement);
        $this->put(route('settings.currency.update'), ['currency' => 'GBP', 'expected_currency' => 'USD'])
            ->assertSessionHasNoErrors();
        $this->get(route('customer-plans.edit', $plan->id))->assertOk()
            ->assertSee('Enter new prices in the instance currency')
            ->assertSee('name="monthly_price" type="number" min="1" value=""', false);
        $input = ['name' => 'Launch', 'enabled' => '1', 'currency' => 'USD', 'monthly_price' => 1200,
            'environments' => ['production' => 'basic']] + $placement;
        $this->put(route('customer-plans.update', $plan->id), $input)->assertSessionHasErrors('currency');
        $this->assertCount(0, $calls);
        $input['currency'] = 'GBP';
        $input['monthly_price'] = 1000;
        $this->put(route('customer-plans.update', $plan->id), $input)->assertSessionHasNoErrors();
        $this->assertSame('GBP', $plan->fresh()->currency);
        $this->assertSame(1000, $plan->fresh()->monthly_price);
        $this->assertSame('gbp', $calls[1][1]['currency']);
    }

    /**
     * Plans are published as Stripe products whose prices follow catalogue changes and bill matching orders.
     *
     * @return void
     */
    public function test_plans_are_linked_to_stripe_products_and_prices(): void
    {
        $this->enable();
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $input = ['name' => 'Launch', 'enabled' => '1', 'currency' => 'USD', 'monthly_price' => '1200', 'yearly_price' => '',
            'environments' => ['production' => 'basic'], 'domain_enabled' => ['production' => '1']] + $this->hostingPlacement();
        $this->get(route('customer-plans.index', 'web-hosting'))->assertOk()->assertSee('Configure and enable Stripe')->assertDontSee('Create Web Hosting Plan');
        $this->post(route('customer-plans.store', 'web-hosting'), $input)->assertSessionHasErrors('stripe');
        $this->assertDatabaseCount('portal_plans', 0);

        $this->enableStripeIntegration();
        $calls = $this->fakeStripeCatalog();
        $this->post(route('customer-plans.store', 'web-hosting'), $input)->assertSessionHasNoErrors();
        $plan = PortalPlan::firstOrFail();
        $this->assertSame(['POST /v1/products', 'POST /v1/prices'], array_column($calls->all(), 0));
        $this->assertSame('Web Hosting: Launch', $calls[0][1]['name']);
        $this->assertSame('Meros (WP), Production: Basic with custom domain', $calls[0][1]['description']);
        $this->assertSame((string) $plan->id, $calls[0][1]['metadata']['aeris_plan_id']);
        $this->assertSame(['prod_1', 'price_2', null, false], [$plan->stripe_product_id, $plan->stripe_monthly_price_id,
            $plan->stripe_yearly_price_id, $plan->stripe_livemode]);
        $this->assertSame(['product' => 'prod_1', 'unit_amount' => '1200', 'currency' => 'usd', 'interval' => 'month'],
            ['product' => $calls[1][1]['product'], 'unit_amount' => (string) $calls[1][1]['unit_amount'],
                'currency' => $calls[1][1]['currency'], 'interval' => $calls[1][1]['recurring']['interval']]);
        $this->get(route('customer-plans.index', 'web-hosting'))->assertOk()->assertSee('prod_1')->assertSee('Sync with Stripe');

        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $request = PortalSiteRequest::create(['application' => 'meros', 'organization_id' => $org->id, 'portal_plan_id' => $plan->id,
            'title' => 'Example', 'slug' => 'example', 'plan_snapshot' => $plan->snapshot() + ['price' => 1200, 'period' => 'monthly']]);
        $this->assertSame(['price' => 'price_2'], app(StripePlanCatalog::class)->lineItem($request));

        $calls->splice(0);
        $this->put(route('customer-plans.update', $plan->id), ['name' => 'Launch Plus', 'monthly_price' => '1500', 'yearly_price' => '15000'] + $input)
            ->assertSessionHasNoErrors();
        $plan->refresh();
        $this->assertSame(['POST /v1/products/prod_1', 'POST /v1/prices', 'POST /v1/prices', 'POST /v1/prices/price_2'],
            array_column($calls->all(), 0));
        $this->assertSame('false', (string) $calls[3][1]['active']);
        $this->assertSame(['Web Hosting: Launch Plus', 'price_3', 'price_4'], [$plan->name, $plan->stripe_monthly_price_id, $plan->stripe_yearly_price_id]);
        $this->assertSame(['price_data' => ['currency' => 'usd', 'unit_amount' => 1200, 'recurring' => ['interval' => 'month'],
            'product' => 'prod_1']], app(StripePlanCatalog::class)->lineItem($request->fresh()));

        $calls->splice(0);
        $this->put(route('customer-plans.update', $plan->id), ['name' => 'Web Hosting: Renamed', 'monthly_price' => '1500', 'yearly_price' => '15000'] + $input)
            ->assertSessionHasNoErrors();
        $this->assertSame(['POST /v1/products/prod_1'], array_column($calls->all(), 0));

        $calls->splice(0);
        $this->put(route('customer-plans.update', $plan->id), ['name' => 'Rejected', 'monthly_price' => '999'] + $input)
            ->assertSessionHasErrors('stripe');
        $this->assertSame(['Web Hosting: Renamed', 1500], [$plan->fresh()->name, $plan->fresh()->monthly_price]);
        $this->assertNotContains('POST /v1/prices/price_3', array_column($calls->all(), 0));

        $legacy = PortalPlan::create(['applications' => ['meros'], 'name' => 'Legacy', 'enabled' => true, 'currency' => 'USD', 'monthly_price' => 900,
            'environments' => ['production' => 'basic']] + $this->hostingPlacement());
        $this->assertNull(app(StripePlanCatalog::class)->lineItem(PortalSiteRequest::create(['application' => 'meros', 'organization_id' => $org->id,
            'portal_plan_id' => $legacy->id, 'title' => 'Legacy', 'slug' => 'legacy',
            'plan_snapshot' => $legacy->snapshot() + ['price' => 900, 'period' => 'monthly']])));
        $this->get(route('customer-plans.index', 'web-hosting'))->assertSee('Link to Stripe')->assertSee('Unlinked plans still sell');
        $calls->splice(0);
        $this->post(route('customer-plans.stripe', $legacy->id))->assertSessionHasNoErrors();
        $this->assertSame(['POST /v1/products', 'POST /v1/prices'], array_column($calls->all(), 0));
        $this->assertNotNull($legacy->fresh()->stripe_monthly_price_id);
        $this->assertSame('Web Hosting: Legacy', $legacy->fresh()->name);

        $calls->splice(0);
        $this->post(route('customer-plans.archive', $plan->id))->assertSessionHasNoErrors();
        $this->assertSame([['POST /v1/products/prod_1', ['active' => 'false']]], $calls->all());
        $this->assertNotNull($plan->fresh()->archived_at);
        $this->assertNull(app(StripePlanCatalog::class)->lineItem($request->fresh()));
    }

    /**
     * Archived plans remain viewable from lookup links without offering edits.
     *
     * @return void
     */
    public function test_archived_plan_is_linked_and_read_only(): void
    {
        $this->enable();
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $plan = PortalPlan::create(['applications' => ['meros'], 'name' => 'Archived plan', 'enabled' => false, 'archived_at' => now(),
            'currency' => 'USD', 'monthly_price' => 1000, 'environments' => ['production' => 'basic']]);
        $this->get(route('customer-plans.index', 'web-hosting'))->assertOk()
            ->assertSee('<a href="'.route('customer-plans.edit', $plan->id).'">Archived plan</a>', false);
        $this->get(route('customer-plans.edit', $plan->id))->assertOk()
            ->assertSee('<nav class="breadcrumb" aria-label="Breadcrumb"><a href="'.route('customer-plans.index', 'web-hosting').'">Web Hosting Plans</a> / <span aria-current="page">Archived plan</span></nav>', false)
            ->assertSee('This plan is archived and cannot be changed.')
            ->assertSee('<fieldset class="mt-0" disabled>', false)->assertDontSee('Save plan');
    }

    /**
     * Plan actions distinguish syncing, archiving and deleting without duplicating the plan link.
     *
     * @return void
     */
    public function test_plan_actions_use_distinct_accessible_icons(): void
    {
        $this->enable();
        $this->enableStripeIntegration();
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $active = PortalPlan::create(['applications' => ['meros'], 'name' => 'Active plan', 'currency' => 'USD', 'environments' => []]);
        $active->forceFill(['stripe_product_id' => 'prod_1', 'stripe_livemode' => false])->save();
        $archived = PortalPlan::create(['applications' => ['meros'], 'name' => 'Archived plan', 'currency' => 'USD', 'environments' => [], 'archived_at' => now()]);
        $unlinked = PortalPlan::create(['applications' => ['meros'], 'name' => 'Unlinked plan', 'currency' => 'USD', 'environments' => []]);

        $response = $this->get(route('customer-plans.index', 'web-hosting'))->assertOk();
        $document = new \DOMDocument;
        $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($document);

        foreach ([
            [route('customer-plans.stripe', $active->id), 'Sync with Stripe: Active plan', '#icon-refresh'],
            [route('customer-plans.stripe', $unlinked->id), 'Link to Stripe: Unlinked plan', '#icon-refresh'],
            [route('customer-plans.archive', $active->id), 'Archive Active plan', '#icon-archive'],
            [route('customer-plans.destroy', $active->id), 'Delete Active plan', '#icon-delete'],
            [route('customer-plans.destroy', $archived->id), 'Delete Archived plan', '#icon-delete'],
        ] as [$action, $label, $icon]) {
            $buttons = $xpath->query('//form[@action="'.$action.'"]/button[@aria-label="'.$label.'" and @title="'.$label.'"]//*[local-name()="use" and @href="'.$icon.'"]');
            $this->assertCount(1, $buttons);
        }

        $this->assertCount(0, $xpath->query('//form[@action="'.route('customer-plans.archive', $archived->id).'"]'));
        $this->assertCount(0, $xpath->query('//form[@action="'.route('customer-plans.stripe', $archived->id).'"]'));
        $this->assertCount(1, $xpath->query('//a[@href="'.route('customer-plans.edit', $active->id).'"]'));
        $this->assertCount(0, $xpath->query('//td//a[contains(@class, "icon-action")]'));
    }

    /**
     * Unused active and archived plans can be deleted while their Stripe products are retained inactive.
     *
     * @return void
     */
    public function test_operator_deletes_unused_plans_and_archives_their_stripe_products(): void
    {
        $this->enable();
        $this->enableStripeIntegration();
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $calls = $this->fakeStripeCatalog();
        foreach ([false, true] as $archived) {
            $plan = PortalPlan::create(['applications' => ['meros'], 'name' => 'Unused plan', 'enabled' => ! $archived,
                'archived_at' => $archived ? now() : null, 'currency' => 'USD', 'monthly_price' => 1000,
                'environments' => ['production' => 'basic']]);
            $plan->forceFill(['stripe_product_id' => 'prod_1', 'stripe_livemode' => false])->save();
            $this->get(route('customer-plans.index', 'web-hosting'))->assertSee('aria-label="Delete Unused plan"', false);
            $this->delete(route('customer-plans.destroy', $plan->id))->assertSessionHasNoErrors()
                ->assertRedirect(route('customer-plans.index', 'web-hosting'));
            $this->assertModelMissing($plan);
        }
        $this->assertSame([
            ['POST /v1/products/prod_1', ['active' => 'false']],
            ['POST /v1/products/prod_1', ['active' => 'false']],
        ], $calls->all());
        $unlinked = PortalPlan::create(['applications' => ['meros'], 'name' => 'Unlinked', 'currency' => 'USD', 'environments' => []]);
        $this->delete(route('customer-plans.destroy', $unlinked->id))->assertSessionHasNoErrors();
        $this->assertModelMissing($unlinked);
    }

    /**
     * Subscription history and outstanding plan references prevent deletion in the UI and endpoint.
     *
     * @return void
     */
    public function test_plan_deletion_rejects_subscriptions_orders_and_offers(): void
    {
        $this->enable();
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        foreach (['active', 'cancelled', 'order', 'offer'] as $reference) {
            $plan = PortalPlan::create(['applications' => ['meros'], 'name' => 'Used '.$reference, 'currency' => 'USD', 'environments' => []]);
            $fields = ['organization_id' => $org->id, 'portal_plan_id' => $plan->id];
            if ($reference === 'order') {
                PortalSiteRequest::create($fields + ['application' => 'meros', 'title' => 'Pending', 'slug' => 'pending', 'plan_snapshot' => []]);
            } elseif ($reference === 'offer') {
                ServiceOffer::create($fields + ['service_type' => 'web-hosting', 'period' => 'monthly', 'details' => []]);
            } else {
                ServiceSubscription::create($fields + ['service_type' => 'web-hosting', 'title' => 'Service',
                    'billing_status' => $reference]);
            }
            $this->get(route('customer-plans.index', 'web-hosting'))
                ->assertDontSee('aria-label="Delete '.$plan->name.'"', false);
            $this->delete(route('customer-plans.destroy', $plan->id))->assertSessionHasErrors('plan');
            $this->assertModelExists($plan);
        }
        Http::assertNothingSent();
    }

    /**
     * Stripe failures, wrong modes and unauthorized operators cannot remove a plan.
     *
     * @return void
     */
    public function test_plan_deletion_preserves_plan_when_stripe_or_authorization_rejects_it(): void
    {
        $this->enable();
        $this->enableStripeIntegration();
        $operator = $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $plan = PortalPlan::create(['applications' => ['meros'], 'name' => 'Retained', 'currency' => 'USD', 'environments' => []]);
        $plan->forceFill(['stripe_product_id' => 'prod_retained', 'stripe_livemode' => true])->save();
        $url = route('customer-plans.destroy', $plan->id);
        $this->delete($url)->assertSessionHasErrors('stripe');
        Http::assertNothingSent();
        $plan->forceFill(['stripe_livemode' => false])->save();
        Http::fake(['api.stripe.com/*' => Http::response(['error' => ['message' => 'Refused']], 400)]);
        $this->delete($url)->assertSessionHasErrors('stripe');
        $this->assertModelExists($plan);
        $operator->update(['role' => PortalRole::ViewOnly]);
        $this->delete($url)->assertForbidden();
        $this->assertModelExists($plan);
    }

    /**
     * Organization owners can verify their domains without granting site routing access.
     *
     * @return void
     */
    public function test_customer_owner_can_claim_and_verify_an_organization_domain(): void
    {
        $this->enable();
        Integration::create(['provider' => 'cloudflare', 'enabled' => true,
            'credentials' => ['token' => 'connected-test-token'],
            'settings' => ['connected' => true, 'account_id' => str_repeat('a', 32), 'domains_enabled' => true]]);
        $owner = $this->customer('owner@example.test');
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $owner->id, 'role' => 'owner']);
        $this->signInCustomer($owner);
        $path = route('customer.domains.index', $org->id);
        $this->post($path, ['hostname' => 'Example.COM'])->assertRedirect($path)->assertSessionHasNoErrors();
        $claim = $org->domains()->firstOrFail();
        $this->assertSame('example.com', $claim->hostname);
        $this->get($path)->assertOk()->assertSee('_aeris-verification.example.com')
            ->assertSee('aeris-domain-verification='.$claim->verification_token)
            ->assertSee('whose hosting plan includes it');
        $dns = Mockery::mock(DomainDns::class);
        $dns->shouldReceive('txtRecords')->twice()->with('_aeris-verification.example.com')
            ->andReturn(['wrong'], ['aeris-domain-verification='.$claim->verification_token]);
        $this->app->instance(DomainDns::class, $dns);
        $this->post(route('customer.domains.verify', [$org->id, $claim->id]))->assertSessionHasErrors('domain');
        $this->assertNull($claim->fresh()->verified_at);
        $this->post(route('customer.domains.verify', [$org->id, $claim->id]))->assertSessionHasNoErrors();
        $this->assertNotNull($claim->fresh()->verified_at);
        $this->assertNull($claim->cloudflareHostname);
    }

    /**
     * Domain claims and challenges remain scoped to organization owners.
     *
     * @return void
     */
    public function test_customer_domains_reject_other_roles_and_foreign_claims(): void
    {
        $this->enable();
        $owner = $this->customer('owner@example.test');
        $admin = $this->customer('admin@example.test');
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $owner->id, 'role' => 'owner']);
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $admin->id, 'role' => 'site_admin']);
        $foreign = $other->domains()->create(['hostname' => 'foreign.example', 'verification_token' => str_repeat('a', 64)]);
        $this->signInCustomer($admin);
        $this->get(route('customer.domains.index', $org->id))->assertForbidden();
        $this->post(route('customer.domains.store', $org->id), ['hostname' => 'example.com'])->assertForbidden();
        $this->post(route('customer.domains.verify', [$org->id, $foreign->id]))->assertForbidden();
        $this->signInCustomer($owner);
        $this->get(route('customer.domains.index', $other->id))->assertNotFound();
        $this->post(route('customer.domains.verify', [$org->id, $foreign->id]))->assertNotFound();
        $this->assertNull($foreign->fresh()->verified_at);
    }

    /**
     * Ownership is rechecked after DNS returns and before the claim is committed.
     *
     * @return void
     */
    public function test_domain_verification_rechecks_customer_ownership_after_dns(): void
    {
        $this->enable();
        $owner = $this->customer('owner@example.test');
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $membership = PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $owner->id, 'role' => 'owner']);
        $domain = $org->domains()->create(['hostname' => 'example.com', 'verification_token' => str_repeat('a', 64)]);
        $this->signInCustomer($owner);
        $dns = Mockery::mock(DomainDns::class);
        $dns->shouldReceive('txtRecords')->once()->andReturnUsing(function () use ($membership, $domain): array {
            $membership->update(['role' => 'reader']);

            return ['aeris-domain-verification='.$domain->verification_token];
        });
        $this->app->instance(DomainDns::class, $dns);
        $this->post(route('customer.domains.verify', [$org->id, $domain->id]))->assertForbidden();
        $this->assertNull($domain->fresh()->verified_at);
    }

    /**
     * Customers can remove only unused claims without a provider resource.
     *
     * @return void
     */
    public function test_customer_cannot_remove_a_domain_in_use_or_with_a_provider_resource(): void
    {
        $this->enable();
        $owner = $this->customer('owner@example.test');
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $owner->id, 'role' => 'owner']);
        $domain = $org->domains()->create(['hostname' => 'example.com', 'verification_token' => str_repeat('a', 64)]);
        $site = $org->sites()->create(['application' => 'meros', 'title' => 'Example', 'slug' => 'example']);
        $environment = $site->environments()->create(['name' => 'production', 'worker_site_slug' => 'example',
            'status' => 'ready', 'url' => 'https://example.com']);
        $this->signInCustomer($owner);
        $url = route('customer.domains.destroy', [$org->id, $domain->id]);
        $this->delete($url)->assertSessionHasErrors('domain');
        $this->assertDatabaseHas('organization_domains', ['id' => $domain->id]);
        $environment->update(['url' => 'https://default.example.test']);
        $resource = $domain->cloudflareHostname()->create(['zone_id' => str_repeat('a', 32),
            'request_key' => '22222222-2222-4222-8222-222222222222', 'state' => 'preparing']);
        $this->delete($url)->assertSessionHasErrors('domain');
        $this->assertDatabaseHas('organization_domains', ['id' => $domain->id]);
        $resource->delete();
        $addressClaim = SiteAddressClaim::create(['hostname' => $domain->hostname, 'site_environment_id' => $environment->id]);
        $this->delete($url)->assertSessionHasErrors('domain');
        $this->assertDatabaseHas('organization_domains', ['id' => $domain->id]);
        $addressClaim->delete();
        $this->delete($url)->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('organization_domains', ['id' => $domain->id]);
    }

    /**
     * Ready pay-by-invoice orders receive one recurring emailed-invoice subscription with recorded terms.
     *
     * @return void
     */
    public function test_request_billing_reconciles_an_unknown_subscription_creation_without_duplicate(): void
    {
        $this->enable();
        $owner = $this->customer('owner@example.test');
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $plan = PortalPlan::create(['applications' => ['meros'], 'name' => 'Launch', 'enabled' => true, 'currency' => 'USD',
            'monthly_price' => 1200, 'yearly_price' => 12000, 'environments' => ['production' => 'basic']] + $this->hostingPlacement());
        $site = $org->sites()->create(['application' => 'meros', 'title' => 'Example', 'slug' => 'example']);
        $record = PortalSiteRequest::create(['application' => 'meros', 'organization_id' => $org->id, 'portal_user_id' => $owner->id,
            'portal_plan_id' => $plan->id, 'site_id' => $site->id, 'title' => 'Example', 'slug' => 'example',
            'admin_user' => 'admin', 'admin_email' => 'admin@example.test',
            'plan_snapshot' => $plan->snapshot() + ['price' => 1200, 'period' => 'monthly'],
            'status' => 'submitted']);
        $record->subscription->update(['billing_status' => 'setup_pending', 'invoice_due_days' => 14, 'payment_method' => 'invoice']);
        $this->enableStripeIntegration();
        $periodEnd = now()->addMonth()->timestamp;
        $subscription = null;
        $subscriptionPosts = 0;
        $subscriptionPayload = [];
        $productPayload = [];
        Http::fake(function ($request) use ($periodEnd, $record, $org, $site, &$subscription, &$subscriptionPosts, &$subscriptionPayload, &$productPayload) {
            if ($request->url() === 'https://api.stripe.com/v1/customers') {
                return Http::response(['id' => 'cus_testrequest'], 200);
            }
            if ($request->url() === 'https://api.stripe.com/v1/products') {
                $productPayload = $request->data();

                return Http::response(['id' => 'prod_testrequest', 'livemode' => false, 'metadata' => $request->data()['metadata']], 200);
            }
            if (parse_url($request->url(), PHP_URL_PATH) === '/v1/subscriptions' && $request->method() === 'GET') {
                return Http::response(['data' => $subscription === null ? [] : [$subscription], 'has_more' => false], 200);
            }
            if (parse_url($request->url(), PHP_URL_PATH) === '/v1/subscriptions' && $request->method() === 'POST') {
                $subscriptionPosts++;
                $data = $request->data();
                $subscriptionPayload = $data;
                $price = $data['items'][0]['price_data'];
                if (isset($price['product_data']) || ($price['product'] ?? null) !== 'prod_testrequest') {
                    return Http::response(['error' => ['code' => 'parameter_unknown', 'message' => 'Received unknown parameter: items[0][price_data][product_data].']], 400);
                }
                $subscription = ['id' => 'sub_testrequest', 'customer' => 'cus_testrequest',
                    'collection_method' => $data['collection_method'], 'days_until_due' => $data['days_until_due'],
                    'status' => 'active', 'livemode' => false, 'metadata' => [
                        'aeris_subscription_id' => (string) $record->subscription->id, 'aeris_service_type' => 'web-hosting',
                        'aeris_request_id' => (string) $record->id, 'aeris_organization_id' => (string) $org->id,
                        'aeris_site_id' => (string) $site->id],
                    'items' => ['data' => [['current_period_end' => $periodEnd, 'price' => [
                        'unit_amount' => $price['unit_amount'], 'currency' => $price['currency'],
                        'recurring' => ['interval' => $price['recurring']['interval']],
                    ]]]]];

                throw new ConnectionException('Stripe created the subscription but the response was lost.');
            }

            return Http::response([], 404);
        });
        app(CustomerRequestBilling::class)->ensureSubscription($record->id);

        $billing = $record->subscription()->firstOrFail();
        $this->assertSame('setup_uncertain', $billing->billing_status);
        $this->assertNull($billing->stripe_subscription_id);
        $record->update(['billing_retry_at' => now()->subMinute()]);
        app(CustomerRequestBilling::class)->ensureSubscription($record->id);
        $billing->refresh();
        $this->assertSame('sub_testrequest', $billing->stripe_subscription_id);
        $this->assertSame('active', $billing->billing_status);
        $this->assertSame(14, $billing->invoice_due_days);
        $this->assertSame($periodEnd, $billing->billing_period_end->timestamp);
        $this->assertSame((string) $billing->id, $subscriptionPayload['metadata']['aeris_subscription_id']);
        $this->assertSame('web-hosting', $subscriptionPayload['metadata']['aeris_service_type']);
        $this->assertSame('send_invoice', $subscriptionPayload['collection_method']);
        $this->assertSame(14, (int) $subscriptionPayload['days_until_due']);
        $this->assertSame(1200, (int) $subscriptionPayload['items'][0]['price_data']['unit_amount']);
        $this->assertSame('month', $subscriptionPayload['items'][0]['price_data']['recurring']['interval']);
        $this->assertSame('prod_testrequest', $subscriptionPayload['items'][0]['price_data']['product']);
        $this->assertSame('Alpha — Example', $productPayload['name']);
        $this->assertSame('prod_testrequest', $billing->stripe_product_id);
        $this->assertSame(1, $subscriptionPosts);
    }

    /**
     * A Stripe rejection stops automatic retries, tells operators why and lets them retry once fixed.
     *
     * @return void
     */
    public function test_rejected_request_billing_is_reported_to_operators_and_can_be_retried(): void
    {
        $this->enable();
        $owner = $this->customer('owner@example.test');
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $plan = PortalPlan::create(['applications' => ['meros'], 'name' => 'Launch', 'enabled' => true, 'currency' => 'USD',
            'monthly_price' => 1200, 'yearly_price' => 12000, 'environments' => ['production' => 'basic']] + $this->hostingPlacement());
        $site = $org->sites()->create(['application' => 'meros', 'title' => 'Example', 'slug' => 'example']);
        $record = PortalSiteRequest::create(['application' => 'meros', 'organization_id' => $org->id, 'portal_user_id' => $owner->id,
            'portal_plan_id' => $plan->id, 'site_id' => $site->id, 'title' => 'Example', 'slug' => 'example',
            'admin_user' => 'admin', 'admin_email' => 'admin@example.test',
            'plan_snapshot' => $plan->snapshot() + ['price' => 1200, 'period' => 'monthly'],
            'status' => 'submitted']);
        $record->subscription->update(['billing_status' => 'setup_pending', 'invoice_due_days' => 14, 'payment_method' => 'invoice']);
        $purchase = PortalPurchase::create(['organization_id' => $org->id, 'portal_site_request_id' => $record->id,
            'reference' => str_repeat('a', 32), 'hold_id' => str_repeat('b', 32), 'hold_environments' => [], 'state' => 'ready']);
        $plan->forceFill(['stripe_product_id' => 'prod_plan', 'stripe_monthly_price_id' => 'price_plan', 'stripe_livemode' => false])->save();
        $this->enableStripeIntegration();
        Http::fake(function ($request) use ($record) {
            return match (parse_url($request->url(), PHP_URL_PATH)) {
                '/v1/customers' => Http::response(['id' => 'cus_testrequest'], 200),
                '/v1/products' => Http::response(['id' => 'prod_testrequest', 'livemode' => false,
                    'metadata' => ['aeris_request_id' => (string) $record->id]], 200),
                '/v1/subscriptions' => $request->method() === 'GET' ? Http::response(['data' => [], 'has_more' => false], 200)
                    : Http::response(['error' => ['code' => 'resource_missing', 'message' => 'No such customer.']], 400),
                default => Http::response([], 404),
            };
        });

        app(CustomerRequestBilling::class)->ensureSubscription($record->id);

        Http::assertSent(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/v1/subscriptions')
            && $request['items'] === [['price' => 'price_plan']] && $request['description'] === 'Alpha — Example'
            && $request['metadata']['aeris_plan_id'] === (string) $plan->id);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/v1/products'));
        $record->refresh();
        $this->assertSame('setup_failed', $record->subscription->billing_status);
        $this->assertNull($record->billing_retry_at);
        $this->assertSame('Stripe HTTP 400 — resource_missing: No such customer.', $record->subscription->billing_error);
        $this->enable();
        $operator = User::factory()->create(['role' => 'super_admin']);
        $this->actingAs($operator)->withSession(['auth.password_confirmed_at' => time()])->get(route('customer-orders.show', $purchase->id))->assertOk()
            ->assertSee('No such customer.')->assertSee('Developers → Logs', false)->assertSee('Retry billing setup');
        $this->get(route('customer-orders.index'))->assertSee('Needs attention');
        $this->post(route('customer-orders.billing.retry', $purchase->id))->assertSessionHas('status');
        $this->assertSame('setup_pending', $record->subscription()->firstOrFail()->billing_status);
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
        $this->get('/c/account')->assertOk();
        $this->put('/c/account/password', ['current_password' => 'incorrect',
            'password' => 'new-customer-password', 'password_confirmation' => 'new-customer-password'])
            ->assertSessionHasErrors('current_password');
        $this->put('/c/account/password', ['current_password' => 'customer-password',
            'password' => 'new-customer-password', 'password_confirmation' => 'new-customer-password'])
            ->assertSessionHasNoErrors();
        $this->get('/c/account')->assertOk();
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
        $plan = PortalPlan::create(['applications' => ['meros'], 'name' => 'Launch', 'enabled' => true, 'currency' => 'USD', 'monthly_price' => 1200,
            'environments' => ['development' => 'basic', 'production' => 'advanced']] + $this->hostingPlacement());
        $snapshot = $plan->snapshot() + ['price' => 1200, 'period' => 'monthly'];
        $resources = array_map(fn ($size) => $size['allocation'], $snapshot['environments']);
        $site = $org->sites()->create(['application' => 'meros', 'slug' => 'example', 'title' => 'Example', 'resource_plan' => $resources]);
        $site->environments()->create(['name' => 'development', 'worker_site_slug' => 'example', 'worker_connection_id' => $worker->id,
            'worker_claim_confirmed' => true, 'status' => 'ready', 'resource_allocation' => $resources['development']]);
        PortalSiteRequest::create(['application' => 'meros', 'organization_id' => $org->id, 'portal_plan_id' => $plan->id, 'site_id' => $site->id,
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
    private function enable(array $settings = ['self_registration' => false]): void
    {
        $portal = PortalSetting::current();
        $portal->id = 1;
        $portal->customer_portals_enabled = true;
        $portal->saveOrFail();
        $this->settings($settings);
        FeatureConfiguration::updateOrCreate(['feature' => 'service:web-hosting', 'scope_key' => 'operator'], ['settings' => ['application_meros' => true]]);
    }

    /**
     * Replace the customer feature configuration.
     *
     * @param  array<string, mixed>  $settings  Customer feature settings.
     * @return void
     */
    private function settings(array $settings): void
    {
        FeatureConfiguration::updateOrCreate(['feature' => 'aeris.customer-services', 'scope_key' => 'operator'], ['settings' => $settings]);
    }

    /**
     * Configure valid test-only Stripe credentials for request-mode billing.
     *
     * @return void
     */
    private function enableStripeIntegration(): void
    {
        Integration::create(['provider' => 'stripe', 'enabled' => true,
            'credentials' => ['secret_key' => 'sk_test_123', 'webhook_secret' => 'whsec_123'], 'settings' => []]);
    }

    /**
     * Fake Stripe product and price endpoints, recording each call; a monthly price of 999 is rejected.
     *
     * @return Collection<int, array{string, array<string, mixed>}>
     */
    private function fakeStripeCatalog(): Collection
    {
        $calls = new Collection;
        $next = 0;
        Http::fake(function (ClientRequest $request) use ($calls, &$next) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            $data = $request->data();
            $calls->push([$request->method().' '.$path, $data]);
            if (($data['unit_amount'] ?? null) == 999) {
                return Http::response(['error' => ['code' => 'parameter_invalid', 'message' => 'Rejected']], 400);
            }
            if ($path === '/v1/products') {
                return Http::response(['id' => 'prod_'.++$next, 'livemode' => false, 'metadata' => $data['metadata']]);
            }
            if (preg_match('#\A/v1/products/(prod_\d+)\z#', $path, $match)) {
                return Http::response(['id' => $match[1], 'livemode' => false, 'metadata' => $data['metadata'] ?? ['aeris_plan_id' => '1']]);
            }
            if ($path === '/v1/prices') {
                return Http::response(['id' => 'price_'.++$next, 'active' => true, 'livemode' => false, 'product' => $data['product'],
                    'unit_amount' => (int) $data['unit_amount'], 'currency' => $data['currency'], 'recurring' => $data['recurring']]);
            }
            if (preg_match('#\A/v1/prices/(price_\d+)\z#', $path, $match)) {
                return Http::response(['id' => $match[1], 'active' => false]);
            }

            return Http::response(['error' => ['code' => 'unexpected']], 500);
        });

        return $calls;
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
