<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use MM\Aeris\Alerts\Models\AlertRecipientGroup;
use MM\Aeris\CustomerPortal\Models\PortalMembership;
use MM\Aeris\CustomerPortal\Models\PortalPlan;
use MM\Aeris\CustomerPortal\Models\PortalPurchase;
use MM\Aeris\CustomerPortal\Models\PortalSiteRequest;
use MM\Aeris\CustomerPortal\Models\PortalSshKey;
use MM\Aeris\CustomerPortal\Models\PortalUser;
use MM\Aeris\CustomerPortal\Services\CustomerSsh;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Features\Models\FeatureConfiguration;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Sites\Models\SiteRecovery;
use MM\Aeris\Sites\Models\SiteSyncRun;
use MM\Aeris\Sites\Services\EnvironmentSizes;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\Problems\Problem;
use MM\Aeris\Workers\Models\WorkerConnection;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class CustomerOrganizationTabsTest extends TestCase
{
    use RefreshDatabase;
    use UsesPortalAuthentication;

    /**
     * Enable the customer portal and isolate outgoing requests.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.aeris_worker.local_portal_enabled' => true]);
        $setting = PortalSetting::current();
        $setting->id = 1;
        $setting->customer_portals_enabled = true;
        $setting->saveOrFail();
        FeatureConfiguration::create(['feature' => 'service:web-hosting', 'scope_key' => 'operator', 'settings' => ['application_meros' => true]]);
        Http::preventStrayRequests();
    }

    /**
     * Organization tabs restrict sites and owner-only controls.
     *
     * @return void
     */
    public function test_tabs_scope_sites_and_owner_controls(): void
    {
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $allowed = $org->sites()->create(['application' => 'meros', 'title' => 'Visible site', 'slug' => 'visible']);
        $hidden = $org->sites()->create(['application' => 'meros', 'title' => 'Hidden site', 'slug' => 'hidden']);
        $owner = $this->customer('owner@example.test');
        $ownerMembership = PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $owner->id, 'role' => 'owner']);
        $admin = $this->customer('admin@example.test');
        $adminMembership = PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $admin->id, 'role' => 'site_admin']);
        $adminMembership->sites()->attach($allowed);
        $this->signIn($admin);
        $this->get(route('customer.organizations.show', $org->id))->assertOk()->assertSee('Visible site')->assertDontSee('Hidden site')
            ->assertSee(route('customer.sites.show', [$org->id, $allowed->id]))->assertDontSee(route('organizations.sites.show', [$org->id, $allowed->id]))
            ->assertSee('>Services</a>', false)->assertSee('Sites and environments')
            ->assertDontSee('class="card stat-card"', false)->assertDontSee(route('customer.billing.show', $org->id))
            ->assertDontSee(route('customer.checkout.create', $org->id))
            ->assertDontSee(route('customer.domains.index', $org->id))
            ->assertDontSee(route('customer.organizations.users', $org->id))->assertDontSee(route('customer.alerts.show', $org->id));
        $sitePage = $this->get(route('customer.sites.show', [$org->id, $allowed->id]))->assertOk();
        $this->assertSame(1, substr_count($sitePage->getContent(), 'class="breadcrumb"'));
        $sitePage->assertSee(
            'nav class="breadcrumb" aria-label="Breadcrumb"><a href="'.route('customer.organizations.show', $org->id).'">Alpha</a> / <a href="'.route('customer.organizations.show', $org->id).'">Sites</a> / <span aria-current="page">Visible site</span></nav>',
            false
        );
        $this->get(route('customer.organizations.users', $org->id))->assertForbidden();
        $this->get(route('customer.organizations.settings', $org->id))->assertForbidden();
        $this->put(route('customer.organizations.ssh.update', $org->id), ['allow_customer_ssh' => '1'])->assertForbidden();
        $this->assertFalse((bool) $org->fresh()->allow_customer_ssh);
        $this->signIn($owner);
        $this->get(route('customer.organizations.show', $org->id))->assertOk()->assertSee('Hidden site')->assertDontSee('Invite customer')
            ->assertSee(route('customer.billing.show', $org->id))->assertDontSee(route('customer.alerts.show', $org->id))
            ->assertDontSee('class="card stat-card"', false);
        $this->get(route('customer.organizations.users', $org->id))->assertOk()->assertSee('Invite customer')
            ->assertDontSee('form="member-'.$ownerMembership->id.'"', false)
            ->assertDontSee('<form method="post" action="'.route('customer.members.destroy', [$org->id, $ownerMembership->id]).'">', false);
        $this->get(route('customer.organizations.settings', $org->id))->assertOk()->assertDontSee('WordPress SSH Access')
            ->assertDontSee('id="billing-contact"', false)->assertDontSee('Site Management')
            ->assertSee(route('customer.organizations.mfa.update', $org->id))
            ->assertSee('name="require_customer_mfa"', false)->assertSee('name="current_password"', false);
        $this->get(route('customer.organizations.settings', ['organization' => $org->id, 'section' => 'billing']))->assertOk()
            ->assertSee('id="billing-contact"', false)->assertSee(route('customer.billing.contact.update', $org->id))
            ->assertDontSee('id="notifications"', false)
            ->assertDontSee('Two-factor authentication policy');
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $this->get(route('customer.organizations.users', $other->id))->assertNotFound();
    }

    /**
     * The customer hosting service controls new orders without hiding accessible existing sites.
     *
     * @return void
     */
    public function test_customer_services_hide_disabled_hosting_except_existing_accessible_sites(): void
    {
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $owner = $this->customer('owner@example.test');
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $owner->id, 'role' => 'owner']);
        $admin = $this->customer('admin@example.test');
        $membership = PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $admin->id, 'role' => 'site_admin']);
        $this->paymentMethods(true, false);
        $this->signIn($owner);
        $url = route('customer.organizations.show', $org);
        $create = route('customer.checkout.create', $org);
        $this->get($url)->assertOk()->assertSee('Sites and environments')->assertSee($create)->assertDontSee('No services yet.');

        $service = FeatureConfiguration::where('feature', 'service:web-hosting')->firstOrFail();
        $service->update(['settings' => ['application_meros' => false]]);
        $this->get($url)->assertOk()->assertSee('No services yet.')->assertDontSee('Sites and environments')->assertDontSee('organization-sites-table')
            ->assertDontSee($create);
        $site = $org->sites()->create(['application' => 'meros', 'title' => 'Existing site', 'slug' => 'existing']);
        $this->get($url)->assertOk()->assertSee('Sites and environments')->assertSee('Existing site')->assertDontSee('No services yet.')
            ->assertSee(route('customer.sites.show', [$org->id, $site->id]))->assertDontSee($create);

        $this->signIn($admin);
        $this->get($url)->assertOk()->assertSee('No services yet.')->assertDontSee('Sites and environments')->assertDontSee('Existing site')->assertDontSee($create);
        $membership->sites()->attach($site);
        $this->get($url)->assertOk()->assertSee('Sites and environments')->assertSee('Existing site')->assertDontSee($create);

        $this->signIn($owner);
        $service->update(['settings' => ['application_meros' => true]]);
        PortalSetting::current()->forceFill(['web_hosting_enabled' => false])->saveOrFail();
        $this->get($url)->assertOk()->assertSee('Existing site')->assertDontSee($create);
        PortalSetting::current()->forceFill(['web_hosting_enabled' => true])->saveOrFail();
        $this->get($url)->assertOk()->assertSee('Existing site')->assertSee($create);
    }

    /**
     * WordPress access controls appear only for a provisioned site in this organization.
     *
     * @return void
     */
    public function test_wordpress_access_settings_require_a_provisioned_site(): void
    {
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $owner = $this->customer('owner@example.test');
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $owner->id, 'role' => 'owner']);
        $this->signIn($owner);
        $site = $org->sites()->create(['application' => 'meros', 'title' => 'Site', 'slug' => 'site']);
        $foreign = $other->sites()->create(['application' => 'meros', 'title' => 'Other site', 'slug' => 'other-site']);
        $foreign->environments()->create(['name' => 'production', 'worker_site_slug' => 'other-site', 'status' => 'ready']);
        $url = route('customer.organizations.settings', $org->id);
        $siteManagement = route('customer.organizations.settings', ['organization' => $org->id, 'section' => 'site-management']);
        $billing = route('customer.organizations.settings', ['organization' => $org->id, 'section' => 'billing']);
        $this->get($url)->assertOk()->assertDontSee('Site Management')->assertDontSee('WordPress SSH Access')->assertDontSee('VS Code Access')
            ->assertSee('href="'.$url.'" aria-current="page">General</a>', false)
            ->assertSee(route('customer.organizations.mfa.update', $org->id));
        $this->get($siteManagement)->assertOk()->assertDontSee('Site Management')->assertSee('Two-factor authentication policy');
        $this->get($url.'?section[]=billing')->assertOk()->assertSee('Two-factor authentication policy');
        $environment = $site->environments()->create([
            'name' => 'production', 'worker_site_slug' => 'site', 'status' => 'provisioning', 'worker_claim_confirmed' => false,
        ]);
        $this->get($url)->assertOk()->assertDontSee('Site Management');
        $environment->update(['status' => 'ready', 'worker_claim_confirmed' => true]);
        $this->get($url)->assertOk()->assertSeeInOrder(['>General</a>', '>Billing</a>', '>Notifications</a>', '>Site Management</a>'], false)
            ->assertSee('Two-factor authentication policy')->assertDontSee('WordPress SSH Access')->assertDontSee('Billing contact');
        $this->get($billing)->assertOk()->assertSee('Billing contact')->assertDontSee('id="notifications"', false)
            ->assertSee('href="'.$billing.'" aria-current="page">Billing</a>', false)
            ->assertDontSee('WordPress SSH Access')->assertDontSee('Two-factor authentication policy');
        $this->get($siteManagement)->assertOk()->assertSee('WordPress SSH Access')->assertSee('VS Code Access')
            ->assertSee('href="'.$siteManagement.'" aria-current="page">Site Management</a>', false)
            ->assertDontSee('Billing contact')->assertDontSee('Two-factor authentication policy')
            ->assertSee(route('customer.organizations.ssh.update', $org->id))
            ->assertSee(route('customer.organizations.vscode.update', $org->id));
        $environment->update(['status' => 'stopped']);
        $this->get($siteManagement)->assertOk()->assertSee('WordPress SSH Access')->assertSee('VS Code Access');
        $environment->update(['worker_deletion_pending' => true]);
        $this->get($siteManagement)->assertOk()->assertDontSee('Site Management')->assertDontSee('WordPress SSH Access')->assertDontSee('VS Code Access');
    }

    /**
     * Billing form validation returns to the selected settings section.
     *
     * @return void
     */
    public function test_billing_settings_validation_returns_to_billing_section(): void
    {
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $owner = $this->customer('owner@example.test');
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $owner->id, 'role' => 'owner']);
        $this->signIn($owner);
        $billing = route('customer.organizations.settings', ['organization' => $org->id, 'section' => 'billing']);

        $this->get($billing)->assertOk();
        $this->put(route('customer.billing.contact.update', $org), [
            'billing_name' => '', 'billing_email' => 'invalid',
        ])->assertRedirect($billing)->assertSessionHasErrors(['billing_name', 'billing_email']);
        $this->get($billing)->assertOk()->assertSee('id="billing-contact"', false)->assertSee('name="billing_email"', false);
    }

    /**
     * Operator access policy cards follow the same site state as customer settings.
     *
     * @return void
     */
    public function test_operator_access_settings_require_a_provisioned_site(): void
    {
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $foreign = $other->sites()->create(['application' => 'meros', 'title' => 'Other site', 'slug' => 'other-site']);
        $foreign->environments()->create(['name' => 'production', 'worker_site_slug' => 'other-site', 'status' => 'ready']);
        $url = route('organizations.settings', $org->id);
        $siteManagement = route('organizations.settings', ['organization' => $org->id, 'section' => 'site-management']);
        $this->get($url)->assertOk()->assertDontSee('Customer SSH access')->assertDontSee('Customer VS Code access')
            ->assertSee('Organization details')->assertDontSee('Site Management');
        $site = $org->sites()->create(['application' => 'meros', 'title' => 'Site', 'slug' => 'site']);
        $environment = $site->environments()->create([
            'name' => 'production', 'worker_site_slug' => 'site', 'status' => 'provisioning', 'worker_claim_confirmed' => false,
        ]);
        $this->get($url)->assertOk()->assertDontSee('Customer SSH access')->assertDontSee('Customer VS Code access');
        $environment->update(['status' => 'ready', 'worker_claim_confirmed' => true]);
        $this->get($url)->assertOk()->assertSeeInOrder(['>General</a>', '>Billing</a>', '>Notifications</a>', '>Site Management</a>'], false)
            ->assertDontSee('Customer SSH access');
        $this->get($siteManagement)->assertOk()->assertSee('Customer SSH access')->assertSee('Customer VS Code access')
            ->assertSee('href="'.$siteManagement.'" aria-current="page">Site Management</a>', false)
            ->assertDontSee('Organization details')->assertDontSee('Billing contact')
            ->assertSee(route('organizations.customer-ssh.update', $org))
            ->assertSee(route('organizations.customer-vscode.update', $org));
        $environment->update(['status' => 'stopped']);
        $this->get($siteManagement)->assertOk()->assertSee('Customer SSH access')->assertSee('Customer VS Code access');
        $environment->forceFill(['ssh_reconcile_pending' => true, 'ssh_reconcile_error' => 'Worker confirmation pending'])->saveOrFail();
        $this->get($url)->assertOk()->assertDontSee('SSH reconciliation pending');
        $this->get($siteManagement)->assertOk()->assertSee('SSH reconciliation pending');
        PortalSetting::current()->forceFill(['customer_portals_enabled' => false])->saveOrFail();
        $this->get($url)->assertOk()->assertSee('SSH reconciliation pending')->assertDontSee('Site Management');
        PortalSetting::current()->forceFill(['customer_portals_enabled' => true])->saveOrFail();
        $environment->update(['worker_deletion_pending' => true]);
        $this->get($siteManagement)->assertOk()->assertDontSee('Customer SSH access')->assertDontSee('Customer VS Code access');
    }

    /**
     * Both operator roles edit the same customer organization settings.
     *
     * @return void
     */
    public function test_authorized_operators_manage_customer_organization_settings(): void
    {
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha', 'billing_email' => 'initial@example.test']);
        $site = $org->sites()->create(['application' => 'meros', 'title' => 'Site', 'slug' => 'site']);
        $site->environments()->create(['name' => 'production', 'worker_site_slug' => 'site', 'status' => 'ready', 'worker_claim_confirmed' => true]);
        $owner = $this->customer('owner@example.test');
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $owner->id, 'role' => 'owner']);
        $operator = $this->signInManager();
        $operator->organizationAssignments()->create(['organization_id' => $org->id]);
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $settings = route('organizations.settings', $org);
        $billing = route('organizations.settings', ['organization' => $org, 'section' => 'billing']);
        $notifications = route('organizations.settings', ['organization' => $org, 'section' => 'notifications']);
        $siteManagement = route('organizations.settings', ['organization' => $org, 'section' => 'site-management']);
        $mfa = route('organizations.customer-mfa.update', $org);
        $contact = route('organizations.customer-billing-contact.update', $org);
        $alerts = route('organizations.customer-alerts.update', $org);
        $ssh = route('organizations.customer-ssh.update', $org);
        $vscode = route('organizations.customer-vscode.update', $org);

        foreach ([PortalRole::SuperAdmin, PortalRole::OrganizationManager] as $role) {
            $operator->update(['role' => $role]);
            $this->get($settings)->assertOk()->assertSee($mfa)->assertDontSee($contact)->assertDontSee($ssh);
            $this->get($billing)->assertOk()->assertSee($contact)->assertDontSee($alerts)->assertSee('initial@example.test')
                ->assertDontSee($mfa)->assertDontSee($ssh);
            $this->get($notifications)->assertOk()->assertSee($alerts)->assertSee('New organisation user')
                ->assertDontSee($contact)->assertDontSee($mfa);
            $this->get($siteManagement)->assertOk()->assertSee($ssh)->assertSee($vscode)->assertDontSee($contact);
            $this->put($ssh, ['allow_customer_ssh' => '1'])->assertRedirect()->assertSessionHasNoErrors();
            $this->put($vscode, ['allow_customer_vscode' => '1'])->assertRedirect()->assertSessionHasNoErrors();
            $this->assertTrue((bool) $org->fresh()->allow_customer_ssh);
            $this->assertTrue((bool) $org->fresh()->allow_customer_vscode);
        }
        $this->put($contact, ['billing_name' => 'Finance', 'billing_email' => 'Finance@Example.test', 'billing_country' => 'gb'])
            ->assertRedirect()->assertSessionHas('status', Copy::text('messages.organizations.billing-contact-saved'));
        $this->put($alerts, ['events' => ['organization.user_created'], 'recipients' => 'alerts@example.test'])->assertRedirect()->assertSessionHasNoErrors();
        $group = AlertRecipientGroup::where('scope', 'customer-organization:'.$org->id)->firstOrFail();
        $this->assertSame(['organization.user_created'], $group->events);
        $this->assertSame(['alerts@example.test'], $group->recipients);
        $this->get($billing)->assertOk()->assertSee('Finance')->assertSee('finance@example.test');
        $this->get($notifications)->assertOk()->assertSee('alerts@example.test');
        $this->signIn($owner);
        $this->get(route('customer.organizations.settings', ['organization' => $org, 'section' => 'notifications']))->assertOk()
            ->assertSee('alerts@example.test')->assertSee('value="organization.user_created" checked', false);
        $this->put(route('customer.alerts.update', $org), ['events' => ['environment.created'], 'recipients' => 'owner-alerts@example.test'])
            ->assertSessionHasNoErrors();
        $this->get($notifications)->assertOk()->assertSee('owner-alerts@example.test')->assertSee('value="environment.created" checked', false);

        $this->patch($mfa, ['require_customer_mfa' => '1', 'current_password' => 'wrong'])->assertSessionHasErrors('current_password');
        $this->assertFalse((bool) $org->fresh()->require_customer_mfa);
        $this->patch($mfa, ['require_customer_mfa' => '1', 'current_password' => 'example-password'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue((bool) $org->fresh()->require_customer_mfa);
        $this->get(route('customer.organizations.settings', $org))->assertRedirect(route('customer.mfa.show'));
        $this->putJson($alerts, ['events' => ['billing.subscription_ending'], 'recipients' => 'alerts@example.test'])->assertUnprocessable();
        $this->assertSame(['environment.created'], $group->fresh()->events);
        $this->put($alerts, [])->assertSessionHasNoErrors();
        $this->assertSame([], $group->fresh()->events);
        $this->assertSame([], $group->fresh()->recipients);
    }

    /**
     * Customer setting edits retain operator role, assignment and feature boundaries.
     *
     * @return void
     */
    public function test_customer_organization_settings_require_operator_access(): void
    {
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $operator = $this->signInManager();
        $operator->update(['role' => PortalRole::OrganizationManager]);
        $operator->organizationAssignments()->create(['organization_id' => $org->id]);
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $requests = [
            ['patch', 'organizations.customer-mfa.update', ['require_customer_mfa' => '1', 'current_password' => 'example-password']],
            ['put', 'organizations.customer-billing-contact.update', ['billing_name' => 'Finance', 'billing_email' => 'finance@example.test']],
            ['put', 'organizations.customer-alerts.update', ['events' => ['organization.user_created'], 'recipients' => 'alerts@example.test']],
            ['put', 'organizations.customer-ssh.update', ['allow_customer_ssh' => '1']],
            ['put', 'organizations.customer-vscode.update', ['allow_customer_vscode' => '1']],
        ];
        $this->withSession(['auth.password_confirmed_at' => 0])
            ->patch(route('organizations.customer-mfa.update', $org), $requests[0][2])->assertRedirect(route('password.confirm'));
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->get(route('organizations.settings', $other))->assertNotFound();
        foreach ($requests as [$method, $route, $data]) {
            $this->$method(route($route, $other), $data)->assertNotFound();
        }
        $operator->update(['role' => PortalRole::ViewOnly]);
        $this->get(route('organizations.settings', $org))->assertForbidden();
        foreach ($requests as [$method, $route, $data]) {
            $this->$method(route($route, $org), $data)->assertForbidden();
        }
        $operator->update(['role' => PortalRole::SuperAdmin]);
        PortalSetting::current()->forceFill(['customer_portals_enabled' => false])->saveOrFail();
        $this->get(route('organizations.settings', $org))->assertOk()
            ->assertDontSee(route('organizations.customer-mfa.update', $org))
            ->assertDontSee(route('organizations.customer-billing-contact.update', $org))
            ->assertDontSee(route('organizations.customer-alerts.update', $org));
        foreach (array_slice($requests, 0, 3) as [$method, $route, $data]) {
            $this->$method(route($route, $org), $data)->assertNotFound();
        }
        $this->assertFalse((bool) $other->fresh()->require_customer_mfa);
        $this->assertDatabaseCount('alert_recipient_groups', 0);
    }

    /**
     * Unassigned site administrators retain organization access without billing or site access.
     *
     * @return void
     */
    public function test_unassigned_site_administrator_can_view_organization_but_not_its_sites_or_billing(): void
    {
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $site = $org->sites()->create(['application' => 'meros', 'title' => 'Private site', 'slug' => 'private']);
        $owner = $this->customer('owner@example.test');
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $owner->id, 'role' => 'owner']);
        $admin = $this->customer('admin@example.test');
        $member = PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $admin->id, 'role' => 'site_admin']);
        $member->sites()->attach($site);
        $this->signIn($owner);
        $this->patch(route('customer.members.update', [$org->id, $member->id]), ['role' => 'site_admin'])->assertSessionHasNoErrors();
        $this->assertSame(0, $member->sites()->count());
        $this->signIn($admin);
        $this->get(route('customer.organizations.show', $org->id))->assertOk()->assertDontSee('Private site');
        $this->get(route('customer.sites.show', [$org->id, $site->id]))->assertNotFound();
        $this->get(route('customer.billing.show', $org->id))->assertForbidden();
    }

    /**
     * Mark canonical and legacy organization tabs current without an alerts tab.
     *
     * @return void
     */
    public function test_navigation_marks_canonical_and_legacy_tabs_current_without_an_alerts_tab(): void
    {
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $owner = $this->customer('owner@example.test');
        $member = PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $owner->id, 'role' => 'owner']);
        $this->signIn($owner);
        $this->get(route('customer.organizations.show', $org->id))->assertOk()
            ->assertSeeInOrder(['>Services</a>', '>Users</a>', '>Billing</a>', '>Domains</a>', '>Settings</a>'], false);
        foreach (['customer.', 'customer.legacy.'] as $prefix) {
            foreach (['organizations.show', 'organizations.users', 'organizations.settings', 'billing.show', 'domains.index'] as $name) {
                $response = $this->get(route($prefix.$name, $org->id))->assertOk();
                $this->assertMatchesRegularExpression('/href="'.preg_quote(route('customer.'.$name, $org->id), '/').'"\\s+aria-current="page"/', $response->getContent());
                $response->assertDontSee('href="'.route('customer.alerts.show', $org->id).'"', false);
                $response->assertDontSee('href="'.route('customer.organizations.orders', $org->id).'"', false);
            }
            $this->get(route($prefix.'organizations.orders', ['organization' => $org->id, 'q' => 'example']))
                ->assertRedirect(route('customer.billing.show', ['organization' => $org->id, 'q' => 'example']).'#orders');
            $this->get(route($prefix.'alerts.show', $org->id))
                ->assertRedirect(route('customer.organizations.settings', ['organization' => $org->id, 'section' => 'notifications']).'#notifications');
        }
        $member->update(['role' => 'reader']);
        $this->get(route('customer.organizations.show', $org->id))->assertOk()
            ->assertDontSee(route('customer.alerts.show', $org->id));
        $this->get(route('customer.organizations.orders', $org->id))->assertForbidden();
        $this->get(route('customer.legacy.organizations.orders', $org->id))->assertForbidden();
    }

    /**
     * Customers order from services while operators retain their order navigation.
     *
     * @return void
     */
    public function test_order_navigation_is_shown_for_every_payment_method(): void
    {
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $owner = $this->customer('owner@example.test');
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $owner->id, 'role' => 'owner']);
        $this->signIn($owner);
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        foreach ([[true, false], [false, true], [true, true]] as [$subscription, $invoice]) {
            $this->paymentMethods($subscription, $invoice);
            $this->get(route('customer.organizations.show', $org->id))->assertOk()
                ->assertSee('href="'.route('customer.checkout.create', $org->id).'"', false)
                ->assertSee('>New site</a>', false)
                ->assertDontSee('href="'.route('customer.organizations.orders', $org->id).'"', false)
                ->assertDontSee('Site requests');
            $this->get(route('organizations.index'))->assertOk()
                ->assertSee('href="'.route('customer-orders.index').'"', false)
                ->assertDontSee('Site requests');
        }
        $this->get('/customer-requests')->assertNotFound();
    }

    /**
     * Checkout recovery stays in owner-only billing and the order form never collects passwords.
     *
     * @return void
     */
    public function test_orders_page_preserves_history_and_checkout_recovery(): void
    {
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $owner = $this->customer('owner@example.test');
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $owner->id, 'role' => 'owner']);
        $plan = PortalPlan::create(['applications' => ['meros'], 'name' => 'Launch', 'enabled' => true, 'currency' => 'USD', 'monthly_price' => 1200, 'environments' => ['production' => 'basic']]);
        $this->offerThroughPool($plan);
        $record = PortalSiteRequest::create(['application' => 'meros', 'organization_id' => $org->id, 'portal_user_id' => $owner->id, 'portal_plan_id' => $plan->id,
            'title' => 'Requested site', 'slug' => 'requested-site', 'admin_user' => 'admin', 'admin_email' => 'admin@example.test',
            'plan_snapshot' => $plan->snapshot() + ['price' => 1200, 'period' => 'monthly']]);
        $purchase = PortalPurchase::create(['organization_id' => $org->id, 'portal_site_request_id' => $record->id,
            'reference' => str_repeat('a', 32), 'hold_id' => str_repeat('b', 32), 'hold_environments' => [],
            'state' => 'checkout', 'checkout_expires_at' => now()->addHour(), 'checkout_url' => 'https://checkout.stripe.com/c/pay/cs_test_123']);
        $this->signIn($owner);
        $orders = route('customer.billing.show', $org->id);
        $this->get(route('customer.organizations.show', $org->id))->assertOk()->assertSee(route('customer.checkout.create', $org->id))
            ->assertDontSee('Requested site')->assertDontSee('name="plan"', false);
        $this->get($orders)->assertOk()->assertSee('Requested site')->assertSee('Card subscription')
            ->assertSeeInOrder(['<h2>Subscriptions</h2>', '<h2>Invoices</h2>', '<h2 id="orders">Orders</h2>'], false)
            ->assertSee('action="'.$orders.'#orders"', false)->assertDontSee('id="billing-contact"', false)
            ->assertSee(route('customer.checkout.show', [$org->id, $purchase->id]))->assertSee(route('customer.checkout.cancel', [$org->id, $purchase->id]))
            ->assertDontSee(route('customer.checkout.create', $org->id))
            ->assertDontSee('action="'.route('customer.checkout.store', $org->id).'"', false)->assertDontSee('name="password"', false);
        foreach (['returned', 'cancelled'] as $checkout) {
            $this->get(route('customer.organizations.show', ['organization' => $org->id, 'checkout' => $checkout]))
                ->assertRedirect(route('customer.billing.show', ['organization' => $org->id, 'checkout' => $checkout]));
        }
        $purchasePage = $this->get(route('customer.checkout.create', $org->id))->assertOk()
            ->assertSee(route('customer.checkout.store', $org->id))->assertDontSee('name="password"', false)
            ->assertDontSee('After you place the order, an organization owner sets up the site administrator before provisioning begins.')
            ->assertDontSee('name="admin_user"', false)->assertDontSee('name="admin_email"', false)
            ->assertSee('<input type="hidden" name="payment_method" value="subscription">', false);
        $this->assertMatchesRegularExpression('/href="'.preg_quote(route('customer.organizations.show', $org->id), '/').'"\\s+aria-current="page"/', $purchasePage->getContent());
        $this->paymentMethods(true, true);
        $this->get(route('customer.checkout.create', $org->id))->assertOk()
            ->assertSee('name="payment_method" value="subscription"', false)
            ->assertSee('name="payment_method" value="invoice"', false)
            ->assertSee('Pay by invoice');
    }

    /**
     * Search order details and filter status without hiding late-payment recovery.
     *
     * @return void
     */
    public function test_orders_search_and_status_filters_show_all_by_default(): void
    {
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $owner = $this->customer('owner@example.test');
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $owner->id, 'role' => 'owner']);
        $plan = PortalPlan::create(['applications' => ['meros'], 'name' => 'Launch', 'enabled' => true, 'currency' => 'USD', 'monthly_price' => 1200, 'environments' => ['production' => 'basic']]);
        $this->offerThroughPool($plan);
        $purchases = [];
        foreach ([
            ['Active project', 'active-short', 'Launch', 'checkout'],
            ['Expired project', 'expired-short', 'Premium', 'released'],
            ['Cancelled project', 'cancelled-short', 'Launch', 'cancelled'],
            ['Recovery project', 'recovery-short', 'Premium', 'refund_required'],
            ['Old attempt', 'old-short', 'Launch', 'superseded'],
        ] as $index => [$title, $slug, $planName, $state]) {
            $record = PortalSiteRequest::create(['application' => 'meros', 'organization_id' => $org->id, 'portal_user_id' => $owner->id, 'portal_plan_id' => $plan->id,
                'title' => $title, 'slug' => $slug, 'admin_user' => 'admin', 'admin_email' => 'admin@example.test',
                'plan_snapshot' => array_replace($plan->snapshot(), ['name' => $planName])]);
            $purchases[] = PortalPurchase::create(['organization_id' => $org->id, 'portal_site_request_id' => $record->id,
                'reference' => str_repeat((string) $index, 32), 'hold_id' => str_repeat((string) $index, 32),
                'hold_environments' => [], 'state' => $state]);
        }
        $this->signIn($owner);
        $orders = route('customer.billing.show', $org->id);
        $this->get($orders)->assertOk()->assertSee('Active project')->assertSee('Recovery project')
            ->assertSee('Cancelled project')->assertDontSee('Old attempt')
            ->assertSee('value="all" selected', false)->assertDontSee('All except cancelled')
            ->assertSee('value="ready"', false)->assertSee('value="hold_release_pending"', false);
        $this->get($orders.'?status=all')->assertOk()->assertSee('Active project')->assertSee('Cancelled project')->assertDontSee('Old attempt');
        $this->get($orders.'?status=cancelled')->assertOk()->assertSee('Cancelled project')->assertDontSee('Active project');
        $this->get($orders.'?status=awaiting_payment')->assertOk()->assertSee('Active project')->assertSee('Expired project')
            ->assertDontSee('Cancelled project')->assertDontSee('Recovery project');
        $this->get($orders.'?q=PREMIUM')->assertOk()->assertSee('Expired project')->assertSee('Recovery project')->assertDontSee('Active project');
        $this->get($orders.'?q=cancelled-short&status=all')->assertOk()->assertSee('Cancelled project')->assertDontSee('Active project');
        $this->get($orders.'?q=does-not-exist')->assertOk()->assertSee('No orders match these filters.');
        $purchases[2]->update(['state' => 'refund_required']);
        $this->get($orders)->assertOk()->assertSee('Cancelled project');
    }

    /**
     * Restrict the order page to owners while at least one payment method is enabled.
     *
     * @return void
     */
    public function test_order_page_requires_owner_access_and_a_payment_method(): void
    {
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $owner = $this->customer('owner@example.test');
        $reader = $this->customer('reader@example.test');
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $owner->id, 'role' => 'owner']);
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $reader->id, 'role' => 'reader']);
        $this->signIn($owner);
        $this->get(route('customer.checkout.create', $org->id))->assertOk()->assertSee(route('customer.checkout.store', $org->id));
        $this->get(route('customer.legacy.checkout.create', $org->id))->assertOk();
        $this->get(route('customer.checkout.create', $other->id))->assertNotFound();
        $this->signIn($reader);
        $this->get(route('customer.checkout.create', $org->id))->assertForbidden();
        $this->signIn($owner);
        $this->paymentMethods(false, false);
        $this->get(route('customer.checkout.create', $org->id))->assertNotFound();
        $this->get(route('customer.organizations.show', $org->id))->assertOk()->assertDontSee(route('customer.checkout.create', $org->id));
    }

    /**
     * Plan summaries expose current size allocations for each selected environment.
     *
     * @return void
     */
    public function test_plan_form_includes_environment_resource_allocations(): void
    {
        $sizes = EnvironmentSizes::defaults();
        $sizes['production'][0] = ['id' => 'basic', 'name' => 'Basic', 'cpu_millis' => 1750, 'memory_mb' => 2048, 'disk_mb' => 5120];
        $sizes['staging'][0] = ['id' => 'basic', 'name' => 'Basic', 'cpu_millis' => 475, 'memory_mb' => 1344, 'disk_mb' => 0];
        PortalSetting::current()->update(['environment_sizes' => $sizes]);
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $owner = $this->customer('owner@example.test');
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $owner->id, 'role' => 'owner']);
        PortalPlan::create(['applications' => ['meros'], 'name' => 'Launch', 'enabled' => true, 'currency' => 'GBP', 'monthly_price' => 1000,
            'environments' => ['production' => 'basic', 'staging' => 'basic']]);
        $this->signIn($owner);

        foreach ([[true, false], [false, true]] as [$subscription, $invoice]) {
            $this->paymentMethods($subscription, $invoice);
            $this->get(route('customer.checkout.create', $org->id))->assertOk()
                ->assertSee('\\u0022cpu_millis\\u0022:1750', false)
                ->assertSee('\\u0022memory_mb\\u0022:2048', false)
                ->assertSee('\\u0022disk_mb\\u0022:5120', false)
                ->assertSee('\\u0022cpu_millis\\u0022:475', false)
                ->assertSee('\\u0022disk_mb\\u0022:0', false)
                ->assertSee('CPU (millicores)')
                ->assertSee('Memory (MiB)')
                ->assertSee('Storage (MiB)')
                ->assertSee('no disk quota');
        }
    }

    /**
     * The shared site table preserves customer scope and operator-only operation links.
     *
     * @return void
     */
    public function test_shared_site_table_uses_customer_and_operator_links(): void
    {
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $site = $org->sites()->create(['application' => 'meros', 'title' => 'Visible site', 'slug' => 'visible']);
        $environment = $site->environments()->create(['name' => 'production', 'worker_site_slug' => 'visible', 'status' => 'ready']);
        $environment->forceFill(['worker_action_pending' => 'cleanup:visible'])->saveOrFail();
        $owner = $this->customer('owner@example.test');
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $owner->id, 'role' => 'owner']);
        $this->signIn($owner);
        $customerUrl = route('customer.sites.show', [$org->id, $site->id]);
        $operatorUrl = route('organizations.sites.show', [$org->id, $site->id]);
        $this->get(route('customer.organizations.show', $org->id))->assertOk()
            ->assertSee('href="'.$customerUrl.'"', false)->assertDontSee($operatorUrl)
            ->assertDontSee('#environment-'.$environment->id)->assertDontSee('#site-issues');
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->get(route('organizations.show', $org->id))->assertOk()
            ->assertSee('href="'.$operatorUrl.'#environment-'.$environment->id.'"', false)
            ->assertSee('href="'.$operatorUrl.'#site-issues"', false);
    }

    /**
     * Self role changes remain forbidden with another owner.
     *
     * @return void
     */
    public function test_self_role_change_is_rejected_even_with_another_owner(): void
    {
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $owner = $this->customer('owner@example.test');
        $member = PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $owner->id, 'role' => 'owner']);
        $other = $this->customer('other@example.test');
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $other->id, 'role' => 'owner']);
        $this->signIn($owner);
        $this->get(route('customer.organizations.users', $org->id))->assertOk()
            ->assertDontSee('action="'.route('customer.members.destroy', [$org->id, $member->id]).'"', false);
        $this->patch(route('customer.members.update', [$org->id, $member->id]), ['role' => 'reader'])->assertSessionHasErrors('role');
        $this->assertSame('owner', $member->fresh()->role);
        $this->delete(route('customer.members.destroy', [$org->id, $member->id]))->assertSessionHasErrors('role');
        $this->assertDatabaseHas('portal_memberships', ['id' => $member->id]);
        $this->signIn($other);
        $remaining = $other->memberships()->firstOrFail();
        $this->delete(route('customer.members.destroy', [$org->id, $remaining->id]))->assertSessionHasErrors('role');
    }

    /**
     * Failed SSH policy revocations remain pending and can be retried.
     *
     * @return void
     */
    public function test_policy_revocation_is_pending_on_failure_and_can_retry_without_customer_keys(): void
    {
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $org->forceFill(['allow_customer_ssh' => true])->saveOrFail();
        $owner = $this->customer('owner@example.test');
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $owner->id, 'role' => 'owner']);
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('w', 32)]);
        $site = $org->sites()->create(['application' => 'meros', 'title' => 'Site', 'slug' => 'site']);
        $environment = $site->environments()->create(['name' => 'development', 'worker_site_slug' => 'site', 'worker_connection_id' => $worker->id, 'worker_claim_confirmed' => true, 'status' => 'ready']);
        PortalSshKey::create(['site_environment_id' => $environment->id, 'portal_user_id' => $owner->id, 'public_keys' => ['ssh-ed25519 AAAA customer']]);
        $this->signIn($owner);
        $this->put(route('customer.organizations.ssh.update', $org->id), ['allow_customer_ssh' => 'invalid'])->assertSessionHasErrors('allow_customer_ssh');
        $this->assertTrue((bool) $org->fresh()->allow_customer_ssh);
        $fail = true;
        Http::fake(function () use (&$fail) {
            return $fail ? Http::response([], 500) : Http::response(['available' => true, 'enabled' => false, 'port' => 0, 'username' => 'www-data', 'path' => '/var/www/html/public', 'host_key' => '', 'hostname' => 'ssh.example.test', 'unavailable_reason' => null, 'fingerprints' => [], 'idle_timeout_seconds' => 1800, 'idle_warning_seconds' => 300, 'idle_warning' => false, 'idle_expires_at' => null]);
        });
        $this->put(route('customer.organizations.ssh.update', $org->id), ['allow_customer_ssh' => '0'])->assertSessionHasErrors('ssh');
        $this->assertFalse((bool) $org->fresh()->allow_customer_ssh);
        $this->assertTrue($environment->fresh()->ssh_reconcile_pending);
        $this->assertSame([], app(CustomerSsh::class)->aggregate($environment->fresh('site.organization')));
        $fail = false;
        app(CustomerSsh::class)->retryPending();
        $this->assertTrue($environment->fresh()->ssh_reconcile_pending, 'Retries wait for the backoff delay.');
        $retry = route('customer.sites.environments.retry', [$org->id, $site->id, $environment->id]);
        $this->get(route('customer.sites.show', [$org->id, $site->id]))->assertOk()->assertSee($retry);
        $this->post($retry)->assertRedirect()->assertSessionHasNoErrors()
            ->assertSessionHas('status', Copy::text('pages.shared.issues.retry-ssh'));
        $this->assertFalse($environment->fresh()->ssh_reconcile_pending);
        $this->put(route('customer.organizations.ssh.update', $org->id), ['allow_customer_ssh' => '1'])->assertSessionHasNoErrors();
        $this->assertTrue((bool) $org->fresh()->allow_customer_ssh);
    }

    /**
     * Customers see a plain issue and only owners or site administrators can check it.
     *
     * @return void
     */
    public function test_customer_check_status_resolves_a_stale_environment_with_generic_copy(): void
    {
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('w', 32)]);
        $site = $org->sites()->create(['application' => 'meros', 'title' => 'Site', 'slug' => 'site']);
        $environment = $site->environments()->create(['name' => 'production', 'worker_site_slug' => 'site',
            'worker_connection_id' => $worker->id, 'worker_claim_confirmed' => true, 'status' => 'stopped',
            'port' => 18090, 'url' => 'https://site.example.test']);
        $environment->forceFill(['worker_action_pending' => 'start', 'error' => 'private worker diagnostic'])->saveOrFail();
        $this->travel(5)->minutes();
        $owner = $this->customer('owner@example.test');
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $owner->id, 'role' => 'owner']);
        $reader = $this->customer('reader@example.test');
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $reader->id, 'role' => 'reader']);
        $check = route('customer.sites.environments.check', [$org->id, $site->id, $environment->id]);

        $this->signIn($reader);
        $this->get(route('customer.sites.show', [$org->id, $site->id]))->assertOk()
            ->assertSee(Copy::text('pages.shared.issues.reasons.customer-unconfirmed'))
            ->assertDontSee('private worker diagnostic')->assertDontSee($check);
        $this->post($check)->assertForbidden();

        $this->signIn($owner);
        $this->get(route('customer.sites.show', [$org->id, $site->id]))->assertOk()->assertSee($check);
        Http::fake(['*/v1/sites' => Http::response([['application' => 'meros', 'slug' => 'site', 'title' => 'Site', 'port' => 18090,
            'url' => 'https://site.example.test', 'status' => 'ready', 'error' => null]])]);
        $this->post($check)->assertRedirect()->assertSessionHasNoErrors()
            ->assertSessionHas('status', Copy::text('pages.shared.issues.customer-resolved'));
        $this->assertNull($environment->fresh()->worker_action_pending);
        $this->assertSame('ready', $environment->fresh()->status);
        $this->get(route('customer.sites.show', [$org->id, $site->id]))->assertOk()->assertDontSee($check);
    }

    /**
     * Customers see the worker's plain reason for a refused start and can safely try it again.
     *
     * @return void
     */
    public function test_customer_try_again_repeats_a_refused_start_with_its_reason(): void
    {
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('w', 32)]);
        $site = $org->sites()->create(['application' => 'meros', 'title' => 'Site', 'slug' => 'site']);
        $environment = $site->environments()->create(['name' => 'production', 'worker_site_slug' => 'site',
            'worker_connection_id' => $worker->id, 'worker_claim_confirmed' => true, 'status' => 'stopped',
            'port' => 18090, 'url' => 'https://site.example.test']);
        $environment->forceFill(['issue_action' => 'start', 'issue_reason' => 'The theme volume is missing.',
            'issue_definite' => true, 'issue_at' => now()])->saveOrFail();
        $owner = $this->customer('owner@example.test');
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $owner->id, 'role' => 'owner']);
        $reader = $this->customer('reader@example.test');
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $reader->id, 'role' => 'reader']);
        $retry = route('customer.sites.environments.retry', [$org->id, $site->id, $environment->id]);
        $check = route('customer.sites.environments.check', [$org->id, $site->id, $environment->id]);

        $this->signIn($reader);
        $this->get(route('customer.sites.show', [$org->id, $site->id]))->assertOk()
            ->assertSee('The theme volume is missing.')->assertDontSee($retry);
        $this->post($retry)->assertForbidden();

        $this->signIn($owner);
        $this->get(route('customer.sites.show', [$org->id, $site->id]))->assertOk()
            ->assertSee('The theme volume is missing.')->assertSee($retry)->assertSee($check)
            ->assertSee(Copy::text('pages.shared.issues.actions.retry'));
        Http::fake(['*/v1/sites/site/start' => Http::response(['application' => 'meros', 'slug' => 'site', 'title' => 'Site', 'port' => 18090,
            'url' => 'https://site.example.test', 'status' => 'ready', 'error' => null])]);
        $this->post($retry)->assertRedirect()->assertSessionHasNoErrors()
            ->assertSessionHas('status', Copy::text('pages.shared.issues.retry-started', ['environment' => 'Production']));
        $environment->refresh();
        $this->assertSame('ready', $environment->status);
        $this->assertNull($environment->worker_action_pending);
        $this->assertNull($environment->issue_action);
        $this->get(route('customer.sites.show', [$org->id, $site->id]))->assertOk()->assertDontSee($retry);
        $this->post($retry)->assertRedirect()->assertSessionHasErrors('environment');
        Http::assertSentCount(1);
    }

    /**
     * Customers see who is resolving each operation problem without operator detail, and cannot check reserved environments.
     *
     * @return void
     */
    public function test_customer_operation_problems_show_their_owner_without_operator_detail(): void
    {
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('w', 32)]);
        $site = $org->sites()->create(['application' => 'meros', 'title' => 'Site', 'slug' => 'site']);
        $environment = $site->environments()->create(['name' => 'production', 'worker_site_slug' => 'site',
            'worker_connection_id' => $worker->id, 'worker_claim_confirmed' => true, 'status' => 'ready']);
        $recovery = SiteRecovery::create(['site_id' => $site->id, 'kind' => 'restore', 'environments' => [], 'routing' => []]);
        $recovery->forceFill(['state' => 'unknown', 'error' => 'private recovery diagnostic', 'error_code' => Problem::DestinationChanged->value])->saveOrFail();
        $environment->forceFill(['worker_action_pending' => 'recovery:'.$recovery->id])->saveOrFail();
        $sync = SiteSyncRun::create(['site_id' => $site->id, 'source' => 'development', 'destination' => 'staging']);
        $sync->forceFill(['state' => 'running', 'error' => 'private sync diagnostic', 'error_code' => Problem::WorkerUnreachable->value,
            'failure_count' => 1, 'failing_since' => now()])->saveOrFail();
        $owner = $this->customer('owner@example.test');
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $owner->id, 'role' => 'owner']);
        $this->signIn($owner);
        $show = route('customer.sites.show', [$org->id, $site->id]);
        $owners = fn (string $html) => collect(iterator_to_array((new \DOMXPath(tap(new \DOMDocument, fn ($dom) => @$dom->loadHTML($html)))
            ->query('//tr[@data-issue-owner]'))))->mapWithKeys(fn ($row) => [$row->getAttribute('data-issue') => $row->getAttribute('data-issue-owner')])->all();

        $page = $this->get($show)->assertOk()->assertSee(Copy::text('pages.shared.issues.reasons.customer-team'))
            ->assertSee(Copy::text('pages.shared.issues.owners.team'))->assertDontSee('private recovery diagnostic');
        $this->assertSame(['recovery-'.$recovery->id => 'team'], $owners($page->getContent()), 'Quiet retries stay out of Needs attention.');

        $this->travel(Problem::QUIET_SECONDS + 1)->seconds();
        $page = $this->get($show)->assertOk()->assertSee(Copy::text('pages.shared.issues.owners.retrying'))->assertDontSee('private sync diagnostic');
        $this->assertSame('retrying', $owners($page->getContent())['sync-'.$sync->id]);

        Http::fake();
        $this->post(route('customer.sites.environments.check', [$org->id, $site->id, $environment->id]))
            ->assertRedirect()->assertSessionHasErrors(['environment' => Copy::text('pages.shared.issues.outcomes.changed')]);
        Http::assertNothingSent();
    }

    /**
     * Create a verified customer.
     *
     * @param  string  $email  Customer email.
     * @return PortalUser Created customer.
     */
    private function customer(string $email): PortalUser
    {
        $user = PortalUser::create(['name' => $email, 'email' => $email, 'password' => 'customer-password']);
        $user->forceFill(['email_verified_at' => now()])->saveOrFail();

        return $user;
    }

    /**
     * Authenticate a customer with a valid password-version session.
     *
     * @param  PortalUser  $user  Customer to sign in.
     * @return void
     */
    private function signIn(PortalUser $user): void
    {
        $this->actingAs($user, 'customer')->withSession(['customer_password_version' => hash_hmac('sha256', $user->password, config('app.key'))]);
    }

    /**
     * Save which customer payment methods the operator allows.
     *
     * @param  bool  $subscription  Whether card subscriptions are allowed.
     * @param  bool  $invoice  Whether invoice payment is allowed.
     * @return void
     */
    private function paymentMethods(bool $subscription, bool $invoice): void
    {
        FeatureConfiguration::updateOrCreate(['feature' => 'aeris.customer-services', 'scope_key' => 'operator'], [
            'settings' => ['allow_pay_by_subscription' => $subscription, 'allow_pay_by_invoice' => $invoice],
        ]);
    }
}
