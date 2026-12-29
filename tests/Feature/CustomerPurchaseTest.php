<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use LogicException;
use MM\Aeris\CustomerPortal\Models\PortalBillingAccount;
use MM\Aeris\CustomerPortal\Models\PortalBillingInvoice;
use MM\Aeris\CustomerPortal\Models\PortalMembership;
use MM\Aeris\CustomerPortal\Models\PortalPlan;
use MM\Aeris\CustomerPortal\Models\PortalPurchase;
use MM\Aeris\CustomerPortal\Models\PortalSiteRequest;
use MM\Aeris\CustomerPortal\Models\PortalUser;
use MM\Aeris\CustomerPortal\Models\ServiceOffer;
use MM\Aeris\CustomerPortal\Services\CustomerBillingGate;
use MM\Aeris\CustomerPortal\Services\CustomerBillingLifecycle;
use MM\Aeris\CustomerPortal\Services\CustomerCheckout;
use MM\Aeris\CustomerPortal\Services\CustomerFulfillment;
use MM\Aeris\CustomerPortal\Services\CustomerSiteLifecycle;
use MM\Aeris\Features\Models\FeatureConfiguration;
use MM\Aeris\Integrations\Cloudflare\Exceptions\CloudflareOperationException;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareR2Storage;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareRouting;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareWorkerCompatibility;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareWorkerSetup;
use MM\Aeris\Integrations\Models\Integration;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Services\EnvironmentSizes;
use MM\Aeris\Sites\Services\OrganizationSiteProvisioner;
use MM\Aeris\Sites\Services\ResourcePlans;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Jobs\ReplenishWorkerPool;
use MM\Aeris\Workers\Models\Location;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Models\WorkerPool;
use MM\Aeris\Workers\Services\AerisWorker;
use Mockery;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class CustomerPurchaseTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Disabled customer hosting cannot be ordered even with a forged plan identifier.
     *
     * @return void
     */
    public function test_checkout_rejects_disabled_customer_hosting_before_reserving_resources(): void
    {
        [$organization, $plan] = $this->setupPurchase();
        FeatureConfiguration::where('feature', 'service:web-hosting')->firstOrFail()
            ->update(['settings' => ['application_meros' => false]]);
        Http::fake();
        $this->post("/customer/organizations/{$organization->id}/checkout", $this->input($plan))
            ->assertSessionHasErrors('plan');
        $this->assertDatabaseCount('portal_purchases', 0);
        Http::assertNothingSent();
    }

    /**
     * Refuse nested fulfillment before acquiring the settings lock out of order.
     *
     * @return void
     */
    public function test_purchase_fulfillment_rejects_an_unprotected_enclosing_transaction(): void
    {
        [$organization, $plan] = $this->setupPurchase();
        $this->reserveSiteSlot($organization, $plan);
        $purchase = PortalPurchase::firstOrFail();
        $purchase->update(['state' => 'paid']);

        DB::transaction(function () use ($purchase): void {
            PortalPurchase::lockForUpdate()->findOrFail($purchase->id);
            try {
                app(CustomerFulfillment::class)->advance($purchase->id);
                $this->fail('Nested fulfillment must be rejected.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('backup_location', $exception->errors());
            }
            $this->assertSame('paid', $purchase->fresh()->state);
        });

        $this->assertSame('paid', $purchase->fresh()->state);
        app(CustomerFulfillment::class)->advance($purchase->id);
        $this->assertSame('refund_required', $purchase->fresh()->state);
    }

    /**
     * Acquire the settings lock before reading or locking a purchase lease.
     *
     * @return void
     */
    public function test_purchase_fulfillment_acquires_settings_lock_before_the_purchase_row(): void
    {
        [$organization, $plan] = $this->setupPurchase();
        $this->reserveSiteSlot($organization, $plan);
        $purchase = PortalPurchase::firstOrFail();
        $purchase->update(['state' => 'paid']);
        $checked = false;
        DB::listen(function ($query) use (&$checked): void {
            if (! $checked && str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'portal_purchases')) {
                $checked = true;
                $other = Cache::lock('cloudflare-integration-settings', 10);
                $acquired = $other->get();
                if ($acquired) {
                    $other->release();
                }
                $this->assertFalse($acquired);
            }
        });

        app(CustomerFulfillment::class)->advance($purchase->id);
        $this->assertTrue($checked);
        $other = Cache::lock('cloudflare-integration-settings', 10);
        $this->assertTrue($other->get());
        $other->release();
    }

    /**
     * A stored organization limit must not block a checkout.
     *
     * @return void
     */
    public function test_stored_site_limit_does_not_block_checkout(): void
    {
        [$org, $plan] = $this->setupPurchase();
        $org->update(['site_limit' => 0]);
        $site = $org->sites()->create(['application' => 'meros', 'slug' => 'existing', 'title' => 'Existing']);
        $this->reserveSiteSlot($org, $plan, $site->id);
        $this->fakeFailedCheckout(false);

        $this->post("/customer/organizations/{$org->id}/checkout", $this->input($plan))
            ->assertSessionHasErrors('checkout')->assertSessionDoesntHaveErrors('site');

        $this->assertDatabaseCount('portal_purchases', 2);
        $this->assertSame('checkout_uncertain', PortalPurchase::latest('id')->firstOrFail()->state);
    }

    /**
     * Operator provisioning must not reuse a slug promised to a checkout.
     *
     * @return void
     */
    public function test_operator_provisioning_preserves_reserved_customer_slug(): void
    {
        [$org, $plan] = $this->setupPurchase();
        $org->update(['site_limit' => 0]);
        $worker = WorkerConnection::firstOrFail();
        $org->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        $this->reserveSiteSlot($org, $plan);
        $size = $plan->snapshot()['environments']['production'];
        Http::fake();

        try {
            app(OrganizationSiteProvisioner::class)->create($org, [
                'slug' => 'existing', 'application' => 'meros', 'title' => 'Operator site', 'environment' => 'production',
                'worker_connection_id' => $worker->id, 'admin_user' => 'admin',
                'admin_email' => 'admin@example.test', 'password' => 'example-password',
            ], ['production' => $size['allocation']], $size);
            $this->fail('Provisioning must preserve the reserved slug.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('site', $exception->errors());
        }

        Http::assertNothingSent();
        $this->assertDatabaseCount('sites', 0);
    }

    use UsesPortalAuthentication;

    /**
     * Expired paid reservations wait safely, then request explicit recovery on setup.
     *
     * @return void
     */
    public function test_delayed_administrator_setup_requires_recovery_without_using_expired_capacity(): void
    {
        [$organization, $plan] = $this->setupPurchase();
        $this->reserveSiteSlot($organization, $plan);
        $purchase = PortalPurchase::firstOrFail();
        $purchase->update(['state' => 'awaiting_setup', 'payment_confirmed_at' => now()->subHours(2),
            'stripe_subscription_id' => 'sub_123', 'hold_expires_at' => now()->subHour(),
            'worker_connection_id' => WorkerConnection::firstOrFail()->id]);
        $purchase->siteRequest->subscription->update(['billing_status' => 'active', 'stripe_subscription_id' => 'sub_123']);
        Http::fake(['*' => Http::response(null, 204)]);

        app(CustomerFulfillment::class)->runPending();
        $this->assertSame('awaiting_setup', $purchase->fresh()->state);
        Http::assertNothingSent();
        $this->post(route('customer.checkout.setup.store', [$organization->id, $purchase->id]), $this->credentials())
            ->assertRedirect(route('customer.billing.show', $organization->id));
        $this->assertSame('refund_required', $purchase->fresh()->state);
        $this->assertNull($purchase->fresh()->admin_password);
        $this->assertNull($purchase->fresh()->setup_completed_at);
        $this->assertDatabaseCount('sites', 0);
        Http::assertSentCount(1);
        Http::assertSent(fn (ClientRequest $request) => $request->method() === 'DELETE'
            && str_contains($request->url(), '/resource-holds/'));
    }

    /**
     * Only the current organization owner may view or submit administrator setup.
     *
     * @return void
     */
    public function test_administrator_setup_rechecks_owner_payment_and_validation_without_flashing_passwords(): void
    {
        [$organization, $plan] = $this->setupPurchase();
        $this->reserveSiteSlot($organization, $plan);
        $purchase = PortalPurchase::firstOrFail();
        $purchase->update(['state' => 'awaiting_setup', 'payment_confirmed_at' => now(),
            'stripe_subscription_id' => 'sub_123', 'hold_expires_at' => now()->addHour()]);
        $setup = route('customer.checkout.setup', [$organization->id, $purchase->id]);
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $owner = auth('customer')->user();
        PortalMembership::create(['organization_id' => $other->id, 'portal_user_id' => $owner->id, 'role' => 'owner']);
        $otherSetup = route('customer.checkout.setup', [$other->id, $purchase->id]);
        $this->get($otherSetup)->assertNotFound();
        $this->post($otherSetup, $this->credentials())->assertNotFound();
        $this->post($setup, array_replace($this->credentials(), ['password_confirmation' => 'mismatch']))
            ->assertSessionHasErrors('password')->assertSessionMissing('_old_input.password')
            ->assertSessionMissing('_old_input.password_confirmation');
        $this->assertNull($purchase->fresh()->admin_password);
        $purchase->siteRequest->subscription->update(['billing_status' => 'cancelled']);
        $this->post($setup, $this->credentials())->assertStatus(409);
        $purchase->siteRequest->subscription->update(['billing_status' => 'active', 'cancellation_effective_at' => now()->subSecond()]);
        $this->post($setup, $this->credentials())->assertStatus(409);
        $purchase->siteRequest->subscription->update(['cancellation_effective_at' => null]);
        $purchase->update(['payment_confirmed_at' => null]);
        $this->get($setup)->assertStatus(409);
        $this->post($setup, $this->credentials())->assertStatus(409);
        $reader = PortalUser::create(['name' => 'Reader', 'email' => 'setup-reader@example.test', 'password' => 'customer-password']);
        $reader->forceFill(['email_verified_at' => now()])->saveOrFail();
        PortalMembership::create(['organization_id' => $organization->id, 'portal_user_id' => $reader->id, 'role' => 'reader']);
        $this->actingAs($reader, 'customer')->withSession(['customer_password_version' => hash_hmac('sha256', $reader->password, config('app.key'))]);
        $this->get($setup)->assertForbidden();
        $this->post($setup, $this->credentials())->assertForbidden();
    }

    /**
     * Already in-flight orders retain encrypted credentials and their legacy paid transition.
     *
     * @return void
     */
    public function test_signed_payment_preserves_legacy_orders_with_administrator_credentials(): void
    {
        [$organization, $plan] = $this->setupPurchase();
        $this->reserveSiteSlot($organization, $plan);
        $purchase = PortalPurchase::firstOrFail();
        $purchase->update(['state' => 'checkout', 'stripe_customer_id' => 'cus_123', 'admin_password' => 'example-password',
            'hold_expires_at' => now()->addHour()]);
        $purchase->siteRequest->update(['plan_snapshot' => $plan->snapshot() + ['price' => 1200, 'period' => 'monthly']]);
        $this->assertStringNotContainsString('example-password', DB::table('portal_purchases')->value('admin_password'));
        $fulfillment = Mockery::mock(CustomerFulfillment::class);
        $fulfillment->shouldReceive('advance')->once()->with($purchase->id);
        $this->app->instance(CustomerFulfillment::class, $fulfillment);

        $this->webhook($this->event($purchase))->assertOk();
        $this->assertSame('paid', $purchase->fresh()->state);
        $this->assertNotNull($purchase->fresh()->payment_confirmed_at);
        $this->assertSame('example-password', $purchase->fresh()->admin_password);
    }

    /**
     * A paid order for an application without an administrator skips setup and provisions straight away.
     *
     * @return void
     */
    public function test_signed_payment_skips_setup_for_applications_without_an_administrator(): void
    {
        [$organization, $plan] = $this->setupPurchase();
        $this->registerTestApplication('laravel');
        $this->reserveSiteSlot($organization, $plan);
        $purchase = PortalPurchase::firstOrFail();
        $purchase->update(['state' => 'checkout', 'stripe_customer_id' => 'cus_123', 'hold_expires_at' => now()->addHour()]);
        $purchase->siteRequest->update(['application' => 'laravel', 'admin_user' => null, 'admin_email' => null,
            'plan_snapshot' => $plan->snapshot() + ['price' => 1200, 'period' => 'monthly']]);
        $fulfillment = Mockery::mock(CustomerFulfillment::class);
        $fulfillment->shouldReceive('advance')->once()->with($purchase->id);
        $this->app->instance(CustomerFulfillment::class, $fulfillment);

        $this->webhook($this->event($purchase))->assertOk();
        $this->assertSame('paid', $purchase->fresh()->state);
        $this->assertNotNull($purchase->fresh()->setup_completed_at);
        $this->assertNull($purchase->fresh()->admin_password);
    }

    /**
     * An unpaid completion cannot unlock setup; a later signed paid event can.
     *
     * @return void
     */
    public function test_administrator_setup_waits_for_confirmed_asynchronous_payment(): void
    {
        [$organization, $plan] = $this->setupPurchase();
        $this->reserveSiteSlot($organization, $plan);
        $size = DB::table('provider_sizes')->insertGetId(['provider' => 'Katapult', 'name' => 'Rock 8',
            'memory_gb' => 8, 'cpu_cores' => 4, 'storage_gb' => 125, 'usage' => 'shared']);
        $pool = WorkerPool::create(['name' => 'Automatic', 'mode' => 'shared', 'provider_size_id' => $size, 'location_id' => Location::firstOrFail()->id]);
        $this->enableAutomaticPool($pool);
        Bus::fake([ReplenishWorkerPool::class]);
        $purchase = PortalPurchase::firstOrFail();
        $purchase->update(['stripe_customer_id' => 'cus_123', 'hold_expires_at' => now()->addHour()]);
        $purchase->siteRequest->update(['plan_snapshot' => array_replace($plan->snapshot(), [
            'price' => 1200, 'period' => 'monthly', 'worker_pool' => ['id' => $pool->id],
        ])]);
        $event = $this->event($purchase);
        $event['data']['object']['payment_status'] = 'unpaid';
        Http::fake();

        $this->webhook($event)->assertOk();
        $this->assertSame('checkout', $purchase->fresh()->state);
        Bus::assertNotDispatched(ReplenishWorkerPool::class);
        $this->assertNull(DB::table('instance_currency')->where('id', 1)->value('locked_at'));
        $this->get(route('customer.checkout.setup', [$organization->id, $purchase->id]))->assertStatus(409);
        $event['id'] = 'evt_async';
        $event['type'] = 'checkout.session.async_payment_succeeded';
        $event['data']['object']['payment_status'] = 'paid';
        $this->webhook($event)->assertOk();
        $this->webhook($event)->assertOk();
        Bus::assertDispatched(ReplenishWorkerPool::class, fn (ReplenishWorkerPool $job): bool => $job->poolId === $pool->id);
        Bus::assertDispatchedTimes(ReplenishWorkerPool::class, 1);
        $this->assertSame('awaiting_setup', $purchase->fresh()->state);
        $this->assertNotNull($purchase->fresh()->payment_confirmed_at);
        $this->assertNotNull(DB::table('instance_currency')->where('id', 1)->value('locked_at'));
        Http::assertNothingSent();
        $this->assertDatabaseCount('sites', 0);
    }

    /**
     * A queued legacy order must not start provisioning against an expired hold.
     *
     * @return void
     */
    public function test_paid_provisioning_rechecks_capacity_expiry_before_using_stored_credentials(): void
    {
        [$organization, $plan] = $this->setupPurchase();
        $this->reserveSiteSlot($organization, $plan);
        $purchase = PortalPurchase::firstOrFail();
        $purchase->update(['state' => 'paid', 'admin_password' => 'example-password', 'hold_expires_at' => now()]);
        Http::fake();

        app(CustomerFulfillment::class)->runPending();
        $this->assertSame('refund_required', $purchase->fresh()->state);
        $this->assertNull($purchase->fresh()->admin_password);
        $this->assertDatabaseCount('sites', 0);
        Http::assertNothingSent();
    }

    /**
     * Unrelated signed Checkout events must not cause retries for another app.
     *
     * @return void
     */
    public function test_signed_unowned_checkout_events_are_acknowledged(): void
    {
        $this->setupPurchase();
        $event = $this->event(new PortalPurchase(['reference' => str_repeat('c', 32)]));
        $this->webhook($event)->assertOk();
        $event['id'] = 'evt_456';
        $event['data']['object']['client_reference_id'] = null;
        $event['data']['object']['mode'] = 'payment';
        $event['livemode'] = true;
        $this->webhook($event)->assertOk();
        $this->assertDatabaseCount('portal_stripe_events', 0);
    }

    /**
     * Unexpected processing failures return retryable errors without leaking details.
     *
     * @return void
     */
    public function test_unexpected_webhook_failure_is_logged_and_returns_500(): void
    {
        $this->setupPurchase();
        $event = $this->event(new PortalPurchase(['reference' => str_repeat('c', 32)]));
        $database = DB::getFacadeRoot();
        DB::shouldReceive('transaction')->once()->andThrow(new LogicException('sensitive payload'));
        Log::shouldReceive('error')->once()->with('Customer portal operation failed', [
            'operation' => 'webhook.transaction', 'exception' => LogicException::class,
        ]);
        try {
            $this->webhook($event)->assertStatus(500)->assertDontSee('sensitive payload');
        } finally {
            DB::swap($database);
        }
    }

    /**
     * Recovery details remain visible alongside retained-site and refund guidance.
     *
     * @return void
     */
    public function test_operator_can_inspect_payment_recovery_details(): void
    {
        [$organization, $plan] = $this->setupPurchase();
        $site = $organization->sites()->create(['application' => 'meros', 'title' => 'Existing', 'slug' => 'existing']);
        $this->reserveSiteSlot($organization, $plan, $site->id);
        $purchase = PortalPurchase::firstOrFail();
        $purchase->update(['state' => 'refund_required', 'stripe_customer_id' => 'cus_123',
            'hold_release_pending' => true, 'notification_status' => 'failed', 'recovery_note' => 'Review the payment.']);
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);

        $this->get(route('billing-recovery.show', $purchase->id))->assertOk()
            ->assertSee('<a href="'.route('customer-orders.show', $purchase->id).'">'.$purchase->siteRequest->title.'</a>', false)
            ->assertSee('<th scope="row">Stripe customer</th><td>cus_123</td>', false)
            ->assertSee('<th scope="row">Stripe checkout</th><td>Not confirmed</td>', false)
            ->assertSee('<th scope="row">Capacity release</th><td>Pending retry</td>', false)
            ->assertSee('<th scope="row">Operator notification</th><td>failed</td>', false)
            ->assertSee('Review the payment.')
            ->assertSee('This payment arrived after the worker reservation was released')
            ->assertSee(route('organizations.sites.show', [$organization->id, $site->id]));

        PortalSetting::current()->forceFill(['customer_portals_enabled' => false])->saveOrFail();
        $this->get(route('billing-recovery.show', $purchase->id))->assertOk()
            ->assertSee('<nav class="breadcrumb" aria-label="Breadcrumb"><a href="'.route('organizations.show', $organization->id).'">'.$organization->name.'</a>', false)
            ->assertDontSee(route('customer-orders.show', $purchase->id));
    }

    /**
     * Signed payment waits for owner setup, even with the UI disabled, then fulfills once.
     *
     * @return void
     */
    public function test_signed_paid_checkout_fulfills_once_when_customer_ui_is_disabled(): void
    {
        [$org, $plan] = $this->setupPurchase();
        $storage = Mockery::mock(CloudflareR2Storage::class)->makePartial();
        $storage->shouldReceive('owns')->andReturnUsing(fn (string $handle): bool => str_starts_with($handle, 'aeris-r2:'));
        PortalSetting::current()->forceFill(['default_backup_location' => 'aeris-r2:operator'])->saveOrFail();
        $storage->shouldReceive('verifiedLocations')->andReturn(['aeris-r2:operator' => 'Private bucket']);
        $this->app->instance(CloudflareR2Storage::class, $storage);
        Integration::updateOrCreate(['provider' => 'cloudflare'], ['enabled' => true, 'settings' => [
            'connected' => true, 'domains_enabled' => true, 'zone_name' => 'example.test', 'storage_enabled' => true,
        ]]);
        $held = null;
        $creates = 0;
        Http::fake(function (ClientRequest $request) use (&$held, &$creates) {
            $url = $request->url();
            if (str_ends_with($url, '/v1/worker')) {
                return Http::response(['service' => 'aeris-worker', 'api_version' => '1',
                    'resources' => $this->poolWorkerCapacity() + ['resource_holds_supported' => true]]);
            }
            if (str_ends_with($url, '/v1/resource-holds') && $request->method() === 'POST') {
                $held = ['id' => $request['id'], 'root_slug' => $request['root_slug'], 'environments' => $request['environments'],
                    'expires_at' => now()->addHour()->toIso8601String()];

                return Http::response($held, 201);
            }
            if (str_contains($url, '/v1/resource-holds/') && $request->method() === 'GET') {
                return Http::response($held);
            }
            if (str_contains($url, '/v1/resource-holds/') && $request->method() === 'DELETE') {
                return Http::response(null, 204);
            }
            if (str_ends_with($url, '/v1/customers')) {
                return Http::response(['id' => 'cus_123']);
            }
            if (str_ends_with($url, '/v1/checkout/sessions')) {
                $this->assertStringNotContainsString('example-password', $request->body());
                $this->assertSame('Production: Basic', $request['line_items'][0]['price_data']['product_data']['description']);

                return Http::response($this->checkoutResponse($request));
            }
            if (str_ends_with($url, '/v1/sites') && $request->method() === 'POST') {
                $creates++;
                $this->assertSame('example-password', $request['admin_password']);
                $this->assertStringNotContainsString('example-password', DB::table('portal_purchases')->value('admin_password'));
                $this->assertSame($held['id'], $request['resource_hold_id']);

                return Http::response(['application' => 'meros', 'slug' => 'example', 'title' => 'Example', 'port' => 45678, 'url' => $request['public_url'],
                    'status' => 'provisioning', 'environment' => 'production', 'resources' => $request['resources']], 202);
            }
            if (str_ends_with($url, '/v1/sites/example')) {
                return Http::response(['application' => 'meros', 'slug' => 'example', 'title' => 'Example', 'port' => 45678, 'url' => 'https://example-production.example.test',
                    'status' => 'ready', 'environment' => 'production', 'resources' => $held['environments']['production']['resources']]);
            }
            if (str_ends_with($url, '/v1/worker/runtime-default')) {
                return Http::response(['release' => $this->workerRuntimeCandidate()]);
            }
            $this->fail('Unexpected HTTP request: '.$url);
        });
        $this->post("/customer/organizations/{$org->id}/checkout", $this->input($plan) + ['backup_location' => 'aeris'])->assertRedirect('https://checkout.stripe.com/c/pay/cs_test_123');
        $purchase = PortalPurchase::firstOrFail();
        $this->assertSame('checkout', $purchase->state);
        $this->assertNull(DB::table('portal_purchases')->value('admin_password'));
        $this->assertNull($purchase->siteRequest->admin_user);
        $this->assertNull($purchase->siteRequest->admin_email);
        $setup = route('customer.checkout.setup', [$org->id, $purchase->id]);
        $this->get($setup.'?checkout=returned')->assertStatus(409);
        $this->post($setup, $this->credentials())->assertStatus(409);
        $event = $this->event($purchase);
        $this->webhook($event, 'bad')->assertStatus(400);
        $this->assertSame(0, $creates);
        $incorrect = $event;
        $incorrect['data']['object']['amount_total'] = 1;
        $this->webhook($incorrect)->assertStatus(400);
        $this->assertSame(0, $creates);
        $incorrect = $event;
        $incorrect['data']['object']['client_reference_id'] = 'another-app';
        $this->webhook($incorrect)->assertStatus(400);
        $incorrect = $event;
        $incorrect['data']['object']['customer'] = 'cus_other';
        $this->webhook($incorrect)->assertStatus(400);
        $incorrect = $event;
        $incorrect['livemode'] = true;
        $this->webhook($incorrect)->assertStatus(400);
        $setting = PortalSetting::current();
        $setting->customer_portals_enabled = false;
        $setting->saveOrFail();
        $org->update(['site_limit' => 0]);
        $this->webhook($event)->assertOk();
        $this->webhook($event)->assertOk();
        $this->assertSame('awaiting_setup', $purchase->fresh()->state);
        $this->assertSame(0, $creates);
        app(CustomerFulfillment::class)->runPending();
        $this->assertSame('awaiting_setup', $purchase->fresh()->state);
        $this->assertSame(0, $creates);
        $setting->customer_portals_enabled = true;
        $setting->saveOrFail();
        $this->get($setup)->assertOk()->assertSee('name="password"', false);
        $this->post($setup, $this->credentials())->assertRedirect(route('customer.billing.show', $org->id));
        $this->post($setup, $this->credentials())->assertStatus(409);
        $purchase->refresh();
        $this->assertSame('ready', $purchase->state);
        $this->assertSame('sub_123', $purchase->stripe_subscription_id);
        $this->assertNull($purchase->admin_password);
        $this->assertNotNull($purchase->setup_completed_at);
        $this->assertSame(1, $creates);
        $this->assertSame('production', $purchase->siteRequest->site_id ? $purchase->siteRequest->organization->sites()->first()->rootEnvironment->name : null);
        $this->assertSame('basic', $purchase->siteRequest->organization->sites()->firstOrFail()->rootEnvironment->size_snapshot['id']);
        $this->assertSame('aeris-r2:operator', $purchase->siteRequest->organization->sites()->firstOrFail()->backup_location);
        $this->assertDatabaseCount('portal_stripe_events', 1);
    }

    /**
     * Legacy checkout retries preserve their original Stripe request parameters.
     *
     * @return void
     */
    public function test_legacy_checkout_retry_omits_the_new_description(): void
    {
        [$org, $plan] = $this->setupPurchase();
        $held = null;
        $descriptions = [];
        Http::fake(function (ClientRequest $request) use (&$held, &$descriptions) {
            $url = $request->url();
            if (str_ends_with($url, '/v1/worker')) {
                return Http::response(['service' => 'aeris-worker', 'api_version' => '1',
                    'resources' => $this->poolWorkerCapacity() + ['resource_holds_supported' => true]]);
            }
            if (str_ends_with($url, '/v1/resource-holds')) {
                $held = ['id' => $request['id'], 'root_slug' => $request['root_slug'], 'environments' => $request['environments'],
                    'expires_at' => now()->addHour()->toIso8601String()];

                return Http::response($held, 201);
            }
            if (str_ends_with($url, '/v1/customers')) {
                return Http::response(['id' => 'cus_123']);
            }
            if (str_ends_with($url, '/v1/checkout/sessions')) {
                $descriptions[] = $request['line_items'][0]['price_data']['product_data']['description'] ?? null;

                return Http::response($this->checkoutResponse($request));
            }
            if (str_ends_with($url, '/v1/worker/runtime-default')) {
                return Http::response(['release' => $this->workerRuntimeCandidate()]);
            }
            $this->fail('Unexpected HTTP request: '.$url);
        });
        $this->post("/customer/organizations/{$org->id}/checkout", $this->input($plan))->assertRedirect();
        $purchase = PortalPurchase::firstOrFail();
        $purchase->update(['checkout_description' => null, 'state' => 'checkout_uncertain']);
        app(CustomerCheckout::class)->openSession($purchase->fresh());
        $this->assertSame(['Production: Basic', null], $descriptions);
    }

    /**
     * A paid worker failure is not presented as success and retains refund guidance.
     *
     * @return void
     */
    public function test_paid_worker_failure_requires_recovery_or_refund(): void
    {
        [$org, $plan] = $this->setupPurchase();
        $held = null;
        Http::fake(function (ClientRequest $request) use (&$held) {
            $url = $request->url();
            if (str_ends_with($url, '/v1/worker')) {
                return Http::response(['service' => 'aeris-worker', 'api_version' => '1',
                    'resources' => $this->poolWorkerCapacity() + ['resource_holds_supported' => true]]);
            }
            if (str_ends_with($url, '/v1/resource-holds')) {
                $held = ['id' => $request['id'], 'root_slug' => $request['root_slug'], 'environments' => $request['environments'],
                    'expires_at' => now()->addHour()->toIso8601String()];

                return Http::response($held, 201);
            }
            if (str_contains($url, '/v1/resource-holds/') && $request->method() === 'GET') {
                return Http::response($held);
            }
            if (str_contains($url, '/v1/resource-holds/') && $request->method() === 'DELETE') {
                return Http::response(null, 204);
            }
            if (str_ends_with($url, '/v1/customers')) {
                return Http::response(['id' => 'cus_123']);
            }
            if (str_ends_with($url, '/v1/checkout/sessions')) {
                return Http::response($this->checkoutResponse($request));
            }

            return Http::response([], 500);
        });
        $this->post("/customer/organizations/{$org->id}/checkout", $this->input($plan))->assertRedirect();
        $purchase = PortalPurchase::firstOrFail();
        $this->webhook($this->event($purchase))->assertOk();
        $this->post(route('customer.checkout.setup.store', [$org->id, $purchase->id]), $this->credentials())->assertRedirect();
        $purchase->refresh();
        $this->assertSame('refund_required', $purchase->state);
        $this->assertSame('recovery_required', $purchase->siteRequest->status);
        $this->assertStringContainsString('refund', $purchase->recovery_note);
        $this->assertNull($purchase->admin_password);
    }

    /**
     * Child environments consume their exact held slugs on the root's worker.
     *
     * @return void
     */
    public function test_paid_checkout_provisions_production_and_retains_optional_environment_entitlements(): void
    {
        [$org, $plan] = $this->setupPurchase();
        [$default, $other] = $this->configureHostingZones();
        $plan->update(['environments' => ['development' => 'basic', 'production' => 'basic']]);
        $held = null;
        $sites = [];
        Http::fake(function (ClientRequest $request) use (&$held, &$sites) {
            $url = $request->url();
            if (str_ends_with($url, '/v1/worker')) {
                return Http::response(['service' => 'aeris-worker', 'api_version' => '1',
                    'resources' => $this->poolWorkerCapacity() + ['resource_holds_supported' => true, 'hosting_size_policy_supported' => true]]);
            }
            if (str_ends_with($url, '/v1/resource-holds') && $request->method() === 'POST') {
                $held = ['id' => $request['id'], 'root_slug' => $request['root_slug'], 'environments' => $request['environments'],
                    'expires_at' => now()->addHour()->toIso8601String()];

                return Http::response($held, 201);
            }
            if (str_contains($url, '/v1/resource-holds/')) {
                return $request->method() === 'DELETE' ? Http::response(null, 204) : Http::response($held);
            }
            if (str_ends_with($url, '/v1/customers')) {
                return Http::response(['id' => 'cus_123']);
            }
            if (str_ends_with($url, '/v1/checkout/sessions')) {
                return Http::response($this->checkoutResponse($request));
            }
            if (str_ends_with($url, '/v1/sites') && $request->method() === 'POST') {
                $name = $request['environment'];
                $this->assertSame($held['environments'][$name]['slug'], $request['slug']);
                $this->assertSame($held['id'], $request['resource_hold_id']);
                $this->assertEquals($held['environments'][$name]['resources'], $request['resources']);
                $this->assertSame('basic', $held['environments'][$name]['size_id']);
                $this->assertSame('basic', $request['size_id']);
                $site = ['application' => 'meros', 'slug' => $request['slug'], 'title' => 'Example', 'port' => 45678 + count($sites),
                    'status' => 'ready', 'environment' => $name, 'size_id' => $request['size_id'], 'resources' => $request['resources']];
                $site['url'] = $request['public_url'];
                if ($name !== 'production') {
                    $this->assertSame('example', $request['source_site_slug']);
                    $site['source_site_slug'] = $request['source_site_slug'];
                }
                $sites[$site['slug']] = $site;

                return Http::response($site, 202);
            }
            if (str_contains($url, '/v1/sites/')) {
                return Http::response($sites[basename($url)] ?? [], isset($sites[basename($url)]) ? 200 : 404);
            }
            if (str_ends_with($url, '/v1/worker/runtime-default')) {
                return Http::response(['release' => $this->workerRuntimeCandidate()]);
            }
            $this->fail('Unexpected HTTP request: '.$url);
        });
        $this->post("/customer/organizations/{$org->id}/checkout", $this->input($plan) + ['cloudflare_zone_id' => $other])->assertRedirect();
        $purchase = PortalPurchase::firstOrFail();
        $this->assertSame($default, $purchase->siteRequest->plan_snapshot['cloudflare_zone_id']);
        $this->webhook($this->event($purchase))->assertOk();
        $this->post(route('customer.checkout.setup.store', [$org->id, $purchase->id]), $this->credentials())->assertRedirect();
        $this->assertSame('ready', $purchase->fresh()->state);
        $this->assertCount(1, $sites);
        $this->assertSame(['development', 'production'], array_keys($held['environments']));
        $this->assertSame(['production'], array_keys($purchase->fresh()->hold_environments));
        $siteRequest = $purchase->siteRequest()->firstOrFail();
        $this->assertSame(['development', 'production'], array_keys($siteRequest->plan_snapshot['environments']));
        $site = $siteRequest->site;
        $this->assertSame($default, $site->cloudflare_zone_id);
        $this->assertTrue($site->allowsEnvironment('development'));
        $this->assertFalse($site->environments()->where('name', 'development')->exists());
        $this->assertSame('basic', $site->environments()->where('name', 'production')->firstOrFail()->size_snapshot['id']);
        $this->assertSame(1, $org->workerAssignments()->count());
    }

    /**
     * Invoice orders hold capacity, skip Stripe Checkout, provision after setup and then start invoicing.
     *
     * @return void
     */
    public function test_invoice_order_provisions_without_checkout_and_starts_invoicing_when_ready(): void
    {
        [$org, $plan] = $this->setupPurchase();
        $this->post("/customer/organizations/{$org->id}/checkout", $this->input($plan) + ['payment_method' => 'invoice'])
            ->assertSessionHasErrors('payment_method');
        $this->assertDatabaseCount('portal_purchases', 0);
        $this->allowPaymentMethods(['allow_pay_by_subscription' => false, 'allow_pay_by_invoice' => true]);
        $sites = $this->fakeInvoiceOrderWorker();

        $purchase = $this->placeInvoiceOrder($org, $plan);
        $this->assertSame('awaiting_setup', $purchase->state);
        $this->assertNull($purchase->payment_confirmed_at);
        $this->assertTrue($purchase->siteRequest->paysByInvoice());
        $this->get(route('customer.billing.show', $org->id))->assertOk()->assertSee('Pay by invoice')
            ->assertSee(route('customer.checkout.setup', [$org->id, $purchase->id]))
            ->assertSee(route('customer.checkout.cancel', [$org->id, $purchase->id]));
        $this->get(route('customer.checkout.setup', [$org->id, $purchase->id]))->assertOk()
            ->assertSee('Stripe emails the first invoice once the site is ready.');
        $this->post(route('customer.checkout.setup.store', [$org->id, $purchase->id]), $this->credentials())
            ->assertRedirect(route('customer.billing.show', $org->id))->assertSessionHasNoErrors();

        $purchase->refresh();
        $record = $purchase->siteRequest;
        $this->assertSame('ready', $purchase->state);
        $this->assertNull($purchase->admin_password);
        $this->assertCount(1, $sites());
        $this->assertSame('invoice', $record->subscription->payment_method);
        $this->assertSame('setup_pending', $record->subscription->billing_status);
        $this->assertSame(14, $record->subscription->invoice_due_days);
        $this->assertNotNull($record->billing_retry_at);
        Http::assertNotSent(fn (ClientRequest $request) => str_contains($request->url(), '/v1/checkout/sessions'));
    }

    /**
     * Invoice orders for an application without an administrator provision without a setup step.
     *
     * @return void
     */
    public function test_invoice_order_without_an_administrator_provisions_without_setup(): void
    {
        [$org, $plan] = $this->setupPurchase();
        $this->registerTestApplication('laravel');
        $plan->update(['applications' => ['laravel']]);
        FeatureConfiguration::where('feature', 'service:web-hosting')->firstOrFail()->update(['settings' => ['application_laravel' => true]]);
        $this->allowPaymentMethods(['allow_pay_by_subscription' => false, 'allow_pay_by_invoice' => true]);
        $sites = $this->fakeInvoiceOrderWorker();

        $this->post("/customer/organizations/{$org->id}/checkout", $this->input($plan) + ['payment_method' => 'invoice'])
            ->assertRedirect(route('customer.billing.show', $org->id))->assertSessionHasNoErrors();

        $purchase = PortalPurchase::firstOrFail();
        $this->assertSame('ready', $purchase->state);
        $this->assertNull($purchase->siteRequest->admin_user);
        $this->assertSame('laravel', $sites()['example']['application']);
        Http::assertSent(fn (ClientRequest $request) => str_ends_with($request->url(), '/v1/sites')
            && ! array_key_exists('admin_user', $request->data()) && ! array_key_exists('admin_password', $request->data()));
    }

    /**
     * A managed address that Cloudflare cannot publish delays invoicing instead of failing a provisioned order.
     *
     * @return void
     */
    public function test_invoice_order_retries_an_unpublished_address_before_invoicing(): void
    {
        [$org, $plan] = $this->setupPurchase();
        $this->allowPaymentMethods(['allow_pay_by_subscription' => false, 'allow_pay_by_invoice' => true]);
        $sites = $this->fakeInvoiceOrderWorker();
        $routing = Mockery::mock(CloudflareRouting::class);
        $routing->shouldReceive('siteUrl')->andReturn('https://example.example.dev');
        $routing->shouldReceive('ensureWorkerTunnel');
        $published = false;
        $routing->shouldReceive('publishSite')->andReturnUsing(function () use (&$published): void {
            if (! $published) {
                throw new CloudflareOperationException('Cloudflare could not return the resource. HTTP 404; Cloudflare error codes: 1055.');
            }
        });
        $this->app->instance(CloudflareRouting::class, $routing);

        $purchase = $this->placeInvoiceOrder($org, $plan);
        $this->post(route('customer.checkout.setup.store', [$org->id, $purchase->id]), $this->credentials())
            ->assertRedirect(route('customer.billing.show', $org->id))
            ->assertSessionHas('status', Copy::text('pages.customer-portals.order-setup-saved'));

        $purchase->refresh();
        $this->assertCount(1, $sites());
        $this->assertNotSame('refund_required', $purchase->state);
        $this->assertNotSame('ready', $purchase->state);
        $this->assertSame('not_configured', $purchase->siteRequest->subscription->billing_status);
        $site = Site::findOrFail($purchase->siteRequest->site_id);
        $this->get(route('customer.billing.show', $org->id))->assertOk()
            ->assertDontSee('Inspect the worker')->assertDontSee(Copy::text('pages.customer-portals.order-attention-invoice'), false);
        $this->get(route('customer.sites.show', [$org->id, $site->id]))->assertOk()->assertSee('Not started');

        $published = true;
        app(CustomerFulfillment::class)->runPending();
        $purchase->refresh();
        $this->assertSame('ready', $purchase->state);
        $this->assertSame('setup_pending', $purchase->siteRequest->subscription->billing_status);
    }

    /**
     * Operators can resume an invoice order stuck in recovery once its site exists, completing it and starting billing.
     *
     * @return void
     */
    public function test_operator_resumes_a_recovered_invoice_order(): void
    {
        [$org, $plan] = $this->setupPurchase();
        $this->allowPaymentMethods(['allow_pay_by_subscription' => false, 'allow_pay_by_invoice' => true]);
        $this->fakeInvoiceOrderWorker();
        $purchase = $this->placeInvoiceOrder($org, $plan);
        $this->post(route('customer.checkout.setup.store', [$org->id, $purchase->id]), $this->credentials())->assertRedirect();
        $note = 'Provisioning could not be completed. Inspect the worker and recover or cancel this invoice order; no invoice has been issued.';
        $purchase->refresh()->update(['state' => 'refund_required', 'recovery_note' => $note, 'admin_password' => null]);
        $purchase->siteRequest->update(['status' => 'recovery_required', 'review_note' => $note]);
        $purchase->siteRequest->subscription->update(['billing_status' => 'not_configured']);

        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $planLink = '<a href="'.route('customer-plans.edit', $plan->id).'">'.e($plan->name).'</a>';
        $this->get(route('customer-orders.index'))->assertOk()->assertSee(Copy::text('pages.customer-portals.order-needs-attention'))
            ->assertSee($planLink, false);
        $this->get(route('customer-orders.show', $purchase->id))->assertOk()->assertSee(route('customer-orders.resume', $purchase->id))
            ->assertSee($planLink, false);
        $this->post(route('customer-orders.resume', $purchase->id))->assertRedirect()->assertSessionHasNoErrors()
            ->assertSessionHas('status', Copy::text('pages.customer-portals.operator-order-resumed'));

        $purchase->refresh();
        $this->assertSame('ready', $purchase->state);
        $this->assertNull($purchase->recovery_note);
        $this->assertSame('ready', $purchase->siteRequest->status);
        $this->assertNull($purchase->siteRequest->review_note);
        $this->assertSame('setup_pending', $purchase->siteRequest->subscription->billing_status);
        $this->post(route('customer-orders.resume', $purchase->id))->assertStatus(409);
    }

    /**
     * Operators provision Web Hosting on invoice billing, without a complimentary payment option.
     *
     * @return void
     */
    public function test_operator_provisions_web_hosting_on_invoice_billing(): void
    {
        [$org, $plan] = $this->setupPurchase();
        [$default, $chosen] = $this->configureHostingZones();
        $this->allowPaymentMethods(['allow_pay_by_subscription' => false, 'allow_pay_by_invoice' => true]);
        $sites = $this->fakeInvoiceOrderWorker();
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $create = route('customer-services.web-hosting.create');
        $this->get(route('organizations.show', $org))->assertOk()->assertSee($create.'?organization='.$org->id, false)
            ->assertSee('Provision Web Hosting')->assertSee(route('organizations.sites.create', $org->id), false);
        $this->get($create.'?organization='.$org->id)->assertOk()->assertSee(Copy::text('pages.customer-portals.provision.title'))
            ->assertSee('<nav class="breadcrumb" aria-label="Breadcrumb"><a href="'.route('customer-orders.index').'">Orders</a> / <span aria-current="page">'.Copy::text('pages.customer-portals.provision.title').'</span></nav>', false)
            ->assertSeeInOrder(['Web Hosting plan', 'id="period"', '<h2>Site Information</h2>', 'id="title"', 'id="slug"', '<legend class="mb-0"><h2 class="m-0">Billing</h2></legend>', 'WordPress administrator', '<div class="form-actions">'], false)
            ->assertSee('value="'.$default.'" selected', false)->assertSee('Pay by invoice')->assertDontSee('Complimentary')->assertDontSee('Email a checkout link');
        $this->post(route('customer-services.web-hosting.store'), ['organization' => $org->id, 'billing' => 'checkout_link']
            + $this->input($plan))->assertSessionHasErrors('billing');

        $this->post(route('customer-services.web-hosting.store'), ['organization' => $org->id, 'billing' => 'invoice', 'cloudflare_zone_id' => $chosen]
            + $this->input($plan) + $this->credentials())->assertSessionHasNoErrors();
        $invoice = PortalPurchase::firstOrFail();
        $this->assertSame('ready', $invoice->state);
        $this->assertSame($chosen, $invoice->siteRequest->site->cloudflare_zone_id);
        $this->assertSame('invoice', $invoice->siteRequest->subscription->payment_method);
        $this->assertSame('setup_pending', $invoice->siteRequest->subscription->billing_status);
        $this->assertSame(PortalMembership::firstOrFail()->portal_user_id, $invoice->siteRequest->portal_user_id);

        $this->post(route('customer-services.web-hosting.store'), ['organization' => $org->id, 'billing' => 'complimentary',
            'slug' => 'gift', 'title' => 'Gift'] + $this->input($plan) + $this->credentials())
            ->assertSessionHasErrors('billing');
        $this->assertDatabaseCount('portal_purchases', 1);
        $this->assertCount(1, $sites());
        Http::assertNotSent(fn (ClientRequest $request) => str_contains($request->url(), '/v1/checkout/sessions'));
    }

    /**
     * Customers order only applications their plan includes and the operator offers; operators may provision any included application.
     *
     * @return void
     */
    public function test_checkout_limits_applications_to_the_plan_and_customer_offer(): void
    {
        [$org, $plan] = $this->setupPurchase();
        $this->registerTestApplication('laravel');
        $plan->update(['applications' => ['meros', 'laravel']]);
        $laravelOnly = PortalPlan::create(['applications' => ['laravel'], 'name' => 'Laravel only', 'enabled' => true, 'currency' => 'USD',
            'monthly_price' => 1500, 'environments' => ['production' => 'basic']]);
        $this->offerThroughPool($laravelOnly);
        $sites = $this->fakeInvoiceOrderWorker();
        $this->get("/customer/organizations/{$org->id}/orders/create")->assertOk()->assertSee($plan->name)->assertDontSee('Laravel only');
        $this->post("/customer/organizations/{$org->id}/checkout", $this->input($plan) + ['application' => 'laravel'])
            ->assertSessionHasErrors(['application' => Copy::text('messages.plans.application-unavailable')]);
        $this->post("/customer/organizations/{$org->id}/checkout", $this->input($laravelOnly))->assertSessionHasErrors('application');
        FeatureConfiguration::where('feature', 'service:web-hosting')->firstOrFail()
            ->update(['settings' => ['application_meros' => true, 'application_laravel' => true]]);
        $this->get("/customer/organizations/{$org->id}/orders/create")->assertOk()->assertSee('Laravel only');
        $this->post("/customer/organizations/{$org->id}/checkout", $this->input($plan))->assertSessionHasErrors('application');
        $this->assertDatabaseCount('portal_purchases', 0);
        Http::assertNotSent(fn (ClientRequest $request) => str_contains($request->url(), '/v1/resource-holds'));

        FeatureConfiguration::where('feature', 'service:web-hosting')->firstOrFail()->update(['settings' => ['application_meros' => true]]);
        $this->allowPaymentMethods(['allow_pay_by_subscription' => false, 'allow_pay_by_invoice' => true]);
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->post(route('customer-services.web-hosting.store'), ['organization' => $org->id, 'billing' => 'invoice', 'application' => 'laravel']
            + $this->input($plan) + $this->credentials())->assertSessionHasErrors(['admin_user', 'admin_email', 'password']);
        $this->post(route('customer-services.web-hosting.store'), ['organization' => $org->id, 'billing' => 'invoice', 'application' => 'laravel']
            + $this->input($plan))->assertSessionHasNoErrors();
        $request = PortalPurchase::firstOrFail()->siteRequest;
        $this->assertSame('laravel', $request->application);
        $this->assertSame('laravel', $request->plan_snapshot['application']);
        $this->assertSame('laravel', $sites()['example']['application']);
        Http::assertSent(fn (ClientRequest $request) => str_ends_with($request->url(), '/v1/sites') && $request['application'] === 'laravel'
            && ! array_key_exists('admin_user', $request->data()) && ! array_key_exists('admin_password', $request->data()));
        $this->assertNull($request->fresh()->admin_user);
    }

    /**
     * All provisioned hosting plans need a customer owner and a supported payment method.
     *
     * @return void
     */
    public function test_operator_provisioning_requires_an_owner_to_bill(): void
    {
        [, $plan] = $this->setupPurchase();
        $this->allowPaymentMethods(['allow_pay_by_subscription' => true, 'allow_pay_by_invoice' => true]);
        $this->fakeInvoiceOrderWorker();
        $other = Organization::create(['name' => 'Beta', 'slug' => 'beta']);
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        foreach (['invoice', 'checkout_link'] as $billing) {
            $this->post(route('customer-services.web-hosting.store'), ['organization' => $other->id, 'billing' => $billing]
                + $this->input($plan) + $this->credentials())
                ->assertSessionHasErrors(['organization' => Copy::text('pages.customer-portals.provision-owner-required')]);
        }
        $this->assertDatabaseCount('portal_purchases', 0);
        $this->assertDatabaseCount('service_offers', 0);

        $this->post(route('customer-services.web-hosting.store'), ['organization' => $other->id, 'billing' => 'complimentary']
            + $this->input($plan) + $this->credentials())->assertSessionHasErrors('billing');
        $this->assertDatabaseCount('portal_purchases', 0);
    }

    /**
     * A draft provider-size plan cannot be offered or provisioned by an operator.
     *
     * @return void
     */
    public function test_operator_cannot_offer_a_draft_provider_size_plan(): void
    {
        [$organization, $plan] = $this->setupPurchase();
        $size = DB::table('provider_sizes')->insertGetId([
            'provider' => 'Katapult', 'name' => 'Rock 8', 'memory_gb' => 8, 'cpu_cores' => 4,
            'storage_gb' => 125, 'usage' => 'shared',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $plan->update(['provider_size_id' => $size]);
        $this->allowPaymentMethods(['allow_pay_by_subscription' => true, 'allow_pay_by_invoice' => true]);
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        foreach (['invoice', 'checkout_link'] as $billing) {
            $this->post(route('customer-services.web-hosting.store'), ['organization' => $organization->id, 'billing' => $billing]
                + $this->input($plan) + $this->credentials())->assertSessionHasErrors('plan');
        }
        $this->assertDatabaseCount('portal_purchases', 0);
        $this->assertDatabaseCount('service_offers', 0);
    }

    /**
     * Explain why hosting-plan provisioning is unavailable when no paid billing methods are enabled.
     *
     * @return void
     */
    public function test_operator_provisioning_requires_an_enabled_billing_method(): void
    {
        [$organization, $plan] = $this->setupPurchase();
        $this->allowPaymentMethods(['allow_pay_by_subscription' => false, 'allow_pay_by_invoice' => false]);
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->get(route('customer-services.web-hosting.create', ['organization' => $organization->id]))
            ->assertOk()->assertSee(Copy::text('pages.customer-portals.provision.no-billing-methods'))
            ->assertDontSee('name="billing"', false);
        $this->post(route('customer-services.web-hosting.store'), ['organization' => $organization->id, 'billing' => 'complimentary']
            + $this->input($plan) + $this->credentials())->assertSessionHasErrors('billing');
        $this->assertDatabaseCount('portal_purchases', 0);
        $this->assertDatabaseCount('service_offers', 0);
        Http::assertNothingSent();
    }

    /**
     * The operator's card payment link provisions immediately and bills through the invoice lifecycle.
     *
     * @return void
     */
    public function test_operator_payment_link_provisions_before_payment_and_starts_invoicing(): void
    {
        [$org, $plan] = $this->setupPurchase();
        $sites = $this->fakeInvoiceOrderWorker();
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->get(route('customer-services.web-hosting.create'))->assertOk()
            ->assertSee('Email a Stripe payment link')->assertSee('WordPress administrator');
        $this->post(route('customer-services.web-hosting.store'), ['organization' => $org->id, 'billing' => 'checkout_link']
            + $this->input($plan))->assertSessionHasErrors(['admin_user', 'admin_email', 'password']);
        $this->post(route('customer-services.web-hosting.store'), ['organization' => $org->id, 'billing' => 'checkout_link']
            + $this->input($plan) + $this->credentials())->assertSessionHasNoErrors();
        $purchase = PortalPurchase::firstOrFail();
        $this->assertSame('ready', $purchase->state);
        $this->assertNull($purchase->payment_confirmed_at);
        $this->assertCount(1, $sites());
        $this->assertSame('invoice', $purchase->siteRequest->subscription->payment_method);
        $this->assertSame('setup_pending', $purchase->siteRequest->subscription->billing_status);
        $this->assertNotNull($purchase->siteRequest->billing_retry_at);
        $this->assertDatabaseCount('service_offers', 0);
        Http::assertNotSent(fn (ClientRequest $request) => str_contains($request->url(), '/v1/checkout/sessions'));
    }

    /**
     * Previously issued offers still use the customer checkout and can be cancelled.
     *
     * @return void
     */
    public function test_existing_checkout_offer_can_be_accepted_or_cancelled(): void
    {
        [$org, $plan] = $this->setupPurchase();
        $this->fakeInvoiceOrderWorker();
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $offerData = ['service_type' => 'web-hosting', 'organization_id' => $org->id,
            'portal_plan_id' => $plan->id, 'portal_user_id' => PortalMembership::firstOrFail()->portal_user_id,
            'created_by' => auth('web')->id(), 'period' => 'monthly'];
        $offer = ServiceOffer::create($offerData + ['details' => ['title' => 'Example', 'slug' => 'example']]);
        $url = route('customer.offers.show', [$org->id, $offer->id]);
        $this->get(route('customer-orders.index'))->assertOk()->assertSee(Copy::text('pages.customer-portals.offers.title'))
            ->assertSee(route('customer-offers.cancel', $offer->id));

        $this->get(route('customer.billing.show', $org->id))->assertOk()->assertSee($url);
        $this->get($url)->assertOk()->assertSee('Example')->assertSee($plan->name)
            ->assertSee(route('customer.offers.accept', [$org->id, $offer->id]));
        $this->post(route('customer.offers.accept', [$org->id, $offer->id]))
            ->assertRedirect('https://checkout.stripe.com/c/pay/cs_test_123');
        $offer->refresh();
        $purchase = PortalPurchase::firstOrFail();
        $this->assertSame('accepted', $offer->state);
        $this->assertSame($purchase->id, $offer->portal_purchase_id);
        $this->assertSame('checkout', $purchase->state);
        $this->assertSame('subscription', $purchase->siteRequest->subscription->payment_method);
        $this->post(route('customer.offers.accept', [$org->id, $offer->id]))->assertNotFound();

        $second = ServiceOffer::create($offerData + ['details' => ['title' => 'Second', 'slug' => 'second']]);
        $this->post(route('customer-offers.cancel', $second->id))->assertRedirect()
            ->assertSessionHas('status', Copy::text('pages.customer-portals.offer-cancelled'));
        $this->assertSame('cancelled', $second->refresh()->state);
        $this->get(route('customer.offers.show', [$org->id, $second->id]))->assertOk()
            ->assertSee(Copy::text('pages.customer-portals.offer.states.cancelled'))
            ->assertDontSee(route('customer.offers.accept', [$org->id, $second->id]));
        $this->post(route('customer.offers.accept', [$org->id, $second->id]))->assertNotFound();
    }

    /**
     * Customers see support guidance instead of operator recovery notes.
     *
     * @return void
     */
    public function test_customer_orders_hide_operator_recovery_notes(): void
    {
        [$org, $plan] = $this->setupPurchase();
        $this->allowPaymentMethods(['allow_pay_by_subscription' => false, 'allow_pay_by_invoice' => true]);
        $this->fakeInvoiceOrderWorker();
        $purchase = $this->placeInvoiceOrder($org, $plan);
        $purchase->update(['state' => 'refund_required', 'recovery_note' => 'Inspect the worker and recover or cancel this invoice order.']);

        $this->get(route('customer.billing.show', $org->id))->assertOk()
            ->assertDontSee('Inspect the worker')
            ->assertSee(Copy::text('pages.customer-portals.order-attention-invoice'), false);
    }

    /**
     * An invoice order that is not set up in time releases its capacity instead of provisioning.
     *
     * @return void
     */
    public function test_expired_invoice_order_setup_releases_capacity_without_provisioning(): void
    {
        [$org, $plan] = $this->setupPurchase();
        $this->allowPaymentMethods(['allow_pay_by_subscription' => true, 'allow_pay_by_invoice' => true]);
        $sites = $this->fakeInvoiceOrderWorker();
        $purchase = $this->placeInvoiceOrder($org, $plan);

        $this->travel(31)->minutes();
        $this->post(route('customer.checkout.setup.store', [$org->id, $purchase->id]), $this->credentials())
            ->assertRedirect(route('customer.billing.show', $org->id))
            ->assertSessionHasErrors(['checkout' => 'This order has expired and its reserved capacity has been released. No invoice has been issued. Place a new order to continue.']);
        $purchase->refresh();
        $this->assertContains($purchase->state, ['release_pending', 'released']);
        $this->assertNull($purchase->admin_password);
        $this->assertSame('expired', $purchase->siteRequest->status);
        $this->assertSame('not_configured', $purchase->siteRequest->subscription->billing_status);
        $this->assertCount(0, $sites());
        Http::assertSent(fn (ClientRequest $request) => $request->method() === 'DELETE' && str_contains($request->url(), '/resource-holds/'));
    }

    /**
     * Save the operator's allowed customer payment methods.
     *
     * @param  array<string, bool>  $methods  Payment method settings.
     * @return void
     */
    private function allowPaymentMethods(array $methods): void
    {
        FeatureConfiguration::where('feature', 'aeris.customer-services')->where('scope_key', 'operator')->firstOrFail()
            ->update(['settings' => $methods + ['self_registration' => false]]);
    }

    /**
     * Place an invoice order and assert that it continues to administrator setup.
     *
     * @param  Organization  $org  Ordering organization.
     * @param  PortalPlan  $plan  Ordered plan.
     * @return PortalPurchase
     */
    private function placeInvoiceOrder(Organization $org, PortalPlan $plan): PortalPurchase
    {
        $response = $this->post("/customer/organizations/{$org->id}/checkout", $this->input($plan) + ['payment_method' => 'invoice'])
            ->assertSessionHasNoErrors();
        $purchase = PortalPurchase::firstOrFail();
        $response->assertRedirect(route('customer.checkout.setup', [$org->id, $purchase->id]));

        return $purchase;
    }

    /**
     * Fake a worker that supports capacity holds and provisions requested sites, with Stripe Checkout for card orders.
     *
     * @param  array<string, mixed>|null  $capacity  Optional worker capacity override.
     * @return \Closure(): array<string, array<string, mixed>> Provisioned sites keyed by slug.
     */
    private function fakeInvoiceOrderWorker(?array $capacity = null): \Closure
    {
        $held = null;
        $sites = [];
        Http::fake(function (ClientRequest $request) use (&$held, &$sites, $capacity) {
            $url = $request->url();
            if (str_ends_with($url, '/v1/worker/runtime-default')) {
                return Http::response(['release' => $this->workerRuntimeCandidate()]);
            }
            if (str_ends_with($url, '/v1/worker')) {
                return Http::response(['service' => 'aeris-worker', 'api_version' => '1',
                    'resources' => $capacity ?? ($this->poolWorkerCapacity() + ['resource_holds_supported' => true])]);
            }
            if (str_ends_with($url, '/v1/resource-holds') && $request->method() === 'POST') {
                $held = ['id' => $request['id'], 'root_slug' => $request['root_slug'], 'environments' => $request['environments'],
                    'expires_at' => now()->addHour()->toIso8601String()];

                return Http::response($held, 201);
            }
            if (str_contains($url, '/v1/resource-holds/')) {
                return $request->method() === 'DELETE' ? Http::response(null, 204) : Http::response($held);
            }
            if (str_ends_with($url, '/v1/customers')) {
                return Http::response(['id' => 'cus_123']);
            }
            if (str_ends_with($url, '/v1/checkout/sessions')) {
                return Http::response($this->checkoutResponse($request));
            }
            if (str_ends_with($url, '/v1/sites') && $request->method() === 'POST') {
                $site = ['application' => $request['application'] ?? 'meros', 'slug' => $request['slug'], 'title' => 'Example', 'port' => 45678, 'url' => $request['public_url'] ?? 'http://localhost:45678',
                    'status' => 'ready', 'environment' => $request['environment'], 'resources' => $request['resources']];
                $sites[$site['slug']] = $site;

                return Http::response($site, 202);
            }
            if (str_contains($url, '/v1/sites/')) {
                return Http::response($sites[basename($url)] ?? [], isset($sites[basename($url)]) ? 200 : 404);
            }
            if (str_ends_with($url, '/v1/worker/runtime-default')) {
                return Http::response(['release' => $this->workerRuntimeCandidate()]);
            }
            $this->fail('Unexpected HTTP request: '.$url);
        });

        return function () use (&$sites): array {
            return $sites;
        };
    }

    /**
     * No capable worker means no Stripe session and an explicit unavailable result.
     *
     * @return void
     */
    public function test_no_worker_capacity_does_not_create_stripe_checkout(): void
    {
        [$org, $plan] = $this->setupPurchase();
        $capacity = $this->poolWorkerCapacity();
        $capacity['remaining'] = ['cpu_millis' => 0, 'memory_mb' => 0];
        $capacity['resource_holds_supported'] = true;
        Http::fake(['worker.example/v1/worker' => Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'resources' => $capacity])]);
        $this->post("/customer/organizations/{$org->id}/checkout", $this->input($plan))->assertSessionHasErrors('plan');
        $this->assertSame('unavailable', PortalPurchase::firstOrFail()->state);
        Http::assertNotSent(fn (ClientRequest $request) => str_contains($request->url(), 'api.stripe.com'));
    }

    /**
     * Do not reserve or charge when only the worker service overhead exceeds capacity.
     *
     * @return void
     */
    public function test_checkout_includes_environment_overhead_before_requesting_a_hold(): void
    {
        [$org, $plan] = $this->setupPurchase();
        $allocation = EnvironmentSizes::options()['production'][0]['allocation'];
        $total = ResourcePlans::total(['production' => $allocation]);
        $capacity = $this->poolWorkerCapacity() + ['resource_holds_supported' => true,
            'new_environment_overhead' => ['cpu_millis' => 100, 'memory_mb' => 64]];
        $capacity['remaining'] = ['cpu_millis' => $total['cpu_millis'] + 100, 'memory_mb' => $total['memory_mb'] + 63];
        $this->fakeInvoiceOrderWorker($capacity);
        $this->post("/customer/organizations/{$org->id}/checkout", $this->input($plan))->assertSessionHasErrors('plan');
        $this->assertSame('unavailable', PortalPurchase::firstOrFail()->state);
        Http::assertNotSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/resource-holds'));
        Http::assertNotSent(fn (ClientRequest $request): bool => str_contains($request->url(), 'api.stripe.com'));
    }

    /**
     * Refuse a purchase when production fits but another included environment would not.
     *
     * @return void
     */
    public function test_checkout_requires_capacity_for_every_included_environment(): void
    {
        [$org, $plan] = $this->setupPurchase();
        $plan->update(['environments' => ['development' => 'basic', 'production' => 'basic']]);
        $total = ResourcePlans::total([EnvironmentSizes::options()['production'][0]['allocation']]);
        $capacity = $this->poolWorkerCapacity() + ['resource_holds_supported' => true];
        $capacity['remaining'] = ['cpu_millis' => $total['cpu_millis'], 'memory_mb' => $total['memory_mb']];
        $this->fakeInvoiceOrderWorker($capacity);

        $this->post("/customer/organizations/{$org->id}/checkout", $this->input($plan))->assertSessionHasErrors('plan');
        $this->assertSame('unavailable', PortalPurchase::firstOrFail()->state);
        Http::assertNotSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/resource-holds'));
    }

    /**
     * Keep a purchased site's uncreated environments reserved against other placements, but not against itself.
     *
     * @return void
     */
    public function test_purchased_environments_stay_reserved_until_created(): void
    {
        [$org, $plan] = $this->setupPurchase();
        $worker = WorkerConnection::firstOrFail();
        $development = EnvironmentSizes::options()['development'][0];
        $site = $org->sites()->create(['application' => 'meros', 'slug' => 'held', 'title' => 'Held']);
        $site->environments()->create(['name' => 'production', 'worker_site_slug' => 'held',
            'worker_connection_id' => $worker->id, 'status' => 'ready', 'worker_claim_confirmed' => true]);
        PortalSiteRequest::create(['application' => 'meros', 'organization_id' => $org->id, 'portal_plan_id' => $plan->id, 'site_id' => $site->id,
            'slug' => 'held', 'title' => 'Held', 'status' => 'ready', 'plan_snapshot' => ['environments' => [
                'development' => ['id' => $development['id'], 'name' => $development['name'], 'allocation' => $development['allocation']],
            ]]]);
        $capacity = $this->poolWorkerCapacity() + ['new_environment_overhead' => ['cpu_millis' => 100, 'memory_mb' => 64]];
        Http::fake(['worker.example/v1/worker' => Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'resources' => $capacity])]);
        $client = AerisWorker::forConnection($worker);
        $need = ResourcePlans::total([$development['allocation']]);

        $reserved = ResourcePlans::status($client);
        $this->assertSame($capacity['remaining']['cpu_millis'] - $need['cpu_millis'] - 100, $reserved['remaining']['cpu_millis']);
        $this->assertSame($capacity['remaining']['memory_mb'] - $need['memory_mb'] - 64, $reserved['remaining']['memory_mb']);
        $this->assertSame($capacity['remaining'], ResourcePlans::status($client, $site->id)['remaining']);

        $site->environments()->create(['name' => 'development', 'worker_site_slug' => 'held-dev',
            'worker_connection_id' => $worker->id, 'status' => 'ready', 'worker_claim_confirmed' => true]);
        $this->assertSame($capacity['remaining'], ResourcePlans::status($client)['remaining']);
    }

    /**
     * Restrict checkout to the recorded pool and protect a dedicated worker before payment.
     *
     * @return void
     */
    public function test_pool_checkout_selects_only_its_pool_and_retains_dedicated_claims(): void
    {
        [$org, $plan] = $this->setupPurchase();
        $this->allowPaymentMethods(['allow_pay_by_subscription' => true, 'allow_pay_by_invoice' => true]);
        $worker = WorkerConnection::create(['name' => 'Pooled', 'url' => 'https://pooled.example', 'token' => str_repeat('p', 32)]);
        $pool = $this->offerThroughPool($plan, 'dedicated', [$worker]);
        $plan->refresh();
        $this->fakeInvoiceOrderWorker();
        $purchase = $this->placeInvoiceOrder($org, $plan);
        $this->assertSame($worker->id, $purchase->worker_connection_id);
        $this->assertSame($pool->id, $purchase->siteRequest->plan_snapshot['worker_pool']['id']);
        $this->post("/customer/organizations/{$org->id}/checkout", array_replace($this->input($plan), [
            'slug' => 'second', 'payment_method' => 'invoice',
        ]))->assertSessionHasErrors('plan');
        $this->assertSame('unavailable', PortalPurchase::latest('id')->firstOrFail()->state);
        $this->assertSame(1, Http::recorded(fn (ClientRequest $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/v1/resource-holds'))->count());
        Http::assertNotSent(fn (ClientRequest $request): bool => str_starts_with($request->url(), 'https://worker.example/'));
        Http::assertNotSent(fn (ClientRequest $request): bool => str_contains($request->url(), 'api.stripe.com'));
    }

    /**
     * Prepare routing before reserving capacity on a new pool worker.
     *
     * @return void
     */
    public function test_pool_checkout_prepares_and_verifies_new_worker_routing(): void
    {
        [$org, $plan] = $this->setupPurchase();
        $this->allowPaymentMethods(['allow_pay_by_subscription' => true, 'allow_pay_by_invoice' => true]);
        $pool = WorkerPool::firstOrFail();
        $worker = WorkerConnection::firstOrFail();
        $this->readyPoolWorker($worker, $pool);
        $routing = Mockery::mock(CloudflareRouting::class)->shouldIgnoreMissing();
        $routing->shouldReceive('siteUrl')->andReturnUsing(fn (): ?string => $worker->fresh()->cloudflare_enabled
            ? 'https://example-production.example.test' : null);
        $routing->shouldReceive('automaticSiteUrl')->once()->andReturn('https://example-production.example.test');
        $routing->shouldReceive('ensureWorkerTunnel')->once()->with($worker->id);
        $this->app->instance(CloudflareRouting::class, $routing);
        $setup = Mockery::mock(CloudflareWorkerSetup::class);
        $setup->shouldReceive('prepare')->once()->andReturnUsing(function (WorkerConnection $connection): void {
            $connection->forceFill(['cloudflare_enabled' => true])->saveOrFail();
        });
        $this->app->instance(CloudflareWorkerSetup::class, $setup);
        $compatibility = Mockery::mock(CloudflareWorkerCompatibility::class);
        $compatibility->shouldReceive('status')->andReturnUsing(fn (WorkerConnection $connection): array => [
            'operational' => $connection->cloudflare_enabled,
        ]);
        $this->app->instance(CloudflareWorkerCompatibility::class, $compatibility);
        $this->fakeInvoiceOrderWorker();

        $purchase = $this->placeInvoiceOrder($org, $plan);
        $this->assertSame($worker->id, $purchase->worker_connection_id);
        Http::assertSent(fn (ClientRequest $request): bool => str_ends_with($request->url(), '/v1/resource-holds'));
    }

    /**
     * Never reserve capacity for a worker whose routing cannot be confirmed.
     *
     * @return void
     */
    public function test_pool_checkout_rejects_unconfirmed_routing_after_setup(): void
    {
        [$org, $plan] = $this->setupPurchase();
        $pool = WorkerPool::firstOrFail();
        $worker = WorkerConnection::firstOrFail();
        $this->readyPoolWorker($worker, $pool);
        $compatibility = Mockery::mock(CloudflareWorkerCompatibility::class);
        $compatibility->shouldReceive('status')->andReturn(['operational' => false]);
        $this->app->instance(CloudflareWorkerCompatibility::class, $compatibility);
        $this->fakeInvoiceOrderWorker();

        $this->post("/customer/organizations/{$org->id}/checkout", $this->input($plan))->assertSessionHasErrors('plan');
        Http::assertNotSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/resource-holds'));
        Http::assertNotSent(fn (ClientRequest $request): bool => str_contains($request->url(), 'api.stripe.com'));
    }

    /**
     * Permit an order when its provider size, pool and live worker limits all agree.
     *
     * @return void
     */
    public function test_matching_provider_size_plan_can_reserve_worker_capacity(): void
    {
        [$org, $plan] = $this->setupPurchase();
        $this->allowPaymentMethods(['allow_pay_by_subscription' => true, 'allow_pay_by_invoice' => true]);
        $size = DB::table('provider_sizes')->insertGetId(['provider' => 'Katapult', 'name' => 'Rock 8',
            'memory_gb' => 8, 'cpu_cores' => 4, 'storage_gb' => 125, 'usage' => 'shared']);
        $pool = WorkerPool::create(['name' => 'Sized', 'mode' => 'shared', 'provider_size_id' => $size, 'location_id' => Location::firstOrFail()->id]);
        $this->enableAutomaticPool($pool);
        Bus::fake([ReplenishWorkerPool::class]);
        $worker = WorkerConnection::firstOrFail();
        $this->readyPoolWorker($worker, $pool);
        $status = $this->poolWorkerCapacity() + ['resource_holds_supported' => true, 'environment_limit_supported' => true,
            'max_environments' => 0, 'environment_slots_used' => 2, 'environments_registered' => 2];
        $worker->update(['resource_status' => $status]);
        $plan->update(['provider_size_id' => $size]);
        $sites = $this->fakeInvoiceOrderWorker($status);
        $purchase = $this->placeInvoiceOrder($org, $plan);
        Bus::assertDispatched(ReplenishWorkerPool::class, fn (ReplenishWorkerPool $job): bool => $job->poolId === $pool->id);
        $this->assertCount(0, $sites());
        $this->assertSame($worker->id, $purchase->worker_connection_id);
        $this->assertSame($size, $purchase->siteRequest->plan_snapshot['provider_size']['id']);
        Http::assertSent(fn (ClientRequest $request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/v1/resource-holds'));
        $this->post(route('customer.checkout.setup.store', [$org->id, $purchase->id]), $this->credentials())
            ->assertRedirect(route('customer.billing.show', $org->id))->assertSessionHasNoErrors();
        $this->assertSame('ready', $purchase->fresh()->state);
        $this->assertCount(1, $sites());
        Bus::assertDispatchedTimes(ReplenishWorkerPool::class, 1);
    }

    /**
     * Configure an opted-in pool without starting its queue jobs.
     *
     * @param  WorkerPool  $pool  Pool bound to the profile's size.
     * @return void
     */
    private function enableAutomaticPool(WorkerPool $pool): void
    {
        config(['aeris.worker_bundle_queue_connection' => 'database', 'queue.connections.database.driver' => 'database']);
        $profile = DB::table('provisioning_profiles')->insertGetId(['name' => 'Automatic', 'provider_size_id' => $pool->provider_size_id,
            'api_port' => 8443, 'system_disk_gb' => 40, 'site_cpu_millis' => 3600, 'site_memory_mb' => 7000,
            'site_disk_mb' => 20000, 'worker_version' => 'v1.0.0', 'runtime_version' => 'v1.0.0',
            'runtime_reference' => 'ghcr.io/mirror-and-mountain/aeris-worker-release@sha256:'.str_repeat('a', 64)]);
        $pool->update(['automatic_profile_id' => $profile, 'automatic_addresses' => ['10.0.0.10/24']]);
    }

    /**
     * Recheck the live worker capacity settings before requesting a checkout hold.
     *
     * @return void
     */
    public function test_sized_pool_checkout_rejects_live_capacity_setting_drift(): void
    {
        [$org, $plan] = $this->setupPurchase();
        $size = DB::table('provider_sizes')->insertGetId(['provider' => 'Katapult', 'name' => 'Rock 8',
            'memory_gb' => 8, 'cpu_cores' => 4, 'storage_gb' => 125, 'usage' => 'shared']);
        $pool = WorkerPool::create(['name' => 'Sized', 'mode' => 'shared', 'provider_size_id' => $size, 'location_id' => Location::firstOrFail()->id]);
        $worker = WorkerConnection::firstOrFail();
        $this->readyPoolWorker($worker, $pool);
        $status = $this->poolWorkerCapacity() + ['resource_holds_supported' => true, 'environment_limit_supported' => true,
            'max_environments' => 0, 'environment_slots_used' => 0, 'environments_registered' => 0];
        $worker->update(['resource_status' => $status]);
        $plan->update(['provider_size_id' => $size]);
        $live = $status;
        Http::fake(function (ClientRequest $request) use (&$live) {
            return Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'resources' => $live]);
        });
        foreach ([
            ['max_environments' => 3],
            ['hosting_size_policy' => ['development' => ['basic' => ['max_environments' => 1, 'resources' => []]]]],
        ] as $index => $change) {
            $live = array_replace($status, $change);
            $this->post("/customer/organizations/{$org->id}/checkout", array_replace($this->input($plan), [
                'slug' => 'sized-'.$index,
            ]))->assertSessionHasErrors('plan');
        }
        $this->assertSame(2, PortalPurchase::where('state', 'unavailable')->count());
        Http::assertNotSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/resource-holds'));
        Http::assertNotSent(fn (ClientRequest $request): bool => str_contains($request->url(), 'api.stripe.com'));
    }

    /**
     * Do not request a hold when a matching worker has exhausted a type limit.
     *
     * @return void
     */
    public function test_checkout_skips_a_worker_with_an_exhausted_environment_type(): void
    {
        [$org, $plan] = $this->setupPurchase();
        $size = DB::table('provider_sizes')->insertGetId(['provider' => 'Katapult', 'name' => 'Rock 8',
            'memory_gb' => 8, 'cpu_cores' => 4, 'storage_gb' => 125, 'usage' => 'shared',
            'max_production_environments' => 1]);
        $pool = WorkerPool::create(['name' => 'Sized', 'mode' => 'shared', 'provider_size_id' => $size, 'location_id' => Location::firstOrFail()->id]);
        $worker = WorkerConnection::firstOrFail();
        $this->readyPoolWorker($worker, $pool);
        $status = $this->poolWorkerCapacity() + ['resource_holds_supported' => true, 'environment_limit_supported' => true,
            'max_environments' => 0, 'environment_slots_used' => 1, 'environments_registered' => 1,
            'environment_type_limits_supported' => true,
            'environment_type_limits' => ['development' => 0, 'staging' => 0, 'production' => 1],
            'environment_type_slots_used' => ['development' => 0, 'staging' => 0, 'production' => 1]];
        $worker->update(['resource_status' => $status]);
        $plan->update(['provider_size_id' => $size]);
        Http::fake(fn () => Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'resources' => $status]));

        $this->post("/customer/organizations/{$org->id}/checkout", $this->input($plan))->assertSessionHasErrors('plan');
        Http::assertNotSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/resource-holds'));
    }

    /**
     * Refuse a location the plan offers when no pool serves it, without contacting any worker.
     *
     * @return void
     */
    public function test_location_without_a_pool_cannot_be_ordered(): void
    {
        [$org, $plan] = $this->setupPurchase();
        $paris = Location::create(['name' => 'Paris']);
        $plan->update(['location_ids' => [Location::where('name', 'London')->value('id'), $paris->id]]);
        Http::fake();
        $this->post("/customer/organizations/{$org->id}/checkout", $this->input($plan))->assertSessionHasErrors('location');
        $this->post("/customer/organizations/{$org->id}/checkout", $this->input($plan) + ['location' => $paris->id])
            ->assertSessionHasErrors('plan');
        $this->assertDatabaseCount('portal_purchases', 0);
        Http::assertNothingSent();
    }

    /**
     * Supply recent observations without bypassing the real checkout placement guards.
     *
     * @param  WorkerConnection  $worker  Pool member.
     * @param  WorkerPool  $pool  Hosting policy.
     * @return void
     */
    private function readyPoolWorker(WorkerConnection $worker, WorkerPool $pool): void
    {
        $this->mock(CloudflareWorkerCompatibility::class)->shouldReceive('status')->andReturn(['operational' => true]);
        $worker->forceFill(['worker_pool_id' => $pool->id])->saveOrFail();
        $worker->update(['connection_status' => 'online', 'checked_at' => now(),
            'pool_runtime_ready' => true, 'pool_runtime_checked_at' => now(),
            'resource_status' => $this->poolWorkerCapacity() + ['resource_holds_supported' => true]]);
    }

    /**
     * An unexpected checkout amount cannot produce a customer redirect.
     *
     * @return void
     */
    public function test_invalid_checkout_response_stays_uncertain(): void
    {
        [$org, $plan] = $this->setupPurchase();
        $this->fakeFailedCheckout(false);
        $this->post("/customer/organizations/{$org->id}/checkout", $this->input($plan))->assertSessionHasErrors('checkout');
        $purchase = PortalPurchase::firstOrFail();
        $this->assertSame('checkout_uncertain', $purchase->state);
        $this->assertNull($purchase->checkout_url);
    }

    /**
     * An in-flight API error must not roll back a concurrently paid order.
     *
     * @return void
     */
    public function test_checkout_failure_does_not_overwrite_concurrent_payment(): void
    {
        [$org, $plan] = $this->setupPurchase();
        $this->fakeFailedCheckout(true);
        $this->post("/customer/organizations/{$org->id}/checkout", $this->input($plan))
            ->assertRedirect(route('customer.billing.show', $org))->assertSessionHas('status');
        $this->assertSame('paid', PortalPurchase::firstOrFail()->state);
    }

    /**
     * Billing endpoints require an owner of the actual organization.
     *
     * @return void
     */
    public function test_billing_and_invoice_access_is_organization_owner_only(): void
    {
        [$org] = $this->setupPurchase();
        PortalBillingAccount::create(['organization_id' => $org->id, 'stripe_customer_id' => 'cus_123']);
        $this->createBillingSubscription($org, 'sub_123');
        Http::fake(['api.stripe.com/v1/invoices*' => Http::response(['data' => [[
            'id' => 'in_123', 'number' => 'INV-123', 'customer' => 'cus_123', 'subscription' => 'sub_123',
            'amount_due' => 1200, 'currency' => 'usd',
            'status' => 'open', 'hosted_invoice_url' => 'https://invoice.stripe.com/i/123',
        ]]])]);
        $this->get("/customer/organizations/{$org->id}/billing")->assertOk()
            ->assertSee('<a href="https://invoice.stripe.com/i/123" target="_blank" rel="noopener noreferrer">INV-123</a>', false);
        $reader = PortalUser::create(['name' => 'Reader', 'email' => 'reader@example.test', 'password' => 'customer-password']);
        $reader->forceFill(['email_verified_at' => now()])->saveOrFail();
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $reader->id, 'role' => 'reader']);
        $this->actingAs($reader, 'customer')->withSession(['customer_password_version' => hash_hmac('sha256', $reader->password, config('app.key'))]);
        $this->get("/customer/organizations/{$org->id}/billing")->assertForbidden();
        $this->post("/customer/organizations/{$org->id}/billing/portal")->assertForbidden();
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $this->get("/customer/organizations/{$other->id}/billing")->assertNotFound();
    }

    /**
     * Shared Stripe customers cannot expose another organization's subscription invoices.
     *
     * @return void
     */
    public function test_shared_customer_invoice_lists_are_filtered_by_organization_subscription(): void
    {
        [$first] = $this->setupPurchase();
        $owner = auth('customer')->user();
        $second = Organization::create(['name' => 'Second Business', 'slug' => 'second-business']);
        PortalMembership::create(['organization_id' => $second->id, 'portal_user_id' => $owner->id, 'role' => 'owner']);
        PortalBillingAccount::create(['organization_id' => $first->id, 'stripe_customer_id' => 'cus_shared']);
        PortalBillingAccount::create(['organization_id' => $second->id, 'stripe_customer_id' => 'cus_shared']);
        $this->createBillingSubscription($first, 'sub_alpha');
        $this->createBillingSubscription($second, 'sub_beta');
        Http::fake(['api.stripe.com/v1/invoices*' => Http::response(['data' => [
            ['id' => 'in_alpha', 'number' => 'INV-ALPHA', 'customer' => 'cus_shared', 'subscription' => 'sub_alpha',
                'amount_due' => 100, 'currency' => 'usd', 'status' => 'open'],
            ['id' => 'in_beta', 'number' => 'INV-BETA', 'customer' => 'cus_shared', 'subscription' => 'sub_beta',
                'amount_due' => 200, 'currency' => 'usd', 'status' => 'open'],
        ], 'has_more' => false])]);

        $this->get("/customer/organizations/{$first->id}/billing")->assertOk()
            ->assertSee('INV-ALPHA')->assertDontSee('INV-BETA');
        $this->get("/customer/organizations/{$second->id}/billing")->assertOk()
            ->assertSee('INV-BETA')->assertDontSee('INV-ALPHA');
        $this->get(route('customer.invoices.index'))->assertOk()
            ->assertSee('INV-ALPHA')->assertSee('INV-BETA');
    }

    /**
     * Customers can cancel only their organization's subscription at the end of its paid period.
     *
     * @return void
     */
    public function test_customer_cancellation_is_scheduled_at_subscription_period_end(): void
    {
        [$org] = $this->setupPurchase();
        PortalBillingAccount::create(['organization_id' => $org->id, 'stripe_customer_id' => 'cus_123']);
        $this->createBillingSubscription($org, 'sub_123');
        $record = PortalSiteRequest::where('organization_id', $org->id)->firstOrFail();
        $periodEnd = now()->addMonth()->timestamp;
        Http::fake(['api.stripe.com/v1/subscriptions/sub_123' => Http::sequence()
            ->push(['id' => 'sub_123', 'customer' => 'cus_123', 'livemode' => false, 'status' => 'active',
                'cancel_at_period_end' => false, 'current_period_end' => $periodEnd])
            ->push(['id' => 'sub_123', 'customer' => 'cus_123', 'livemode' => false, 'status' => 'active',
                'cancel_at_period_end' => true, 'cancel_at' => $periodEnd, 'current_period_end' => $periodEnd])]);

        $this->post(route('customer.billing.cancel', [$org->id, $record->id]))
            ->assertSessionHasNoErrors()->assertSessionHas('status');
        $billing = $record->subscription()->firstOrFail();
        $this->assertSame('sub_123', $billing->stripe_subscription_id);
        $this->assertTrue($billing->cancellation_requested_at->isToday());
        $this->assertSame($periodEnd, $billing->cancellation_effective_at->timestamp);
        $this->get(route('customer.billing.show', $org->id))->assertOk()->assertSee($billing->plan->name)
            ->assertDontSee(route('customer-plans.edit', $billing->portal_plan_id))
            ->assertSee(date('Y-m-d', $periodEnd))->assertDontSee(route('customer.billing.cancel', [$org->id, $record->id]));
        Http::assertSentCount(3);
    }

    /**
     * A cancellation response for another Stripe customer cannot alter local billing state.
     *
     * @return void
     */
    public function test_customer_cancellation_rejects_an_unowned_stripe_subscription(): void
    {
        [$org] = $this->setupPurchase();
        PortalBillingAccount::create(['organization_id' => $org->id, 'stripe_customer_id' => 'cus_123']);
        $this->createBillingSubscription($org, 'sub_123');
        $record = PortalSiteRequest::where('organization_id', $org->id)->firstOrFail();
        Http::fake(['api.stripe.com/v1/subscriptions/sub_123' => Http::response([
            'id' => 'sub_123', 'customer' => 'cus_other', 'livemode' => false, 'status' => 'active',
        ])]);

        $this->post(route('customer.billing.cancel', [$org->id, $record->id]))
            ->assertSessionHasErrors('billing');
        $this->assertNull($record->subscription()->firstOrFail()->cancellation_requested_at);
        Http::assertSentCount(1);
    }

    /**
     * Operators search and filter every subscription, with its plan linked and archived plans marked.
     *
     * @return void
     */
    public function test_operator_subscriptions_page_searches_filters_and_links_plans(): void
    {
        [$alpha, $plan] = $this->setupPurchase();
        $beta = Organization::create(['name' => 'Beta Trading', 'slug' => 'beta-trading']);
        $legacy = PortalPlan::create(['applications' => ['meros'], 'name' => 'Legacy Hosting', 'enabled' => false, 'currency' => 'USD', 'monthly_price' => 900,
            'environments' => ['production' => 'basic']]);
        $legacy->forceFill(['archived_at' => now()])->save();
        $shop = $this->billedRequest($alpha, ['slug' => 'shop', 'title' => 'Shop', 'admin_user' => 'admin', 'admin_email' => 'admin@example.test',
            'plan_snapshot' => []], ['stripe_subscription_id' => 'sub_alpha', 'billing_status' => 'active', 'payment_method' => 'subscription']);
        $this->billedRequest($beta, ['portal_plan_id' => $legacy->id, 'slug' => 'brochure', 'title' => 'Brochure',
            'admin_user' => 'admin', 'admin_email' => 'admin@example.test', 'plan_snapshot' => []],
            ['stripe_subscription_id' => 'sub_beta', 'billing_status' => 'payment_issue', 'payment_method' => 'invoice']);
        $gift = $this->billedRequest($beta, ['slug' => 'gift', 'title' => 'Gifted', 'admin_user' => 'admin',
            'admin_email' => 'admin@example.test', 'plan_snapshot' => []], ['billing_status' => 'active', 'payment_method' => 'complimentary']);
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $index = route('customer-subscriptions.index');

        $this->get($index)->assertOk()->assertSee('Shop')->assertSee('Brochure')->assertSee('Gifted')
            ->assertSee('<a href="'.route('customer-plans.edit', $plan->id).'">'.e($plan->name).'</a>', false)
            ->assertSee('<a href="'.route('customer-plans.edit', $legacy->id).'">'.e($legacy->name).'</a>', false)
            ->assertSee(Copy::text('pages.customer-portals.subscriptions-plan-archived'))
            ->assertSee('https://dashboard.stripe.com/test/subscriptions/sub_alpha', false)
            ->assertSee(route('customer-subscriptions.sync', $shop->subscription->id))
            ->assertDontSee(route('customer-subscriptions.sync', $gift->subscription->id));
        $this->get($index.'?q=Beta')->assertOk()->assertSee('Brochure')->assertSee('Gifted')->assertDontSee('sub_alpha');
        $this->get($index.'?q=sub_alp')->assertOk()->assertSee('Shop')->assertDontSee('Brochure');
        $this->get($index.'?q='.urlencode('Legacy Hosting'))->assertOk()->assertSee('Brochure')->assertDontSee('Gifted');
        $this->get($index.'?plan='.$legacy->id)->assertOk()->assertSee('Brochure')->assertDontSee('Shop')->assertDontSee('Gifted');
        $this->get($index.'?plan='.$plan->id.'&payment_method=complimentary')->assertOk()->assertSee('Gifted')->assertDontSee('Shop');
        $this->get($index.'?status=payment_issue&service_type=web-hosting')->assertOk()->assertSee('Brochure')->assertDontSee('Shop');
        $this->get($index.'?status=unknown')->assertSessionHasErrors('status');
    }

    /**
     * A subscription webhook without a recorded Stripe ID is matched by the Aeris identity in its metadata.
     *
     * @return void
     */
    public function test_subscription_webhook_resolves_by_aeris_metadata_when_stripe_id_is_unrecorded(): void
    {
        [$org] = $this->setupPurchase();
        PortalBillingAccount::create(['organization_id' => $org->id, 'stripe_customer_id' => 'cus_123']);
        $record = $this->billedRequest($org, ['slug' => 'shop', 'title' => 'Shop', 'admin_user' => 'admin',
            'admin_email' => 'admin@example.test', 'plan_snapshot' => []], ['billing_status' => 'setup_uncertain', 'payment_method' => 'invoice']);
        $billing = $record->subscription;
        $object = ['id' => 'sub_found', 'object' => 'subscription', 'customer' => 'cus_123', 'status' => 'active',
            'current_period_end' => now()->addMonth()->timestamp, 'metadata' => ['aeris_subscription_id' => (string) $billing->id,
                'aeris_organization_id' => (string) $org->id, 'aeris_service_type' => 'other-service']];
        $event = ['id' => 'evt_meta1', 'type' => 'customer.subscription.updated', 'created' => now()->timestamp, 'livemode' => false,
            'data' => ['object' => $object]];

        $this->webhook($event)->assertOk();
        $this->assertNull($billing->fresh()->stripe_subscription_id);
        $object['metadata']['aeris_service_type'] = $billing->service_type;
        $this->webhook(['id' => 'evt_meta2', 'data' => ['object' => $object]] + $event)->assertOk();
        $this->assertSame('sub_found', $billing->fresh()->stripe_subscription_id);
        $this->assertSame('active', $billing->fresh()->stripe_subscription_status);
    }

    /**
     * Operator sync applies Stripe's scheduled cancellation and clears it once the customer resumes.
     *
     * @return void
     */
    public function test_operator_sync_sets_and_clears_stripe_cancellation_dates(): void
    {
        $this->freezeTime();
        [$org] = $this->setupPurchase();
        PortalBillingAccount::create(['organization_id' => $org->id, 'stripe_customer_id' => 'cus_123']);
        $record = $this->billedRequest($org, ['slug' => 'shop', 'title' => 'Shop', 'admin_user' => 'admin',
            'admin_email' => 'admin@example.test', 'plan_snapshot' => []],
            ['stripe_subscription_id' => 'sub_123', 'billing_status' => 'active', 'payment_method' => 'subscription']);
        $periodEnd = now()->addMonth()->timestamp;
        Http::fake(['api.stripe.com/v1/subscriptions/sub_123' => Http::sequence()
            ->push(['id' => 'sub_123', 'customer' => 'cus_123', 'livemode' => false, 'status' => 'active',
                'cancel_at_period_end' => false, 'cancel_at' => $periodEnd, 'current_period_end' => $periodEnd])
            ->push(['id' => 'sub_123', 'customer' => 'cus_123', 'livemode' => false, 'status' => 'active',
                'cancel_at_period_end' => false, 'cancel_at' => null, 'current_period_end' => $periodEnd])]);
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $sync = route('customer-subscriptions.sync', $record->subscription->id);

        $this->post($sync)->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('status');
        $billing = $record->subscription()->firstOrFail();
        $this->assertSame($periodEnd, $billing->cancellation_effective_at->timestamp);
        $this->assertNotNull($billing->cancellation_requested_at);
        $this->assertSame($periodEnd, $billing->billing_period_end->timestamp);
        $this->assertSame('active', $billing->stripe_subscription_status);
        $this->assertSame(now()->timestamp, $billing->stripe_synced_at->timestamp);
        $this->assertNotNull($record->fresh()->billing_deletion_at);

        $this->post($sync)->assertRedirect()->assertSessionHasNoErrors();
        $billing->refresh();
        $this->assertNull($billing->cancellation_effective_at);
        $this->assertNull($billing->cancellation_requested_at);
        $this->assertSame('active', $billing->billing_status);
        $this->assertNull($record->fresh()->billing_deletion_at);
    }

    /**
     * A failed Stripe sync leaves billing untouched and points operators at both request logs.
     *
     * @return void
     */
    public function test_operator_sync_failure_advises_checking_stripe_logs(): void
    {
        [$org] = $this->setupPurchase();
        $record = $this->billedRequest($org, ['slug' => 'shop', 'title' => 'Shop', 'admin_user' => 'admin',
            'admin_email' => 'admin@example.test', 'plan_snapshot' => []],
            ['stripe_subscription_id' => 'sub_123', 'billing_status' => 'active', 'payment_method' => 'subscription']);
        $gift = $this->billedRequest($org, ['slug' => 'gift', 'title' => 'Gift', 'admin_user' => 'admin',
            'admin_email' => 'admin@example.test', 'plan_snapshot' => []], ['billing_status' => 'active', 'payment_method' => 'complimentary']);
        Http::fake(['api.stripe.com/*' => Http::response(['error' => ['code' => 'resource_missing', 'message' => 'No such subscription.']], 404)]);
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);

        $this->post(route('customer-subscriptions.sync', $record->subscription->id))->assertRedirect()
            ->assertSessionHasErrors(['sync' => Copy::text('pages.customer-portals.subscriptions-sync-failed')]);
        $this->assertStringContainsString('Logs > Stripe', Copy::text('pages.customer-portals.subscriptions-sync-failed'));
        $this->assertNull($record->subscription()->firstOrFail()->stripe_synced_at);
        $this->post(route('customer-subscriptions.sync', $gift->subscription->id))->assertStatus(409);
    }

    /**
     * Signed Stripe invoice events persist overdue state and clear it after confirmed payment.
     *
     * @return void
     */
    public function test_invoice_webhooks_track_overdue_and_recovered_request_billing(): void
    {
        $this->freezeTime();
        [$org] = $this->setupPurchase();
        PortalBillingAccount::create(['organization_id' => $org->id, 'stripe_customer_id' => 'cus_123']);
        $this->createBillingSubscription($org, 'sub_123');
        $record = PortalSiteRequest::where('organization_id', $org->id)->firstOrFail();
        $invoice = ['id' => 'in_test123', 'customer' => 'cus_123', 'subscription' => 'sub_123',
            'amount_due' => 1200, 'currency' => 'usd', 'status' => 'open', 'collection_method' => 'send_invoice',
            'due_date' => now()->subSecond()->timestamp, 'hosted_invoice_url' => 'https://invoice.stripe.com/i/test'];
        $failedEvent = ['id' => 'evt_124', 'type' => 'invoice.payment_failed', 'created' => now()->timestamp,
            'livemode' => false, 'data' => ['object' => $invoice]];

        $record->update(['billing_lease_token' => 'lifecycle-test', 'billing_lease_expires_at' => now()->addMinute()]);
        $this->webhook($failedEvent)->assertStatus(500);
        $this->assertDatabaseMissing('portal_stripe_events', ['event_id' => 'evt_124']);
        $record->update(['billing_lease_token' => null, 'billing_lease_expires_at' => null]);
        $this->webhook($failedEvent)->assertOk();
        $record->refresh();
        $this->assertSame('payment_issue', $record->subscription->billing_status);
        $this->assertSame(now()->addDays(30)->timestamp, $record->billing_deletion_at->timestamp);
        $this->assertSame('in_test123', PortalBillingInvoice::firstOrFail()->stripe_invoice_id);
        $this->assertSame($record->subscription->id, PortalBillingInvoice::firstOrFail()->service_subscription_id);
        $this->webhook($failedEvent)->assertOk();
        $this->assertDatabaseCount('portal_billing_invoices', 1);

        $paidEvent = $failedEvent;
        $paidEvent['id'] = 'evt_125';
        $paidEvent['type'] = 'invoice.paid';
        $paidEvent['created']++;
        $paidEvent['data']['object']['status'] = 'paid';
        $this->webhook($paidEvent)->assertOk();
        $record->refresh();
        $this->assertSame('active', $record->subscription->billing_status);
        $this->assertNull($record->subscription->billing_issue_at);
        $this->assertNull($record->billing_deletion_at);
    }

    /**
     * Scheduled reconciliation detects overdue emailed invoices and clears delinquency after payment.
     *
     * @return void
     */
    public function test_scheduled_billing_reconciliation_tracks_invoice_due_date_and_payment(): void
    {
        $this->freezeTime();
        [$org] = $this->setupPurchase();
        PortalBillingAccount::create(['organization_id' => $org->id, 'stripe_customer_id' => 'cus_123']);
        $this->createBillingSubscription($org, 'sub_123');
        $record = PortalSiteRequest::where('organization_id', $org->id)->firstOrFail();
        $record->subscription->update(['payment_method' => 'invoice']);
        $paid = false;
        Http::fake(function (ClientRequest $request) use (&$paid) {
            if ($request->url() === 'https://api.stripe.com/v1/subscriptions/sub_123') {
                return Http::response(['id' => 'sub_123', 'customer' => 'cus_123', 'livemode' => false,
                    'status' => 'active', 'current_period_end' => now()->addMonth()->timestamp, 'metadata' => []]);
            }
            if (parse_url($request->url(), PHP_URL_PATH) === '/v1/invoices') {
                return Http::response(['data' => [[
                    'id' => 'in_test123', 'customer' => 'cus_123', 'subscription' => 'sub_123',
                    'amount_due' => $paid ? 0 : 1200, 'currency' => 'usd', 'status' => $paid ? 'paid' : 'open',
                    'collection_method' => 'send_invoice', 'due_date' => now()->subSecond()->timestamp,
                    'hosted_invoice_url' => 'https://invoice.stripe.com/i/test',
                ]], 'has_more' => false]);
            }

            return Http::response([], 404);
        });

        app(CustomerBillingLifecycle::class)->reconcile($record->id);
        $record->refresh();
        $this->assertSame('payment_issue', $record->subscription->billing_status);
        $this->assertSame(now()->addDays(30)->timestamp, $record->billing_deletion_at->timestamp);
        $paid = true;
        app(CustomerBillingLifecycle::class)->reconcile($record->id);
        $record->refresh();
        $this->assertSame('active', $record->subscription->billing_status);
        $this->assertNull($record->subscription->billing_issue_at);
        $this->assertNull($record->billing_deletion_at);
        $this->assertSame('paid', PortalBillingInvoice::firstOrFail()->status);
    }

    /**
     * Billing delinquency stops every environment and only restarts those Aeris stopped after recovery.
     *
     * @return void
     */
    public function test_billing_stop_blocks_manual_restart_and_recovers_site_after_payment(): void
    {
        [$org] = $this->setupPurchase();
        $worker = WorkerConnection::firstOrFail();
        $site = $org->sites()->create(['application' => 'meros', 'title' => 'Example', 'slug' => 'example']);
        $site->environments()->create(['name' => 'production', 'worker_site_slug' => 'example',
            'worker_connection_id' => $worker->id, 'worker_claim_confirmed' => true,
            'status' => 'ready', 'url' => 'https://example.test', 'port' => 12345]);
        $record = $this->billedRequest($org, ['site_id' => $site->id,
            'slug' => 'example', 'title' => 'Example', 'admin_user' => 'admin', 'admin_email' => 'admin@example.test',
            'plan_snapshot' => [], 'status' => 'submitted', 'billing_deletion_at' => now()->addDays(30)],
            ['stripe_subscription_id' => 'sub_123', 'billing_status' => 'payment_issue', 'billing_issue_at' => now()]);
        Http::fake(function (ClientRequest $request) {
            $status = str_ends_with($request->url(), '/stop') ? 'stopped' : 'ready';

            return Http::response(['application' => 'meros', 'slug' => 'example', 'title' => 'Example', 'port' => 12345,
                'url' => 'https://example.test', 'status' => $status, 'error' => null]);
        });

        app(CustomerSiteLifecycle::class)->process($record->id);
        $environment = $site->environments()->firstOrFail();
        $this->assertSame('stopped', $environment->status);
        $this->assertTrue($record->fresh()->billing_stopped_at->isToday());
        $this->assertSame('payment_issue', $record->fresh()->billing_stop_reason);
        $org->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->post(route('organizations.sites.lifecycle', [$org->id, $site->id]), ['action' => 'start'])->assertStatus(409);
        $this->post(route('organizations.sites.environments.lifecycle', [$org->id, $site->id, $environment->id]),
            ['action' => 'start'])->assertStatus(409);
        try {
            app(CustomerBillingGate::class)->assertCanStart($site->id);
            $this->fail('A billing-stopped site must not be restarted manually.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }

        $record->update(['billing_deletion_at' => null]);
        $record->subscription->update(['billing_issue_at' => null, 'billing_status' => 'active']);
        app(CustomerSiteLifecycle::class)->process($record->id);
        $this->assertSame('ready', $environment->fresh()->status);
        $this->assertNull($record->fresh()->billing_stopped_environments);
        app(CustomerBillingGate::class)->assertCanStart($site->id);
        Http::assertSentCount(2);
    }

    /**
     * Billing retention deletes worker environments before removing the site and local references.
     *
     * @return void
     */
    public function test_billing_retention_deletes_worker_site_after_configured_deadline(): void
    {
        [$org] = $this->setupPurchase();
        $worker = WorkerConnection::firstOrFail();
        $site = $org->sites()->create(['application' => 'meros', 'title' => 'Expired', 'slug' => 'expired']);
        $site->environments()->create(['name' => 'production', 'worker_site_slug' => 'expired',
            'worker_connection_id' => $worker->id, 'worker_claim_confirmed' => true,
            'status' => 'stopped', 'url' => 'https://expired.test', 'port' => 12345]);
        $record = $this->billedRequest($org, ['site_id' => $site->id,
            'slug' => 'expired', 'title' => 'Expired', 'admin_user' => 'admin', 'admin_email' => 'admin@example.test',
            'plan_snapshot' => [], 'status' => 'submitted',
            'billing_deletion_at' => now()->subDay(), 'billing_stopped_at' => now()->subDays(31),
            'billing_stop_reason' => 'payment_issue', 'billing_stopped_environments' => []],
            ['stripe_subscription_id' => 'sub_expired', 'billing_status' => 'payment_issue', 'billing_issue_at' => now()->subDays(31)]);
        Http::fake(['*' => Http::response(['status' => 'deleted'])]);

        app(CustomerSiteLifecycle::class)->process($record->id);

        $this->assertSame('deleted', $record->subscription()->firstOrFail()->billing_status);
        $this->assertNull($record->fresh()->site_id);
        $this->assertNull(Site::find($site->id));
        Http::assertSent(fn (ClientRequest $request) => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/v1/sites/expired'));
    }

    /**
     * Each organization gets its own Stripe customer built from its billing contact or the purchaser.
     *
     * @return void
     */
    public function test_each_organization_gets_its_own_stripe_customer_from_its_billing_contact(): void
    {
        [$first, $plan] = $this->setupPurchase();
        $customer = auth('customer')->user();
        $customer->update(['name' => 'Taylor Example']);
        $second = Organization::create(['name' => 'Second Business', 'slug' => 'second-business']);
        $second->forceFill(['billing_name' => 'Accounts Team', 'billing_email' => 'accounts@example.test',
            'billing_address_line1' => '1 High Street', 'billing_city' => 'London', 'billing_postal_code' => 'N1 1AA',
            'billing_country' => 'GB', 'billing_contact_updated_at' => now()])->save();
        PortalMembership::create(['organization_id' => $second->id, 'portal_user_id' => $customer->id, 'role' => 'owner']);
        $longName = str_repeat('A', 151);
        $third = Organization::create(['name' => $longName, 'slug' => 'long-business']);
        PortalMembership::create(['organization_id' => $third->id, 'portal_user_id' => $customer->id, 'role' => 'owner']);
        $plan->forceFill(['stripe_product_id' => 'prod_plan', 'stripe_monthly_price_id' => 'price_plan', 'stripe_livemode' => false])->save();
        $customerCount = 0;
        $sessionCount = 0;
        Http::fake(function (ClientRequest $request) use (&$customerCount, &$sessionCount) {
            $url = $request->url();
            if (str_ends_with($url, '/v1/worker')) {
                return Http::response(['service' => 'aeris-worker', 'api_version' => '1',
                    'resources' => $this->poolWorkerCapacity() + ['resource_holds_supported' => true]]);
            }
            if (str_ends_with($url, '/v1/resource-holds')) {
                return Http::response(['id' => $request['id'], 'root_slug' => $request['root_slug'],
                    'environments' => $request['environments'], 'expires_at' => now()->addHour()->toIso8601String()], 201);
            }
            if (str_ends_with($url, '/v1/customers')) {
                $customerCount++;

                return Http::response(['id' => 'cus_'.$customerCount]);
            }
            if (str_ends_with($url, '/v1/checkout/sessions')) {
                $sessionCount++;
                $id = 'cs_test_'.$sessionCount;

                return Http::response(array_replace($this->checkoutResponse($request), [
                    'id' => $id, 'customer' => $request['customer'], 'url' => 'https://checkout.stripe.com/c/pay/'.$id,
                ]));
            }
            if (str_ends_with($url, '/v1/worker/runtime-default')) {
                return Http::response(['release' => $this->workerRuntimeCandidate()]);
            }
            $this->fail('Unexpected HTTP request: '.$url);
        });

        foreach ([[$first, 'first-site'], [$second, 'second-site'], [$third, 'third-site'], [$first, 'fourth-site']] as [$org, $slug]) {
            $this->post("/customer/organizations/{$org->id}/checkout", array_replace($this->input($plan), ['slug' => $slug]))
                ->assertRedirect();
        }

        $requests = Http::recorded(fn (ClientRequest $request) => $request->url() === 'https://api.stripe.com/v1/customers')->values();
        $this->assertCount(3, $requests);
        $this->assertSame(['Taylor Example', 'Accounts Team', 'Taylor Example'], $requests->map(fn ($pair) => $pair[0]['name'])->all());
        $this->assertSame(['customer@example.test', 'accounts@example.test', 'customer@example.test'], $requests->map(fn ($pair) => $pair[0]['email'])->all());
        $this->assertSame('Alpha', $requests[0][0]['business_name']);
        $this->assertArrayNotHasKey('address', $requests[0][0]->data());
        $this->assertSame(['line1' => '1 High Street', 'city' => 'London', 'postal_code' => 'N1 1AA', 'country' => 'GB'],
            array_filter($requests[1][0]['address']));
        $this->assertSame((string) $second->id, $requests[1][0]['metadata']['aeris_organization_id']);
        $this->assertArrayNotHasKey('business_name', $requests[2][0]->data());
        $this->assertStringStartsWith('Organization: AAAA', $requests[2][0]['description']);
        foreach ([[$first, 'cus_1'], [$second, 'cus_2'], [$third, 'cus_3']] as [$org, $id]) {
            $this->assertSame($id, PortalBillingAccount::where('organization_id', $org->id)->firstOrFail()->stripe_customer_id);
        }
        $this->assertSame(['cus_1', 'cus_2', 'cus_3', 'cus_1'], Http::recorded(
            fn (ClientRequest $request) => str_ends_with($request->url(), '/v1/checkout/sessions')
        )->map(fn ($pair) => $pair[0]['customer'])->values()->all());
        $session = Http::recorded(fn (ClientRequest $request) => str_ends_with($request->url(), '/v1/checkout/sessions'))->first()[0];
        $this->assertSame([['quantity' => '1', 'price' => 'price_plan']], array_map(fn ($line) => array_map('strval', $line), $session['line_items']));
        $this->assertSame('Alpha — Example', $session['subscription_data']['description']);
        $this->assertSame((string) $plan->id, $session['subscription_data']['metadata']['aeris_plan_id']);
        $first->refresh();
        $this->assertSame(['Taylor Example', 'customer@example.test'], [$first->billing_name, $first->billing_email]);
        $this->assertNotNull($first->billing_contact_synced_at);
        $this->get("/customer/organizations/{$first->id}/billing")->assertOk()
            ->assertDontSee('shared across organizations')->assertSee('Taylor Example');
    }

    /**
     * Both invoice views distinguish overdue emailed invoices from other invoices.
     *
     * @return void
     */
    public function test_invoice_views_show_overdue_only_for_open_emailed_invoices_past_the_due_date(): void
    {
        $this->freezeTime();
        [$org] = $this->setupPurchase();
        $this->setGlobalInvoiceCopy();
        PortalBillingAccount::create(['organization_id' => $org->id, 'stripe_customer_id' => 'cus_123']);
        $this->createBillingSubscription($org, 'sub_123');
        $invoices = [];
        foreach ([
            ['overdue', 'open', 'send_invoice', now()->subSecond()->timestamp],
            ['due-now', 'open', 'send_invoice', now()->timestamp],
            ['future', 'open', 'send_invoice', now()->addDay()->timestamp],
            ['paid', 'paid', 'send_invoice', now()->subDay()->timestamp],
            ['card', 'open', 'charge_automatically', now()->subDay()->timestamp],
            ['missing', 'open', 'send_invoice', null],
        ] as [$id, $status, $method, $due]) {
            $invoices[] = ['id' => 'in_'.$id, 'number' => strtoupper($id), 'customer' => 'cus_123',
                'subscription' => 'sub_123', 'amount_due' => 1200, 'currency' => 'usd', 'status' => $status, 'collection_method' => $method,
                'due_date' => $due, 'created' => 1];
        }
        Http::fake(['api.stripe.com/v1/invoices*' => Http::response(['data' => $invoices, 'has_more' => false])]);

        foreach (["/customer/organizations/{$org->id}/billing", route('customer.invoices.index')] as $url) {
            $response = $this->get($url)->assertOk()
                ->assertSeeInOrder(['OVERDUE', 'Overdue', 'DUE-NOW', 'open', 'FUTURE', 'open',
                    'PAID', 'paid', 'CARD', 'open', 'MISSING', 'open']);
            $this->assertSame(1, substr_count($response->getContent(), 'Overdue'));
        }
    }

    /**
     * A malformed successful invoice response is not an empty invoice list.
     *
     * @return void
     */
    public function test_malformed_invoice_list_shows_an_explicit_load_error(): void
    {
        [$org] = $this->setupPurchase();
        PortalBillingAccount::create(['organization_id' => $org->id, 'stripe_customer_id' => 'cus_123']);
        Http::fake(['api.stripe.com/v1/invoices*' => Http::sequence()
            ->push([])->push(['data' => null])->push(['data' => 'invalid'])
            ->push(['data' => ['unexpected' => []]])->push('{"data":{}}')->push(['data' => []])]);
        for ($i = 0; $i < 5; $i++) {
            $this->get("/customer/organizations/{$org->id}/billing")->assertOk()
                ->assertSee('Invoices could not be loaded')->assertDontSee('No invoices available.');
        }
        $this->get("/customer/organizations/{$org->id}/billing")->assertOk()
            ->assertDontSee('Invoices could not be loaded')->assertSee('No invoices available.');
    }

    /**
     * Global invoices follow Stripe pagination and include only accessible owner organizations.
     *
     * @return void
     */
    public function test_global_invoices_paginate_all_owned_organizations_without_leaking_others(): void
    {
        [$firstOrganization] = $this->setupPurchase();
        $customer = auth('customer')->user();
        $secondOrganization = Organization::create(['name' => 'Beta', 'slug' => 'beta']);
        PortalMembership::create(['organization_id' => $secondOrganization->id, 'portal_user_id' => $customer->id, 'role' => 'owner']);
        $readerOrganization = Organization::create(['name' => 'Reader organization', 'slug' => 'reader-organization']);
        PortalMembership::create(['organization_id' => $readerOrganization->id, 'portal_user_id' => $customer->id, 'role' => 'reader']);
        $restrictedOrganization = Organization::create(['name' => 'Restricted organization', 'slug' => 'restricted-organization']);
        $restrictedOrganization->forceFill(['require_customer_mfa' => true])->saveOrFail();
        PortalMembership::create(['organization_id' => $restrictedOrganization->id, 'portal_user_id' => $customer->id, 'role' => 'owner']);
        PortalBillingAccount::create(['organization_id' => $firstOrganization->id, 'stripe_customer_id' => 'cus_alpha']);
        PortalBillingAccount::create(['organization_id' => $secondOrganization->id, 'stripe_customer_id' => 'cus_beta']);
        PortalBillingAccount::create(['organization_id' => $readerOrganization->id, 'stripe_customer_id' => 'cus_reader']);
        PortalBillingAccount::create(['organization_id' => $restrictedOrganization->id, 'stripe_customer_id' => 'cus_restricted']);
        $this->createBillingSubscription($firstOrganization, 'sub_alpha');
        $this->createBillingSubscription($secondOrganization, 'sub_beta');
        Http::fake(function (ClientRequest $request) {
            $customerId = $request['customer'];
            if ($customerId === 'cus_alpha') {
                if (($request['starting_after'] ?? null) === 'in_100') {
                    return Http::response(['data' => [[
                        'id' => 'in_101', 'number' => 'INV-101', 'customer' => 'cus_alpha', 'amount_due' => 1010,
                        'subscription' => 'sub_alpha', 'currency' => 'usd', 'status' => 'paid', 'created' => 101,
                    ]], 'has_more' => false]);
                }

                $data = [];
                for ($i = 1; $i <= 100; $i++) {
                    $data[] = ['id' => "in_$i", 'number' => "INV-$i", 'customer' => 'cus_alpha',
                        'subscription' => 'sub_alpha', 'amount_due' => $i * 10, 'currency' => 'usd', 'status' => 'paid', 'created' => $i];
                }

                return Http::response(['data' => $data, 'has_more' => true]);
            }
            if ($customerId === 'cus_beta') {
                return Http::response(['data' => [[
                    'id' => 'in_beta', 'number' => 'INV-BETA', 'customer' => 'cus_beta', 'amount_due' => 900,
                    'subscription' => 'sub_beta', 'currency' => 'usd', 'status' => 'open', 'created' => 0,
                ]], 'has_more' => false]);
            }

            return Http::response(['data' => [], 'has_more' => false]);
        });
        $this->setGlobalInvoiceCopy();

        $this->get(route('customer.invoices.index', ['page' => 1]))->assertOk()->assertSee('INV-101')
            ->assertDontSee('Reader organization')->assertDontSee('Restricted organization');
        $this->get(route('customer.invoices.index', ['page' => 5]))->assertOk()->assertSee('INV-BETA')->assertSee('INV-1')->assertSee('Beta');
        Http::assertSentCount(6);
        Http::assertNotSent(fn (ClientRequest $request) => in_array($request['customer'], ['cus_reader', 'cus_restricted'], true));
    }

    /**
     * A failed organization's invoices do not hide successful organizations or expose provider errors.
     *
     * @return void
     */
    public function test_global_invoice_errors_are_isolated_per_organization(): void
    {
        [$failedOrganization] = $this->setupPurchase();
        $customer = auth('customer')->user();
        $workingOrganization = Organization::create(['name' => 'Working organization', 'slug' => 'working-organization']);
        PortalMembership::create(['organization_id' => $workingOrganization->id, 'portal_user_id' => $customer->id, 'role' => 'owner']);
        PortalBillingAccount::create(['organization_id' => $failedOrganization->id, 'stripe_customer_id' => 'cus_failed']);
        PortalBillingAccount::create(['organization_id' => $workingOrganization->id, 'stripe_customer_id' => 'cus_working']);
        $this->createBillingSubscription($failedOrganization, 'sub_failed');
        $this->createBillingSubscription($workingOrganization, 'sub_working');
        Http::fake(function (ClientRequest $request) {
            if ($request['customer'] === 'cus_failed') {
                return Http::response(['error' => ['message' => 'secret provider details']], 503);
            }

            return Http::response(['data' => [[
                'id' => 'in_working', 'number' => 'INV-WORKING', 'customer' => 'cus_working',
                'subscription' => 'sub_working', 'amount_due' => 0, 'currency' => 'usd', 'status' => 'paid', 'created' => 1,
            ]], 'has_more' => false]);
        });
        $this->setGlobalInvoiceCopy();

        $this->get(route('customer.invoices.index'))->assertOk()->assertSee('Some invoices could not be loaded.')
            ->assertSee('Alpha')->assertSee('Invoices could not be loaded. Try again later.')->assertSee('Working organization')
            ->assertSee('INV-WORKING')->assertDontSee('secret provider details');
        Http::assertSentCount(2);
    }

    /**
     * A new key may rotate only after confirming an existing Stripe customer.
     *
     * @return void
     */
    public function test_stripe_key_rotation_verifies_the_existing_billing_customer(): void
    {
        [$org] = $this->setupPurchase();
        PortalBillingAccount::create(['organization_id' => $org->id, 'stripe_customer_id' => 'cus_123']);
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        Http::preventStrayRequests();
        Http::fake(['https://api.stripe.com/v1/customers/cus_123' => Http::response([
            'object' => 'customer', 'id' => 'cus_123', 'livemode' => false,
        ])]);
        $this->put('/settings/integrations/stripe', ['secret_key' => 'sk_test_rotated'])
            ->assertSessionHasNoErrors()->assertSessionMissing('_old_input.secret_key');
        Http::assertSent(fn (ClientRequest $request) => $request->method() === 'GET'
            && $request->url() === 'https://api.stripe.com/v1/customers/cus_123'
            && $request->hasHeader('Authorization', 'Bearer sk_test_rotated'));
        $this->assertSame('sk_test_rotated', Integration::where('provider', 'stripe')->firstOrFail()->credentials['secret_key']);
    }

    /**
     * Different realms, wrong customers and failed lookups do not replace keys.
     *
     * @return void
     */
    public function test_stripe_key_rotation_rejects_unconfirmed_accounts_and_realms(): void
    {
        [$org] = $this->setupPurchase();
        PortalBillingAccount::create(['organization_id' => $org->id, 'stripe_customer_id' => 'cus_123']);
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        Http::preventStrayRequests();
        Http::fake(['https://api.stripe.com/v1/customers/cus_123' => Http::sequence()
            ->push(['object' => 'customer', 'id' => 'cus_other', 'livemode' => false])
            ->push([], 404)->push('', 302, ['Location' => 'https://example.test/'])]);
        foreach (['sk_test_other', 'sk_test_missing', 'sk_test_redirect', 'sk_live_other'] as $candidate) {
            $this->put('/settings/integrations/stripe', ['secret_key' => $candidate])
                ->assertSessionHasErrors('secret_key')->assertSessionMissing('_old_input.secret_key');
            $this->assertSame('sk_test_123', Integration::where('provider', 'stripe')->firstOrFail()->credentials['secret_key']);
        }
        Http::assertSentCount(3);
    }

    /**
     * Network failures leave credentials unchanged, while unchanged keys need no lookup.
     *
     * @return void
     */
    public function test_stripe_key_rotation_fails_closed_when_stripe_is_unreachable(): void
    {
        [$org] = $this->setupPurchase();
        PortalBillingAccount::create(['organization_id' => $org->id, 'stripe_customer_id' => 'cus_123']);
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $attempts = 0;
        Http::fake(function () use (&$attempts) {
            $attempts++;
            throw new ConnectionException('private provider details');
        });
        $this->put('/settings/integrations/stripe', ['secret_key' => 'sk_test_candidate'])
            ->assertSessionHasErrors('secret_key')->assertSessionMissing('_old_input.secret_key');
        $this->assertSame('sk_test_123', Integration::where('provider', 'stripe')->firstOrFail()->credentials['secret_key']);
        $this->put('/settings/integrations/stripe', ['secret_key' => 'sk_test_123', 'webhook_secret' => 'whsec_new'])
            ->assertSessionHasNoErrors();
        $this->assertSame('whsec_new', Integration::where('provider', 'stripe')->firstOrFail()->credentials['webhook_secret']);
        $this->assertSame(1, $attempts);
    }

    /**
     * Unpaid checkout expiry releases capacity; a later paid event is flagged for refund.
     *
     * @return void
     */
    public function test_expired_checkout_releases_hold_and_late_payment_requires_refund(): void
    {
        [$org, $plan] = $this->setupPurchase();
        $terms = $plan->snapshot() + ['price' => 1200, 'period' => 'monthly'];
        $record = PortalSiteRequest::create(['application' => 'meros', 'organization_id' => $org->id, 'portal_plan_id' => $plan->id,
            'slug' => 'example', 'title' => 'Example', 'admin_user' => 'admin', 'admin_email' => 'admin@example.test',
            'plan_snapshot' => $terms, 'status' => 'checkout']);
        $purchase = PortalPurchase::create(['reference' => str_repeat('b', 32), 'hold_id' => str_repeat('a', 32),
            'organization_id' => $org->id, 'portal_site_request_id' => $record->id,
            'worker_connection_id' => WorkerConnection::firstOrFail()->id, 'reserved_slug' => 'example',
            'hold_environments' => ['production' => ['slug' => 'example', 'resources' => $terms['environments']['production']['allocation']]],
            'stripe_customer_id' => 'cus_123', 'checkout_session_id' => 'cs_test_123',
            'checkout_expires_at' => now()->addMinutes(5), 'hold_expires_at' => now()->addMinutes(20),
            'admin_password' => 'example-password', 'state' => 'checkout']);
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->get(route('customer-orders.index'))->assertOk()
            ->assertSee('<a href="'.route('customer-orders.show', $purchase->id).'">Example</a>', false)
            ->assertSee('<a href="'.route('organizations.show', $org->id).'">'.$org->name.'</a>', false)
            ->assertSee('<a href="'.route('customer-plans.edit', $plan->id).'">'.$plan->name.'</a>', false);
        $this->get(route('customer-orders.show', $purchase->id))->assertOk()->assertSee(route('customer-orders.cancel', $purchase->id));
        Http::fake(function (ClientRequest $request) use ($purchase) {
            if (str_ends_with($request->url(), '/v1/checkout/sessions/cs_test_123') && $request->method() === 'GET') {
                return Http::response(['status' => 'open', 'payment_status' => 'unpaid',
                    'customer' => 'cus_123', 'client_reference_id' => $purchase->reference]);
            }
            if (str_ends_with($request->url(), '/v1/checkout/sessions/cs_test_123/expire')) {
                return Http::response(['status' => 'expired']);
            }
            if (str_contains($request->url(), '/v1/resource-holds/') && $request->method() === 'DELETE') {
                return Http::response(null, 204);
            }
            if (str_ends_with($request->url(), '/v1/worker/runtime-default')) {
                return Http::response(['release' => $this->workerRuntimeCandidate()]);
            }
            $this->fail('Unexpected HTTP request: '.$request->url());
        });
        $this->post(route('customer-orders.cancel', $purchase->id))->assertSessionHasNoErrors();
        $purchase->refresh();
        $this->assertSame('cancelled', $purchase->state);
        $this->assertNull($purchase->admin_password);
        $this->assertNull($purchase->reserved_slug);
        $this->webhook($this->event($purchase))->assertOk();
        $purchase->refresh();
        $this->assertSame('refund_required', $purchase->state);
        $this->assertSame('recovery_required', $purchase->siteRequest->status);
        $this->assertStringContainsString('refund', $purchase->recovery_note);
        $this->post(route('customer-orders.cancel', $purchase->id))->assertStatus(409);
    }

    /**
     * Only an owner can cancel an unavailable order without an outstanding hold.
     *
     * @return void
     */
    public function test_owner_can_cancel_an_unavailable_order(): void
    {
        [$org, $plan] = $this->setupPurchase();
        $this->reserveSiteSlot($org, $plan);
        $purchase = PortalPurchase::firstOrFail();
        $purchase->update(['checkout_url' => 'https://checkout.stripe.com/c/pay/cs_test_123', 'checkout_expires_at' => now()->addMinutes(10)]);
        $this->get(route('customer.billing.show', $org->id))->assertOk()
            ->assertSee(route('customer.checkout.show', [$org->id, $purchase->id]))
            ->assertSee('aria-label="Resume checkout: Existing"', false)->assertSee('href="#icon-open-site"', false);
        $purchase->update(['state' => 'unavailable', 'reserved_slug' => null]);
        $reader = PortalUser::create(['name' => 'Reader', 'email' => 'reader@example.test', 'password' => 'customer-password']);
        $reader->forceFill(['email_verified_at' => now()])->saveOrFail();
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $reader->id, 'role' => 'reader']);
        $this->actingAs($reader, 'customer')->withSession(['customer_password_version' => hash_hmac('sha256', $reader->password, config('app.key'))]);
        $url = route('customer.checkout.cancel', [$org->id, $purchase->id]);
        $this->post($url)->assertForbidden();
        $this->assertSame('unavailable', $purchase->fresh()->state);
        $owner = PortalUser::where('email', 'customer@example.test')->firstOrFail();
        $this->actingAs($owner, 'customer')->withSession(['customer_password_version' => hash_hmac('sha256', $owner->password, config('app.key'))]);
        $this->get(route('customer.billing.show', $org->id))->assertOk()->assertSee($url)
            ->assertSee('aria-label="Cancel order: Existing"', false)->assertSee('href="#icon-delete"', false);
        $this->post($url)->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $purchase->fresh()->state);
        $this->assertSame('cancelled', $purchase->siteRequest->fresh()->status);
    }

    /**
     * A retry uses current terms and keeps the previous checkout for late payment recovery.
     *
     * @return void
     */
    public function test_owner_retries_an_expired_checkout_with_current_plan_terms(): void
    {
        [$org, $plan] = $this->setupPurchase();
        $this->reserveSiteSlot($org, $plan);
        $previous = PortalPurchase::firstOrFail();
        $previous->siteRequest->update(['plan_snapshot' => $plan->snapshot() + ['price' => 1200, 'period' => 'monthly']]);
        $previous->update(['state' => 'released', 'reserved_slug' => null, 'stripe_customer_id' => 'cus_123', 'checkout_session_id' => 'cs_test_old']);
        PortalBillingAccount::create(['organization_id' => $org->id, 'stripe_customer_id' => 'cus_123']);
        $plan->update(['monthly_price' => 1800]);
        $retryUrl = route('customer.checkout.retry', [$org->id, $previous->id]);
        $this->get(route('customer.billing.show', $org->id))->assertOk()->assertSee('Awaiting payment')->assertSee($retryUrl)
            ->assertSee('aria-label="Start checkout again: Existing"', false)->assertSee('href="#icon-refresh"', false);
        $this->get($retryUrl)->assertOk()->assertSee('Review the current plan and price')->assertSee('name="retry_of_purchase_id"', false)
            ->assertSee($plan->checkoutTermsToken($plan->snapshot()), false);
        $held = null;
        Http::fake(function (ClientRequest $request) use (&$held, $previous) {
            $url = $request->url();
            if (str_ends_with($url, '/v1/checkout/sessions/cs_test_old')) {
                return Http::response(['id' => 'cs_test_old', 'client_reference_id' => $previous->reference, 'customer' => 'cus_123',
                    'mode' => 'subscription', 'status' => 'expired', 'payment_status' => 'unpaid']);
            }
            if (str_ends_with($url, '/v1/worker')) {
                return Http::response(['service' => 'aeris-worker', 'api_version' => '1',
                    'resources' => $this->poolWorkerCapacity() + ['resource_holds_supported' => true]]);
            }
            if (str_ends_with($url, '/v1/resource-holds') && $request->method() === 'POST') {
                $held = ['id' => $request['id'], 'root_slug' => $request['root_slug'], 'environments' => $request['environments'],
                    'expires_at' => now()->addHour()->toIso8601String()];

                return Http::response($held, 201);
            }
            if (str_ends_with($url, '/v1/checkout/sessions')) {
                $this->assertSame(1800, $request['line_items'][0]['price_data']['unit_amount']);

                return Http::response(array_replace($this->checkoutResponse($request), ['amount_total' => 1800]));
            }
            if (str_ends_with($url, '/v1/worker/runtime-default')) {
                return Http::response(['release' => $this->workerRuntimeCandidate()]);
            }
            $this->fail('Unexpected HTTP request: '.$url);
        });
        $input = array_replace($this->input($plan), ['slug' => 'existing', 'title' => 'Existing', 'retry_of_purchase_id' => $previous->id,
            'retry_terms_token' => $plan->checkoutTermsToken($plan->snapshot())]);
        $this->post(route('customer.checkout.store', $org->id), $input)->assertRedirect('https://checkout.stripe.com/c/pay/cs_test_123');
        $new = PortalPurchase::where('retry_of_purchase_id', $previous->id)->firstOrFail();
        $this->assertSame('superseded', $previous->fresh()->state);
        $this->assertSame(1200, $previous->siteRequest->fresh()->plan_snapshot['price']);
        $this->assertSame(1800, $new->siteRequest->plan_snapshot['price']);
        $this->post(route('customer.checkout.store', $org->id), $input)->assertSessionHasErrors('checkout');
        $event = $this->event($previous);
        $event['data']['object']['id'] = 'cs_test_old';
        $this->webhook($event)->assertOk();
        $this->assertSame('refund_required', $previous->fresh()->state);
    }

    /**
     * A checkout with a possible pending payment cannot be retried.
     *
     * @return void
     */
    public function test_retry_refuses_a_checkout_with_an_unresolved_payment(): void
    {
        [$org, $plan] = $this->setupPurchase();
        $this->reserveSiteSlot($org, $plan);
        $previous = PortalPurchase::firstOrFail();
        $previous->update(['state' => 'released', 'reserved_slug' => null, 'stripe_customer_id' => 'cus_123', 'checkout_session_id' => 'cs_test_old']);
        Http::fake(['*/v1/checkout/sessions/cs_test_old' => Http::response(['id' => 'cs_test_old',
            'client_reference_id' => $previous->reference, 'customer' => 'cus_123', 'mode' => 'subscription',
            'status' => 'complete', 'payment_status' => 'unpaid'])]);
        $input = array_replace($this->input($plan), ['slug' => 'existing', 'title' => 'Existing', 'retry_of_purchase_id' => $previous->id,
            'retry_terms_token' => $plan->checkoutTermsToken($plan->snapshot())]);
        $this->post(route('customer.checkout.store', $org->id), $input)->assertSessionHasErrors('checkout');
        $this->assertSame('released', $previous->fresh()->state);
        $this->assertDatabaseCount('portal_purchases', 1);
    }

    /**
     * A changed plan requires the owner to review its current terms before retrying.
     *
     * @return void
     */
    public function test_retry_rejects_plan_terms_changed_after_review(): void
    {
        [$org, $plan] = $this->setupPurchase();
        $this->reserveSiteSlot($org, $plan);
        $previous = PortalPurchase::firstOrFail();
        $previous->update(['state' => 'unavailable', 'reserved_slug' => null]);
        $token = $plan->checkoutTermsToken($plan->snapshot());
        $plan->update(['monthly_price' => 1800]);
        Http::fake();
        $input = array_replace($this->input($plan), ['slug' => 'existing', 'title' => 'Existing',
            'retry_of_purchase_id' => $previous->id, 'retry_terms_token' => $token]);

        $this->post(route('customer.checkout.store', $org->id), $input)->assertSessionHasErrors('plan');
        $this->assertSame('unavailable', $previous->fresh()->state);
        $this->assertDatabaseCount('portal_purchases', 1);
        Http::assertNothingSent();
    }

    /**
     * A checkout with unknown creation outcome requires reconciliation instead of retrying.
     *
     * @return void
     */
    public function test_retry_refuses_an_unconfirmed_checkout_session(): void
    {
        [$org, $plan] = $this->setupPurchase();
        $this->reserveSiteSlot($org, $plan);
        $previous = PortalPurchase::firstOrFail();
        $previous->update(['state' => 'released', 'reserved_slug' => null, 'stripe_customer_id' => 'cus_123']);
        Http::fake();
        $input = array_replace($this->input($plan), ['slug' => 'existing', 'title' => 'Existing',
            'retry_of_purchase_id' => $previous->id, 'retry_terms_token' => $plan->checkoutTermsToken($plan->snapshot())]);

        $this->post(route('customer.checkout.store', $org->id), $input)->assertSessionHasErrors('checkout');
        $this->assertSame('released', $previous->fresh()->state);
        $this->assertDatabaseCount('portal_purchases', 1);
        Http::assertNothingSent();
    }

    /**
     * Retry actions cannot cross organization or role boundaries.
     *
     * @return void
     */
    public function test_retry_is_limited_to_the_owning_organization_owner(): void
    {
        [$org, $plan] = $this->setupPurchase();
        $this->reserveSiteSlot($org, $plan);
        $previous = PortalPurchase::firstOrFail();
        $previous->update(['state' => 'unavailable', 'reserved_slug' => null]);
        $reader = PortalUser::create(['name' => 'Reader', 'email' => 'reader@example.test', 'password' => 'customer-password']);
        $reader->forceFill(['email_verified_at' => now()])->saveOrFail();
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $reader->id, 'role' => 'reader']);
        $this->actingAs($reader, 'customer')->withSession(['customer_password_version' => hash_hmac('sha256', $reader->password, config('app.key'))]);
        $this->get(route('customer.checkout.retry', [$org->id, $previous->id]))->assertForbidden();
        $input = array_replace($this->input($plan), ['slug' => 'existing', 'title' => 'Existing',
            'retry_of_purchase_id' => $previous->id, 'retry_terms_token' => $plan->checkoutTermsToken($plan->snapshot())]);
        $this->post(route('customer.checkout.store', $org->id), $input)->assertForbidden();
        $owner = PortalUser::where('email', 'customer@example.test')->firstOrFail();
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        PortalMembership::create(['organization_id' => $other->id, 'portal_user_id' => $owner->id, 'role' => 'owner']);
        $this->actingAs($owner, 'customer')->withSession(['customer_password_version' => hash_hmac('sha256', $owner->password, config('app.key'))]);
        $this->get(route('customer.checkout.retry', [$other->id, $previous->id]))->assertNotFound();
        $this->post(route('customer.checkout.store', $other->id), $input)->assertNotFound();
        $this->assertSame('unavailable', $previous->fresh()->state);
        $this->assertDatabaseCount('portal_purchases', 1);
    }

    /**
     * Reserve a checkout slot, optionally already represented by a retained site.
     *
     * @param  Organization  $organization  Owning organization.
     * @param  PortalPlan  $plan  Selected plan.
     * @param  string|null  $siteId  Retained site ULID.
     * @return void
     */
    private function reserveSiteSlot(Organization $organization, PortalPlan $plan, ?string $siteId = null): void
    {
        $record = PortalSiteRequest::create(['application' => 'meros', 'organization_id' => $organization->id, 'portal_plan_id' => $plan->id,
            'slug' => 'existing', 'title' => 'Existing', 'admin_user' => 'admin', 'admin_email' => 'admin@example.test',
            'plan_snapshot' => $plan->snapshot(), 'status' => 'checkout', 'site_id' => $siteId]);
        PortalPurchase::create(['organization_id' => $organization->id, 'portal_site_request_id' => $record->id,
            'reference' => str_repeat('c', 32), 'hold_id' => str_repeat('d', 32), 'reserved_slug' => 'existing',
            'hold_environments' => [], 'state' => $siteId === null ? 'checkout' : 'waiting_root']);
    }

    /**
     * Associate an organization's invoice tests with an owned Stripe subscription.
     *
     * @param  Organization  $organization  Invoice owner.
     * @param  string  $subscriptionId  Stripe subscription ID.
     * @return void
     */
    private function createBillingSubscription(Organization $organization, string $subscriptionId): void
    {
        $this->billedRequest($organization, ['slug' => 'billing-'.$organization->id, 'title' => 'Billing test',
            'admin_user' => 'admin', 'admin_email' => 'admin@example.test', 'plan_snapshot' => []],
            ['stripe_subscription_id' => $subscriptionId]);
    }

    /**
     * Create a plan-linked order and set billing state on the service subscription it opens.
     *
     * @param  Organization  $organization  Subscribing organization.
     * @param  array<string, mixed>  $attributes  Order attributes.
     * @param  array<string, mixed>  $billing  Service subscription billing state.
     * @return PortalSiteRequest
     */
    private function billedRequest(Organization $organization, array $attributes, array $billing): PortalSiteRequest
    {
        $request = PortalSiteRequest::create($attributes + ['application' => 'meros', 'organization_id' => $organization->id,
            'portal_plan_id' => PortalPlan::query()->orderBy('id')->value('id')]);
        $request->subscription->update($billing);

        return $request->refresh();
    }

    /**
     * Create an isolated purchase-enabled customer organization.
     *
     * @return array{Organization, PortalPlan}
     */
    /**
     * Configure localized invoice copy for rendering in focused feature tests.
     *
     * @return void
     */
    private function setGlobalInvoiceCopy(): void
    {
        config([
            'aeris-copy.pages.customer-portals.invoices-title' => 'Invoices',
            'aeris-copy.pages.customer-portals.invoices-breadcrumb-label' => 'Breadcrumb',
            'aeris-copy.pages.customer-portals.invoices-back-to-organizations' => 'Organizations',
            'aeris-copy.pages.customer-portals.invoices-description' => 'Invoices across your organizations.',
            'aeris-copy.pages.customer-portals.invoices-load-errors' => 'Some invoices could not be loaded.',
            'aeris-copy.pages.customer-portals.invoices-organization-error' => 'Invoices could not be loaded. Try again later.',
            'aeris-copy.pages.customer-portals.invoices-organization' => 'Organization',
            'aeris-copy.pages.customer-portals.invoices-number' => 'Invoice',
            'aeris-copy.pages.customer-portals.invoices-amount-due' => 'Amount due',
            'aeris-copy.pages.customer-portals.invoices-status' => 'Status',
            'aeris-copy.pages.customer-portals.invoices-overdue' => 'Overdue',
            'aeris-copy.pages.customer-portals.invoices-actions' => 'Actions',
            'aeris-copy.pages.customer-portals.invoices-open-link' => 'Open invoice :number',
            'aeris-copy.pages.customer-portals.invoices-link-unavailable' => 'No invoice link',
            'aeris-copy.pages.customer-portals.invoices-pagination-label' => 'Invoice pages',
            'aeris-copy.pages.customer-portals.invoices-pagination-summary' => 'Page :current of :last — :total invoices',
            'aeris-copy.pages.customer-portals.invoices-previous' => 'Previous',
            'aeris-copy.pages.customer-portals.invoices-next' => 'Next',
            'aeris-copy.pages.customer-portals.invoices-empty' => 'No invoices available.',
        ]);
    }

    private function setupPurchase(): array
    {
        config(['services.aeris_worker.local_portal_enabled' => true]);
        $this->fakeCloudflareSiteRouting();
        $setting = PortalSetting::current();
        $setting->id = 1;
        $setting->customer_portals_enabled = true;
        $setting->saveOrFail();
        FeatureConfiguration::updateOrCreate(['feature' => 'aeris.customer-services', 'scope_key' => 'operator'], ['settings' => ['allow_pay_by_subscription' => true, 'allow_pay_by_invoice' => false, 'self_registration' => false]]);
        FeatureConfiguration::updateOrCreate(['feature' => 'service:web-hosting', 'scope_key' => 'operator'], ['settings' => ['application_meros' => true]]);
        Integration::create(['provider' => 'stripe', 'enabled' => true, 'credentials' => ['secret_key' => 'sk_test_123', 'webhook_secret' => 'whsec_123'], 'settings' => []]);
        WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('w', 32)]);
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $customer = PortalUser::create(['name' => 'Customer', 'email' => 'customer@example.test', 'password' => 'customer-password']);
        $customer->forceFill(['email_verified_at' => now()])->saveOrFail();
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $customer->id, 'role' => 'owner']);
        $this->actingAs($customer, 'customer')->withSession(['customer_password_version' => hash_hmac('sha256', $customer->password, config('app.key'))]);
        $plan = PortalPlan::create(['applications' => ['meros'], 'name' => 'Launch', 'enabled' => true, 'currency' => 'USD', 'monthly_price' => 1200, 'environments' => ['production' => 'basic']]);
        $this->offerThroughPool($plan);

        return [$org, $plan->fresh()];
    }

    /**
     * Build a customer checkout request.
     *
     * @param  PortalPlan  $plan  Available plan.
     * @return array<string, mixed>
     */
    private function input(PortalPlan $plan): array
    {
        return ['plan' => $plan->id, 'period' => 'monthly', 'slug' => 'example', 'title' => 'Example'];
    }

    private function configureHostingZones(): array
    {
        $default = str_repeat('b', 32);
        $other = str_repeat('c', 32);
        $integration = Integration::where('provider', 'cloudflare')->firstOrFail();
        $integration->update(['settings' => $integration->settings + [
            'default_hosting_zone_id' => $default,
            'hosting_zones' => [
                $default => ['name' => 'example.test', 'active' => true, 'verified' => true],
                $other => ['name' => 'other.test', 'active' => true, 'verified' => true],
            ],
        ]]);

        return [$default, $other];
    }

    /**
     * Build administrator credentials for confirmed-payment setup.
     *
     * @return array<string, string>
     */
    private function credentials(): array
    {
        return ['admin_user' => 'admin', 'admin_email' => 'admin@example.test',
            'password' => 'example-password', 'password_confirmation' => 'example-password'];
    }

    /**
     * Return a Stripe session matching the submitted immutable terms.
     *
     * @param  ClientRequest  $request  Stripe checkout request.
     * @return array<string, mixed>
     */
    private function checkoutResponse(ClientRequest $request): array
    {
        return ['id' => 'cs_test_123', 'customer' => 'cus_123', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_123',
            'client_reference_id' => $request['client_reference_id'], 'mode' => 'subscription', 'status' => 'open',
            'amount_total' => 1200, 'currency' => 'usd', 'expires_at' => (int) $request['expires_at']];
    }

    /**
     * Fake a valid hold followed by an invalid or interrupted Stripe checkout.
     *
     * @param  bool  $paid  Simulate a concurrent payment before the error.
     * @return void
     */
    private function fakeFailedCheckout(bool $paid): void
    {
        Http::fake(function (ClientRequest $request) use ($paid) {
            $url = $request->url();
            if (str_ends_with($url, '/v1/worker')) {
                return Http::response(['service' => 'aeris-worker', 'api_version' => '1',
                    'resources' => $this->poolWorkerCapacity() + ['resource_holds_supported' => true]]);
            }
            if (str_ends_with($url, '/v1/resource-holds')) {
                return Http::response(['id' => $request['id'], 'root_slug' => $request['root_slug'],
                    'environments' => $request['environments'], 'expires_at' => now()->addHour()->toIso8601String()], 201);
            }
            if (str_ends_with($url, '/v1/customers')) {
                return Http::response(['id' => 'cus_123']);
            }
            if (str_ends_with($url, '/v1/checkout/sessions')) {
                if ($paid) {
                    PortalPurchase::query()->update(['state' => 'paid']);

                    return Http::response([], 503);
                }

                return Http::response(array_replace($this->checkoutResponse($request), ['amount_total' => 1]));
            }
            if (str_ends_with($url, '/v1/worker/runtime-default')) {
                return Http::response(['release' => $this->workerRuntimeCandidate()]);
            }
            $this->fail('Unexpected HTTP request: '.$url);
        });
    }

    /**
     * Build a signed Stripe event without provisioning secrets.
     *
     * @param  PortalPurchase  $purchase  Existing checkout.
     * @return array<string, mixed>
     */
    private function event(PortalPurchase $purchase): array
    {
        return ['id' => 'evt_123', 'type' => 'checkout.session.completed', 'livemode' => false, 'data' => ['object' => [
            'id' => 'cs_test_123', 'customer' => 'cus_123', 'client_reference_id' => $purchase->reference, 'mode' => 'subscription',
            'payment_status' => 'paid', 'amount_total' => 1200, 'currency' => 'usd', 'subscription' => 'sub_123',
        ]]];
    }

    /**
     * Deliver a raw, timestamped webhook.
     *
     * @param  array<string, mixed>  $event  Event body.
     * @param  string|null  $signature  Override for invalid-signature testing.
     * @return TestResponse
     */
    private function webhook(array $event, ?string $signature = null): TestResponse
    {
        $body = json_encode($event, JSON_THROW_ON_ERROR);
        $timestamp = time();
        $header = 't='.$timestamp.',v1='.($signature ?? hash_hmac('sha256', $timestamp.'.'.$body, 'whsec_123'));

        return $this->call('POST', '/stripe/webhook', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => $header], $body);
    }
}
