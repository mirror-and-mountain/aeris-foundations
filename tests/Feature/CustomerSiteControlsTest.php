<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use MM\Aeris\CustomerPortal\Models\PortalMembership;
use MM\Aeris\CustomerPortal\Models\PortalPlan;
use MM\Aeris\CustomerPortal\Models\PortalSiteRequest;
use MM\Aeris\CustomerPortal\Models\PortalUser;
use MM\Aeris\CustomerPortal\Services\CustomerPlanEnvironments;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Sites\Models\SiteRecovery;
use MM\Aeris\Sites\Services\SiteRecoveries;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Models\WorkerConnection;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class CustomerSiteControlsTest extends TestCase
{
    use RefreshDatabase;
    use UsesPortalAuthentication;

    private Organization $org;

    private Site $site;

    private SiteEnvironment $production;

    /**
     * Enable the customer portal and create a plan site with one running environment.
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
        Http::preventStrayRequests();
        $this->org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('w', 32)]);
        $this->site = $this->org->sites()->create(['title' => 'Shop', 'slug' => 'shop']);
        $this->production = $this->site->environments()->create(['name' => 'production', 'worker_site_slug' => 'shop',
            'worker_connection_id' => $worker->id, 'worker_claim_confirmed' => true, 'status' => 'ready',
            'port' => 18090, 'url' => 'https://shop.example.test']);
        $this->site->update(['root_environment_id' => $this->production->id]);
    }

    /**
     * Owners get controls and plan cancellation; site admins get controls only; readers only view.
     *
     * @return void
     */
    public function test_site_page_shows_controls_and_plan_details_by_role(): void
    {
        $request = $this->planRequest(['stripe_subscription_id' => 'sub_123', 'billing_status' => 'active']);
        $lifecycle = route('customer.sites.environments.lifecycle', [$this->org->id, $this->site->id, $this->production->id]);
        $cancel = route('customer.billing.cancel', [$this->org->id, $request->id]);
        $page = route('customer.sites.show', [$this->org->id, $this->site->id]);

        $this->signIn($this->member('owner'));
        $this->get($page)->assertOk()->assertSee($lifecycle)->assertSee($cancel)
            ->assertSee(Copy::text('pages.sites.show.plan-details.heading'))->assertSee('Business')
            ->assertSee('GBP 49.00 per month')->assertSee('custom domain included')
            ->assertSee(route('customer.environment-domain.show', [$this->org->id, $this->site->id, $this->production->id]))
            ->assertDontSee(Copy::text('pages.sites.show.content.hosting-details'))
            ->assertDontSee('organizations.sites')->assertDontSee('<use href="#icon-delete">', false);

        $this->signIn($this->member('site_admin', true));
        $this->get($page)->assertOk()->assertSee($lifecycle)->assertDontSee($cancel)
            ->assertSee(Copy::text('pages.sites.show.plan-details.heading'));

        $this->signIn($this->member('reader'));
        $this->get($page)->assertOk()->assertDontSee($lifecycle)->assertDontSee($cancel);
    }

    /**
     * Lifecycle controls follow membership, assignment and organization boundaries.
     *
     * @return void
     */
    public function test_lifecycle_authorization_follows_membership(): void
    {
        $lifecycle = route('customer.sites.environments.lifecycle', [$this->org->id, $this->site->id, $this->production->id]);
        $this->signIn($this->member('reader'));
        $this->post($lifecycle, ['action' => 'stop'])->assertForbidden();
        $this->signIn($this->member('site_admin'));
        $this->post($lifecycle, ['action' => 'stop'])->assertNotFound();
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $this->post(route('customer.sites.environments.lifecycle', [$other->id, $this->site->id, $this->production->id]),
            ['action' => 'stop'])->assertNotFound();

        Http::fake(['*/v1/sites/shop/stop' => Http::response(['slug' => 'shop', 'title' => 'Shop', 'port' => 18090,
            'url' => 'https://shop.example.test', 'status' => 'stopped', 'error' => null])]);
        $this->signIn($this->member('site_admin', true));
        $this->post($lifecycle, ['action' => 'stop'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('stopped', $this->production->fresh()->status);
    }

    /**
     * Customers cannot choose workers or clone into environments outside the existing site.
     *
     * @return void
     */
    public function test_customer_clone_is_limited_to_existing_destinations(): void
    {
        $this->signIn($this->member('owner'));
        $clone = route('customer.sites.clone', [$this->org->id, $this->site->id]);
        $this->post($clone, ['source' => 'production', 'destination' => 'staging', 'confirmation' => 'overwrite',
            'worker_connection_id' => $this->production->worker_connection_id])->assertSessionHasErrors('worker_connection_id');
        $this->post($clone, ['source' => 'production', 'destination' => 'staging', 'confirmation' => 'overwrite'])->assertNotFound();
        $this->assertFalse(\Route::has('customer.sites.environments.destroy'));
        $this->assertFalse(\Route::has('customer.sites.environments.resources'));
        $this->assertFalse(\Route::has('customer.sites.migrate'));
    }

    /**
     * Browser VS Code requires the organization's customer VS Code policy.
     *
     * @return void
     */
    public function test_vscode_requires_organization_policy(): void
    {
        $development = $this->site->environments()->create(['name' => 'development', 'worker_site_slug' => 'shop-dev',
            'worker_connection_id' => $this->production->worker_connection_id, 'worker_claim_confirmed' => true, 'status' => 'ready', 'port' => 18091]);
        $theme = route('customer.sites.environments.theme.edit', [$this->org->id, $this->site->id, $development->id]);
        $owner = $this->member('owner');
        $this->signIn($owner);
        $this->get(route('customer.sites.show', [$this->org->id, $this->site->id]))->assertOk()->assertDontSee($theme);
        $this->get($theme)->assertForbidden();

        $this->put(route('customer.organizations.vscode.update', $this->org->id), ['allow_customer_vscode' => '1'])->assertRedirect();
        $this->assertTrue($this->org->fresh()->allow_customer_vscode);
        $this->get(route('customer.sites.show', [$this->org->id, $this->site->id]))->assertOk()->assertSee($theme);

        $this->signIn($this->member('site_admin', true));
        $this->put(route('customer.organizations.vscode.update', $this->org->id), ['allow_customer_vscode' => '0'])->assertForbidden();
    }

    /**
     * Operators see plan details alongside hosting details and can set the VS Code policy.
     *
     * @return void
     */
    public function test_operator_site_page_shows_plan_and_hosting_details(): void
    {
        $request = $this->planRequest(['stripe_subscription_id' => 'sub_123', 'billing_status' => 'active']);
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->get(route('organizations.sites.show', [$this->org->id, $this->site->id]))->assertOk()
            ->assertSee(Copy::text('pages.sites.show.plan-details.heading'))->assertSee('Business')
            ->assertSee(Copy::text('pages.sites.show.content.hosting-details'))
            ->assertDontSee(route('customer.billing.cancel', [$this->org->id, $request->id]));
        $this->put(route('organizations.customer-vscode.update', $this->org->id), ['allow_customer_vscode' => '1'])->assertRedirect();
        $this->assertTrue($this->org->fresh()->allow_customer_vscode);
    }

    /**
     * Approved requests clone missing plan environments from the ready root, one at a time.
     *
     * @return void
     */
    public function test_requested_plan_environments_are_cloned_from_the_root(): void
    {
        $request = $this->planRequest();
        $calls = [];
        $this->mock(SiteRecoveries::class, function ($mock) use (&$calls): void {
            $mock->shouldReceive('clone')->andReturnUsing(function (Site $site, string $source, string $destination) use (&$calls): SiteRecovery {
                $calls[] = [$source, $destination];

                return new SiteRecovery;
            });
        });

        app(CustomerPlanEnvironments::class)->runPending();
        $this->assertSame([['production', 'staging']], $calls);
        $this->assertNull($request->fresh()->plan_environments_completed_at);

        $this->site->environments()->create(['name' => 'staging', 'worker_site_slug' => 'shop-staging',
            'worker_connection_id' => $this->production->worker_connection_id, 'worker_claim_confirmed' => true, 'status' => 'ready', 'port' => 18092]);
        app(CustomerPlanEnvironments::class)->runPending();
        $this->assertSame(1, count($calls));
        $this->assertNotNull($request->fresh()->plan_environments_completed_at);
    }

    /**
     * Create the site's request with immutable plan terms.
     *
     * @param  array<string, mixed>  $billing  Service subscription billing state.
     * @return PortalSiteRequest Created request.
     */
    private function planRequest(array $billing = []): PortalSiteRequest
    {
        $user = PortalUser::create(['name' => 'Requester', 'email' => 'requester@example.test', 'password' => 'customer-password']);
        $plan = PortalPlan::create(['name' => 'Business', 'enabled' => true, 'currency' => 'GBP', 'monthly_price' => 4900, 'environments' => ['production' => 'basic']]);

        $request = PortalSiteRequest::create(['organization_id' => $this->org->id, 'portal_user_id' => $user->id, 'portal_plan_id' => $plan->id,
            'site_id' => $this->site->id, 'title' => 'Shop', 'slug' => 'shop', 'admin_user' => 'admin', 'admin_email' => 'admin@example.test',
            'status' => 'submitted', 'plan_snapshot' => ['name' => 'Business', 'currency' => 'GBP', 'price' => 4900, 'period' => 'monthly',
                'environments' => ['staging' => ['id' => 'small', 'name' => 'Small', 'allocation' => []],
                    'production' => ['id' => 'medium', 'name' => 'Medium', 'allocation' => []]],
                'included_domains' => ['production']]]);
        $request->subscription->update($billing);

        return $request;
    }

    /**
     * Create a verified customer with a role in the organization.
     *
     * @param  string  $role  Membership role.
     * @param  bool  $assigned  Whether a site administrator is assigned to the site.
     * @return PortalUser Created customer.
     */
    private function member(string $role, bool $assigned = false): PortalUser
    {
        $user = PortalUser::create(['name' => $role, 'email' => $role.($assigned ? '-assigned' : '').'@example.test', 'password' => 'customer-password']);
        $user->forceFill(['email_verified_at' => now()])->saveOrFail();
        $membership = PortalMembership::create(['organization_id' => $this->org->id, 'portal_user_id' => $user->id, 'role' => $role]);
        if ($assigned) {
            $membership->sites()->attach($this->site);
        }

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
