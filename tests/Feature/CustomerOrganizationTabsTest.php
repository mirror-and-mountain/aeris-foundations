<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use MM\Aeris\CustomerPortal\Models\PortalMembership;
use MM\Aeris\CustomerPortal\Models\PortalPlan;
use MM\Aeris\CustomerPortal\Models\PortalPurchase;
use MM\Aeris\CustomerPortal\Models\PortalSiteRequest;
use MM\Aeris\CustomerPortal\Models\PortalSshKey;
use MM\Aeris\CustomerPortal\Models\PortalUser;
use MM\Aeris\CustomerPortal\Services\CustomerSsh;
use MM\Aeris\Features\Models\FeatureConfiguration;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Sites\Services\EnvironmentSizes;
use MM\Aeris\Support\Copy;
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
        config(['services.aeris_worker.local_portal_enabled' => true, 'aeris.organizations_enabled' => true]);
        $setting = PortalSetting::current();
        $setting->id = 1;
        $setting->customer_portals_enabled = true;
        $setting->saveOrFail();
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
        $allowed = $org->sites()->create(['title' => 'Visible site', 'slug' => 'visible']);
        $hidden = $org->sites()->create(['title' => 'Hidden site', 'slug' => 'hidden']);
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
            ->assertDontSee(route('customer.domains.index', $org->id))
            ->assertDontSee(route('customer.organizations.users', $org->id))->assertSee(route('customer.alerts.show', $org->id));
        $this->get(route('customer.organizations.users', $org->id))->assertForbidden();
        $this->get(route('customer.organizations.settings', $org->id))->assertForbidden();
        $this->put(route('customer.organizations.ssh.update', $org->id), ['allow_customer_ssh' => '1'])->assertForbidden();
        $this->assertFalse((bool) $org->fresh()->allow_customer_ssh);
        $this->signIn($owner);
        $this->get(route('customer.organizations.show', $org->id))->assertOk()->assertSee('Hidden site')->assertDontSee('Invite customer')
            ->assertSee(route('customer.billing.show', $org->id))->assertDontSee('class="card stat-card"', false);
        $this->get(route('customer.organizations.users', $org->id))->assertOk()->assertSee('Invite customer')
            ->assertDontSee('form="member-'.$ownerMembership->id.'"', false)
            ->assertDontSee(route('customer.members.destroy', [$org->id, $ownerMembership->id]));
        $this->get(route('customer.organizations.settings', $org->id))->assertOk()->assertSee('Customer SSH access')
            ->assertSee(route('customer.organizations.mfa.update', $org->id))
            ->assertSee('name="require_customer_mfa"', false)->assertSee('name="current_password"', false);
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $this->get(route('customer.organizations.users', $other->id))->assertNotFound();
    }

    /**
     * Unassigned site administrators retain organization access without billing or site access.
     *
     * @return void
     */
    public function test_unassigned_site_administrator_can_view_organization_but_not_its_sites_or_billing(): void
    {
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $site = $org->sites()->create(['title' => 'Private site', 'slug' => 'private']);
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
     * Show authorized alert navigation and mark canonical and legacy tabs current.
     *
     * @return void
     */
    public function test_navigation_shows_alerts_to_authorized_roles_and_marks_tabs_current(): void
    {
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $owner = $this->customer('owner@example.test');
        $member = PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $owner->id, 'role' => 'owner']);
        $this->signIn($owner);
        foreach (['customer.', 'customer.legacy.'] as $prefix) {
            foreach (['organizations.show', 'organizations.requests', 'organizations.orders', 'organizations.users', 'organizations.settings', 'alerts.show', 'billing.show', 'domains.index'] as $name) {
                FeatureConfiguration::updateOrCreate(['feature' => 'aeris.customer-portals', 'scope_key' => 'operator'], [
                    'settings' => ['plan_mode' => $name === 'organizations.orders' ? 'purchase' : 'request'],
                ]);
                $response = $this->get(route($prefix.$name, $org->id))->assertOk();
                $this->assertMatchesRegularExpression('/href="'.preg_quote(route('customer.'.$name, $org->id), '/').'"\\s+aria-current="page"/', $response->getContent());
            }
        }
        $member->update(['role' => 'reader']);
        $this->get(route('customer.organizations.show', $org->id))->assertOk()
            ->assertDontSee(route('customer.alerts.show', $org->id));
        $this->get(route('customer.organizations.requests', $org->id))->assertForbidden();
        $this->get(route('customer.legacy.organizations.requests', $org->id))->assertForbidden();
        $this->get(route('customer.organizations.orders', $org->id))->assertForbidden();
    }

    /**
     * Purchase and request navigation follows the configured mode without blocking history URLs.
     *
     * @return void
     */
    public function test_order_and_request_navigation_matches_plan_mode(): void
    {
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $owner = $this->customer('owner@example.test');
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $owner->id, 'role' => 'owner']);
        $this->signIn($owner);
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        foreach (['request', 'purchase'] as $mode) {
            FeatureConfiguration::updateOrCreate(['feature' => 'aeris.customer-portals', 'scope_key' => 'operator'], ['settings' => ['plan_mode' => $mode]]);
            $visible = $mode === 'request' ? 'requests' : 'orders';
            $hidden = $mode === 'request' ? 'orders' : 'requests';
            $this->get(route('customer.organizations.show', $org->id))->assertOk()
                ->assertSee('href="'.route('customer.organizations.'.$visible, $org->id).'"', false)
                ->assertDontSee('href="'.route('customer.organizations.'.$hidden, $org->id).'"', false);
            $this->get(route('customer.alerts.show', $org->id))->assertOk()
                ->assertSee('href="'.route('customer.organizations.'.$visible, $org->id).'"', false)
                ->assertDontSee('href="'.route('customer.organizations.'.$hidden, $org->id).'"', false);
            $this->get(route('customer.organizations.'.$hidden, $org->id))->assertOk();
            $this->get(route('organizations.index'))->assertOk()
                ->assertSee('href="'.route('customer-'.$visible.'.index').'"', false)
                ->assertDontSee('href="'.route('customer-'.$hidden.'.index').'"', false);
            $this->get(route('customer-'.$hidden.'.index'))->assertOk();
        }
    }

    /**
     * Requests and checkout recovery stay on an owner-only page across plan modes.
     *
     * @return void
     */
    public function test_request_page_preserves_forms_history_and_checkout_recovery(): void
    {
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $owner = $this->customer('owner@example.test');
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $owner->id, 'role' => 'owner']);
        $plan = PortalPlan::create(['name' => 'Launch', 'enabled' => true, 'currency' => 'USD', 'monthly_price' => 1200, 'environments' => ['production' => 'basic']]);
        $record = PortalSiteRequest::create(['organization_id' => $org->id, 'portal_user_id' => $owner->id, 'portal_plan_id' => $plan->id,
            'title' => 'Requested site', 'slug' => 'requested-site', 'admin_user' => 'admin', 'admin_email' => 'admin@example.test',
            'plan_snapshot' => $plan->snapshot() + ['price' => 1200, 'period' => 'monthly']]);
        $purchase = PortalPurchase::create(['organization_id' => $org->id, 'portal_site_request_id' => $record->id,
            'reference' => str_repeat('a', 32), 'hold_id' => str_repeat('b', 32), 'hold_environments' => [],
            'state' => 'checkout', 'checkout_expires_at' => now()->addHour(), 'checkout_url' => 'https://checkout.stripe.com/c/pay/cs_test_123']);
        $this->signIn($owner);
        FeatureConfiguration::updateOrCreate(['feature' => 'aeris.customer-portals', 'scope_key' => 'operator'], ['settings' => ['plan_mode' => 'request']]);
        $page = route('customer.organizations.requests', $org->id);
        $this->get(route('customer.organizations.show', $org->id))->assertOk()->assertSee($page)
            ->assertDontSee('Requested site')->assertDontSee('Resume checkout for')->assertDontSee('name="plan"', false);
        $orders = route('customer.organizations.orders', $org->id);
        $this->get($page)->assertOk()->assertDontSee('Requested site')->assertSee(route('customer.requests.create', $org->id))
            ->assertDontSee('name="plan"', false)
            ->assertDontSee(route('customer.checkout.show', [$org->id, $purchase->id]));
        $requestPage = $this->get(route('customer.requests.create', $org->id))->assertOk()
            ->assertSee(route('customer.requests.store', $org->id))->assertDontSee('name="password"', false);
        $this->assertMatchesRegularExpression('/href="'.preg_quote($page, '/').'"\\s+aria-current="page"/', $requestPage->getContent());
        $this->get($orders)->assertOk()->assertSee('Requested site')
            ->assertSee(route('customer.checkout.show', [$org->id, $purchase->id]))->assertSee(route('customer.checkout.cancel', [$org->id, $purchase->id]));
        foreach (['returned', 'cancelled'] as $checkout) {
            $this->get(route('customer.organizations.show', ['organization' => $org->id, 'checkout' => $checkout]))
                ->assertRedirect(route('customer.organizations.orders', ['organization' => $org->id, 'checkout' => $checkout]));
        }
        FeatureConfiguration::where('feature', 'aeris.customer-portals')->where('scope_key', 'operator')->firstOrFail()->update(['settings' => ['plan_mode' => 'purchase']]);
        $this->get($orders)->assertOk()->assertSee(route('customer.checkout.create', $org->id))
            ->assertDontSee('action="'.route('customer.checkout.store', $org->id).'"', false)->assertDontSee('name="password"', false);
        $purchasePage = $this->get(route('customer.checkout.create', $org->id))->assertOk()
            ->assertSee(route('customer.checkout.store', $org->id))->assertDontSee('name="password"', false)
            ->assertDontSee('name="admin_user"', false)->assertDontSee('name="admin_email"', false);
        $this->assertMatchesRegularExpression('/href="'.preg_quote($orders, '/').'"\\s+aria-current="page"/', $purchasePage->getContent());
    }

    /**
     * Request history is searchable by site and plan and filterable without hiding statuses by default.
     *
     * @return void
     */
    public function test_requests_search_and_status_filters_and_request_page_authorization(): void
    {
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $owner = $this->customer('owner@example.test');
        $reader = $this->customer('reader@example.test');
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $owner->id, 'role' => 'owner']);
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $reader->id, 'role' => 'reader']);
        $site = $org->sites()->create(['title' => 'Ready site', 'slug' => 'ready-site']);
        foreach ([
            ['Active project', 'active-short', 'Launch', 'pending', null],
            ['Completed project', 'completed-short', 'Premium', 'submitted', $site->id],
            ['Cancelled project', 'cancelled-short', 'Launch', 'cancelled', null],
        ] as [$title, $slug, $plan, $status, $siteId]) {
            PortalSiteRequest::create(['organization_id' => $org->id, 'portal_user_id' => $owner->id, 'site_id' => $siteId,
                'title' => $title, 'slug' => $slug, 'admin_user' => 'admin', 'admin_email' => 'admin@example.test',
                'plan_snapshot' => ['name' => $plan], 'status' => $status]);
        }
        FeatureConfiguration::updateOrCreate(['feature' => 'aeris.customer-portals', 'scope_key' => 'operator'], ['settings' => ['plan_mode' => 'request']]);
        $this->signIn($owner);
        $requests = route('customer.organizations.requests', $org->id);
        $this->get($requests)->assertOk()->assertSee('Active project')->assertSee('Completed project')->assertSee('Cancelled project')
            ->assertSee('value="all" selected', false)->assertSee(route('customer.sites.show', [$org->id, $site->id]));
        $this->get($requests.'?status=cancelled')->assertOk()->assertSee('Cancelled project')->assertDontSee('Active project');
        $this->get($requests.'?q=PREMIUM')->assertOk()->assertSee('Completed project')->assertDontSee('Active project');
        $this->get($requests.'?q=active-short&status=pending')->assertOk()->assertSee('Active project')->assertDontSee('Completed project');
        $this->get($requests.'?q=missing')->assertOk()->assertSee('No requests match these filters.');
        $this->get($requests.'?status=invalid')->assertSessionHasErrors('status');
        $this->get(route('customer.legacy.requests.create', $org->id))->assertOk();
        $this->get(route('customer.requests.create', $other->id))->assertNotFound();
        $this->signIn($reader);
        $this->get(route('customer.requests.create', $org->id))->assertForbidden();
        $this->signIn($owner);
        FeatureConfiguration::where('feature', 'aeris.customer-portals')->where('scope_key', 'operator')->firstOrFail()->update(['settings' => ['plan_mode' => 'purchase']]);
        $this->get(route('customer.requests.create', $org->id))->assertNotFound();
        $this->get($requests)->assertOk()->assertDontSee(route('customer.requests.create', $org->id));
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
        $plan = PortalPlan::create(['name' => 'Launch', 'enabled' => true, 'currency' => 'USD', 'monthly_price' => 1200, 'environments' => ['production' => 'basic']]);
        $purchases = [];
        foreach ([
            ['Active project', 'active-short', 'Launch', 'checkout'],
            ['Expired project', 'expired-short', 'Premium', 'released'],
            ['Cancelled project', 'cancelled-short', 'Launch', 'cancelled'],
            ['Recovery project', 'recovery-short', 'Premium', 'refund_required'],
            ['Old attempt', 'old-short', 'Launch', 'superseded'],
        ] as $index => [$title, $slug, $planName, $state]) {
            $record = PortalSiteRequest::create(['organization_id' => $org->id, 'portal_user_id' => $owner->id, 'portal_plan_id' => $plan->id,
                'title' => $title, 'slug' => $slug, 'admin_user' => 'admin', 'admin_email' => 'admin@example.test',
                'plan_snapshot' => array_replace($plan->snapshot(), ['name' => $planName])]);
            $purchases[] = PortalPurchase::create(['organization_id' => $org->id, 'portal_site_request_id' => $record->id,
                'reference' => str_repeat((string) $index, 32), 'hold_id' => str_repeat((string) $index, 32),
                'hold_environments' => [], 'state' => $state]);
        }
        $this->signIn($owner);
        $orders = route('customer.organizations.orders', $org->id);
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
     * Restrict the purchase page to owners while purchase mode is enabled.
     *
     * @return void
     */
    public function test_purchase_page_requires_owner_access_and_purchase_mode(): void
    {
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $owner = $this->customer('owner@example.test');
        $reader = $this->customer('reader@example.test');
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $owner->id, 'role' => 'owner']);
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $reader->id, 'role' => 'reader']);
        FeatureConfiguration::updateOrCreate(['feature' => 'aeris.customer-portals', 'scope_key' => 'operator'], ['settings' => ['plan_mode' => 'purchase']]);
        $this->signIn($owner);
        $this->get(route('customer.checkout.create', $org->id))->assertOk()->assertSee(route('customer.checkout.store', $org->id));
        $this->get(route('customer.legacy.checkout.create', $org->id))->assertOk();
        $this->get(route('customer.checkout.create', $other->id))->assertNotFound();
        $this->signIn($reader);
        $this->get(route('customer.checkout.create', $org->id))->assertForbidden();
        $this->signIn($owner);
        FeatureConfiguration::where('feature', 'aeris.customer-portals')->where('scope_key', 'operator')->firstOrFail()->update(['settings' => ['plan_mode' => 'request']]);
        $this->get(route('customer.checkout.create', $org->id))->assertNotFound();
        $this->get(route('customer.organizations.orders', $org->id))->assertOk()->assertDontSee(route('customer.checkout.create', $org->id));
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
        PortalPlan::create(['name' => 'Launch', 'enabled' => true, 'currency' => 'GBP', 'monthly_price' => 1000,
            'environments' => ['production' => 'basic', 'staging' => 'basic']]);
        $this->signIn($owner);

        foreach (['request' => 'customer.requests.create', 'purchase' => 'customer.checkout.create'] as $mode => $route) {
            FeatureConfiguration::updateOrCreate(['feature' => 'aeris.customer-portals', 'scope_key' => 'operator'], ['settings' => ['plan_mode' => $mode]]);
            $this->get(route($route, $org->id))->assertOk()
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
        $site = $org->sites()->create(['title' => 'Visible site', 'slug' => 'visible']);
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
        $this->get(route('customer.organizations.users', $org->id))->assertOk()->assertSee(route('customer.members.destroy', [$org->id, $member->id]));
        $this->patch(route('customer.members.update', [$org->id, $member->id]), ['role' => 'reader'])->assertSessionHasErrors('role');
        $this->assertSame('owner', $member->fresh()->role);
        $this->delete(route('customer.members.destroy', [$org->id, $member->id]))->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('portal_memberships', ['id' => $member->id]);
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
        $site = $org->sites()->create(['title' => 'Site', 'slug' => 'site']);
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
        $site = $org->sites()->create(['title' => 'Site', 'slug' => 'site']);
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
        Http::fake(['*/v1/sites' => Http::response([['slug' => 'site', 'title' => 'Site', 'port' => 18090,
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
        $site = $org->sites()->create(['title' => 'Site', 'slug' => 'site']);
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
        Http::fake(['*/v1/sites/site/start' => Http::response(['slug' => 'site', 'title' => 'Site', 'port' => 18090,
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
}
