<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use MM\Aeris\CustomerPortal\Models\PortalBillingAccount;
use MM\Aeris\CustomerPortal\Models\PortalMembership;
use MM\Aeris\CustomerPortal\Models\PortalPlan;
use MM\Aeris\CustomerPortal\Models\PortalSiteRequest;
use MM\Aeris\CustomerPortal\Models\PortalUser;
use MM\Aeris\CustomerPortal\Models\ServicePlanChange;
use MM\Aeris\CustomerPortal\Services\CustomerPlanChanges;
use MM\Aeris\Features\Models\FeatureConfiguration;
use MM\Aeris\Integrations\Models\Integration;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Sites\Services\EnvironmentSizes;
use MM\Aeris\Sites\Services\ResourcePlans;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Models\Location;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Models\WorkerPool;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class CustomerPlanChangeTest extends TestCase
{
    use RefreshDatabase;
    use UsesPortalAuthentication;

    private Organization $organization;

    private WorkerConnection $worker;

    private PortalPlan $launch;

    /**
     * Enable customer hosting with a subscribed organization and its owner.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        config(['services.aeris_worker.local_portal_enabled' => true]);
        $setting = PortalSetting::current();
        $setting->id = 1;
        $setting->customer_portals_enabled = true;
        $setting->saveOrFail();
        FeatureConfiguration::updateOrCreate(['feature' => 'aeris.customer-services', 'scope_key' => 'operator'], ['settings' => ['allow_pay_by_subscription' => true]]);
        FeatureConfiguration::updateOrCreate(['feature' => 'service:web-hosting', 'scope_key' => 'operator'], ['settings' => ['application_meros' => true]]);
        Integration::create(['provider' => 'stripe', 'enabled' => true, 'credentials' => ['secret_key' => 'sk_test_123', 'webhook_secret' => 'whsec_123'], 'settings' => []]);
        $this->worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('w', 32)]);
        $this->organization = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $this->organization->workerAssignments()->create(['worker_connection_id' => $this->worker->id]);
        $customer = PortalUser::create(['name' => 'Customer', 'email' => 'customer@example.test', 'password' => 'customer-password']);
        $customer->forceFill(['email_verified_at' => now()])->saveOrFail();
        PortalMembership::create(['organization_id' => $this->organization->id, 'portal_user_id' => $customer->id, 'role' => 'owner']);
        $this->actingAs($customer, 'customer')->withSession(['customer_password_version' => hash_hmac('sha256', $customer->password, config('app.key'))]);
        $this->launch = PortalPlan::create(['applications' => ['meros'], 'name' => 'Launch', 'enabled' => true, 'currency' => 'USD', 'monthly_price' => 1200,
            'environments' => ['production' => 'basic']]);
        $this->offerThroughPool($this->launch);
    }

    /**
     * A customer change on the same server resizes, restarts and invoices the prorated difference.
     *
     * @return void
     */
    public function test_customer_change_resizes_in_place_and_prorates_the_subscription(): void
    {
        $grow = PortalPlan::create(['applications' => ['meros'], 'name' => 'Grow', 'enabled' => true, 'currency' => 'USD', 'monthly_price' => 2400,
            'environments' => ['production' => 'standard', 'staging' => 'basic']]);
        $this->offerThroughPool($grow);
        $order = $this->planSite();
        $standard = EnvironmentSizes::find('production', 'standard');
        $limits = EnvironmentSizes::allocation(EnvironmentSizes::find('production', 'basic'), 'production');
        $status = 'ready';
        $this->fakeWorker($limits, $status);
        Http::fake(['api.stripe.com/v1/subscriptions/sub_123' => fn (ClientRequest $request) => Http::response([
            'id' => 'sub_123', 'customer' => 'cus_123', 'livemode' => false, 'status' => 'active',
            'items' => ['data' => [['id' => 'si_123', 'price' => ['id' => 'price_old', 'product' => 'prod_123']]]],
        ])]);

        $this->get(route('customer.billing.plan', [$this->organization->id, $order->id]))->assertOk()
            ->assertSee('Grow')->assertSee('Stays on its current server');
        $this->post(route('customer.billing.plan.store', [$this->organization->id, $order->id]), ['plan' => $grow->id, 'confirm' => '1'])
            ->assertSessionHasNoErrors()->assertSessionHas('status');

        $change = ServicePlanChange::sole();
        $this->assertSame(['complete', 'resize', 'customer'], [$change->state, $change->method, $change->requested_by]);
        $environment = $order->site->environments()->sole();
        $expected = EnvironmentSizes::allocation($standard, 'production');
        $this->assertSame([$expected, 'ready', 'standard'], [$environment->resource_allocation, $environment->status, $environment->size_snapshot['id']]);
        $order->refresh();
        $this->assertSame([$grow->id, 2400, 'monthly'], [$order->portal_plan_id, $order->plan_snapshot['price'], $order->plan_snapshot['period']]);
        $this->assertSame($grow->id, $order->subscription->portal_plan_id);
        $this->assertArrayHasKey('staging', $order->site->fresh()->resource_plan);
        Http::assertSent(fn (ClientRequest $request) => $request->method() === 'POST' && str_ends_with($request->url(), '/subscriptions/sub_123')
            && $request['proration_behavior'] === 'always_invoice' && $request['items'][0]['id'] === 'si_123'
            && (int) $request['items'][0]['price_data']['unit_amount'] === 2400 && $request['items'][0]['price_data']['product'] === 'prod_123'
            && $request->header('Idempotency-Key')[0] === 'aeris-plan-change-'.$change->id);
        Http::assertSent(fn (ClientRequest $request) => str_ends_with($request->url(), '/v1/sites/example/start'));
    }

    /**
     * An operator can change a complimentary site's plan without worker work when sizes already match, and Stripe is untouched.
     *
     * @return void
     */
    public function test_operator_change_of_a_complimentary_site_skips_stripe(): void
    {
        $this->setUpPortalAuthentication();
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $renamed = PortalPlan::create(['applications' => ['meros'], 'name' => 'Launch plus', 'enabled' => true, 'currency' => 'USD', 'monthly_price' => 1500,
            'environments' => ['production' => 'basic']]);
        $this->offerThroughPool($renamed);
        $order = $this->planSite('complimentary', null);
        $subscription = $order->subscription;

        $this->get(route('customer-subscriptions.plan', $subscription->id))->assertOk()->assertSee('Launch plus');
        $this->post(route('customer-subscriptions.plan.store', $subscription->id), ['plan' => $renamed->id, 'confirm' => '1'])
            ->assertSessionHasNoErrors();

        $this->assertSame('complete', ServicePlanChange::sole()->state);
        $this->assertSame($renamed->id, $order->fresh()->portal_plan_id);
        Http::assertNothingSent();
    }

    /**
     * A plan that drops an installed environment is refused, and per-environment resizing stays plan-managed.
     *
     * @return void
     */
    public function test_plan_sites_cannot_drop_environments_or_resize_individually(): void
    {
        $order = $this->planSite();
        $order->site->environments()->create(['name' => 'staging', 'worker_site_slug' => 'example-staging', 'worker_claim_confirmed' => true,
            'worker_connection_id' => $this->worker->id, 'status' => 'stopped', 'port' => 18083, 'url' => 'https://staging.example.test',
            'resource_allocation' => EnvironmentSizes::allocation(EnvironmentSizes::find('staging', 'basic'), 'staging')]);
        $smaller = PortalPlan::create(['applications' => ['meros'], 'name' => 'Solo', 'enabled' => true, 'currency' => 'USD', 'monthly_price' => 900,
            'environments' => ['production' => 'basic']]);
        $this->offerThroughPool($smaller);

        $preview = app(CustomerPlanChanges::class)->preview($order->fresh(), $smaller->fresh());
        $this->assertStringContainsString('Staging', $preview['blocker']);
        $this->post(route('customer.billing.plan.store', [$this->organization->id, $order->id]), ['plan' => $smaller->id, 'confirm' => '1'])
            ->assertSessionHasErrors('plan');
        $this->assertDatabaseCount('service_plan_changes', 0);
        $this->assertNull(app(CustomerPlanChanges::class)->preview($order->fresh(), $this->launch->fresh())['method']);

        $this->setUpPortalAuthentication();
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $environment = $order->site->environments()->where('name', 'staging')->firstOrFail();
        $this->putJson("/organizations/{$this->organization->id}/sites/{$order->site_id}/environments/{$environment->id}/resources", [])
            ->assertConflict();
        Http::assertNothingSent();
    }

    /**
     * Plans that do not include the site's application are neither listed nor accepted, even when otherwise compatible.
     *
     * @return void
     */
    public function test_plan_change_requires_the_sites_application(): void
    {
        $this->registerTestApplication('laravel');
        $order = $this->planSite();
        $other = PortalPlan::create(['applications' => ['laravel'], 'name' => 'Laravel launch', 'enabled' => true, 'currency' => 'USD',
            'monthly_price' => 1500, 'environments' => ['production' => 'basic']]);
        $this->offerThroughPool($other);

        $this->assertNotContains($other->id, array_map(fn (array $option): int => $option['plan']->id, app(CustomerPlanChanges::class)->options($order->fresh())));
        $this->assertSame(Copy::text('messages.plan-changes.application'),
            app(CustomerPlanChanges::class)->preview($order->fresh(), $other->fresh())['blocker']);
        $this->post(route('customer.billing.plan.store', [$this->organization->id, $order->id]), ['plan' => $other->id, 'confirm' => '1'])
            ->assertSessionHasErrors('plan');
        $this->assertDatabaseCount('service_plan_changes', 0);
        Http::assertNothingSent();
    }

    /**
     * Refuse an in-place change when the server cannot also keep the new plan's uncreated environments.
     *
     * @return void
     */
    public function test_in_place_change_requires_capacity_for_uncreated_environments(): void
    {
        $grow = PortalPlan::create(['applications' => ['meros'], 'name' => 'Grow', 'enabled' => true, 'currency' => 'USD', 'monthly_price' => 2400,
            'environments' => ['production' => 'standard', 'staging' => 'basic']]);
        $this->offerThroughPool($grow);
        $order = $this->planSite();
        $basic = ResourcePlans::total([EnvironmentSizes::allocation(EnvironmentSizes::find('production', 'basic'), 'production')]);
        $standard = ResourcePlans::total([EnvironmentSizes::allocation(EnvironmentSizes::find('production', 'standard'), 'production')]);
        $capacity = $this->workerCapacity();
        $capacity['remaining'] = ['cpu_millis' => $standard['cpu_millis'] - $basic['cpu_millis'],
            'memory_mb' => $standard['memory_mb'] - $basic['memory_mb']];
        Http::fake(['worker.example/v1/worker' => Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'resources' => $capacity])]);

        $this->post(route('customer.billing.plan.store', [$this->organization->id, $order->id]), ['plan' => $grow->id, 'confirm' => '1'])
            ->assertSessionHasErrors(['plan' => Copy::text('messages.plan-changes.no-server')]);
        $this->assertDatabaseCount('service_plan_changes', 0);
        Http::assertNotSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/stop'));
    }

    /**
     * Moving a site to another location of the same plan always migrates it to that location's pool.
     *
     * @return void
     */
    public function test_changing_location_migrates_to_the_pool_serving_it(): void
    {
        $order = $this->planSite();
        $london = $this->placementPool();
        $newYork = Location::create(['name' => 'New York']);
        $pool = WorkerPool::create(['name' => 'Rock shared New York', 'mode' => 'shared', 'provider_size_id' => $london->provider_size_id,
            'location_id' => $newYork->id, 'minimum_spare_workers' => 0, 'maximum_workers' => 10]);
        $this->launch->update(['location_ids' => [$london->location_id, $newYork->id]]);
        $changes = app(CustomerPlanChanges::class);

        $preview = $changes->preview($order->fresh(), $this->launch->fresh(), $newYork->id);
        $this->assertSame(['migration', null], [$preview['method'], $preview['blocker']]);
        $this->assertSame([$pool->id, $newYork->id], [$preview['terms']['worker_pool']['id'], $preview['terms']['location']['id']]);
        $this->assertSame(Copy::text('messages.plan-changes.current-plan'),
            $changes->preview($order->fresh(), $this->launch->fresh(), $london->location_id)['blocker']);
        $this->get(route('customer.billing.plan', [$this->organization->id, $order->id]))->assertOk()
            ->assertSee('New York')->assertSee('Moves to a new server.');
        $this->post(route('customer.billing.plan.store', [$this->organization->id, $order->id]),
            ['plan' => $this->launch->id, 'location' => $newYork->id, 'confirm' => '1'])
            ->assertSessionHasErrors(['plan' => Copy::text('messages.plan-changes.no-server')]);
        $this->assertDatabaseCount('service_plan_changes', 0);
    }

    /**
     * Create a running production site on the Launch plan.
     *
     * @param  string  $payment  Subscription payment method.
     * @param  string|null  $stripeId  Stripe subscription.
     * @return PortalSiteRequest
     */
    private function planSite(string $payment = 'subscription', ?string $stripeId = 'sub_123'): PortalSiteRequest
    {
        $basic = EnvironmentSizes::find('production', 'basic');
        $allocation = EnvironmentSizes::allocation($basic, 'production');
        $site = $this->organization->sites()->create(['application' => 'meros', 'title' => 'Example', 'slug' => 'example', 'resource_plan' => ['production' => $allocation]]);
        $order = PortalSiteRequest::create(['application' => 'meros', 'organization_id' => $this->organization->id, 'portal_plan_id' => $this->launch->id,
            'site_id' => $site->id, 'slug' => 'example', 'title' => 'Example', 'admin_user' => 'admin', 'admin_email' => 'admin@example.test',
            'plan_snapshot' => $this->launch->snapshot() + ['period' => 'monthly', 'price' => 1200], 'status' => 'ready']);
        $order->subscription->update(['payment_method' => $payment, 'stripe_subscription_id' => $stripeId, 'billing_status' => 'active']);
        PortalBillingAccount::create(['organization_id' => $this->organization->id, 'stripe_customer_id' => 'cus_123']);
        $site->environments()->create(['name' => 'production', 'worker_site_slug' => 'example', 'worker_claim_confirmed' => true,
            'worker_connection_id' => $this->worker->id, 'status' => 'ready', 'port' => 18082, 'url' => 'https://example.test',
            'resource_allocation' => $allocation, 'size_snapshot' => ['id' => $basic['id'], 'name' => $basic['name'], 'allocation' => $allocation]]);

        return $order->fresh();
    }

    /**
     * Fake a worker that stops, resizes and starts one environment.
     *
     * @param  array<string, mixed>  $limits  Current limits, updated by resize.
     * @param  string  $status  Current status, updated by lifecycle calls.
     * @return void
     */
    private function fakeWorker(array &$limits, string &$status): void
    {
        $site = function () use (&$status, &$limits) {
            return ['application' => 'meros', 'slug' => 'example', 'title' => 'Example', 'port' => 18082, 'url' => 'https://example.test',
                'status' => $status, 'error' => null, 'environment' => 'production', 'resources' => $limits,
                'resource_overhead' => ['cpu_millis' => 0, 'memory_mb' => 0],
                'reserved_resources' => ['cpu_millis' => 0, 'memory_mb' => 0, 'disk_mb' => 0]];
        };
        Http::fake([
            'worker.example/v1/worker' => Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'resources' => $this->workerCapacity()]),
            'worker.example/v1/sites/example/stop' => function () use (&$status, $site) {
                $status = 'stopped';

                return Http::response($site());
            },
            'worker.example/v1/sites/example/start' => function () use (&$status, $site) {
                $status = 'ready';

                return Http::response($site());
            },
            'worker.example/v1/sites/example/resources' => function (ClientRequest $request) use (&$limits, $site) {
                $limits = $request->data();

                return Http::response($site());
            },
            'worker.example/v1/sites/example' => fn () => Http::response($site()),
        ]);
    }
}
