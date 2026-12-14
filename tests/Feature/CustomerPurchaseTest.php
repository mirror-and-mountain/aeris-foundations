<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use LogicException;
use MM\Aeris\CustomerPortal\Models\PortalBillingAccount;
use MM\Aeris\CustomerPortal\Models\PortalMembership;
use MM\Aeris\CustomerPortal\Models\PortalPlan;
use MM\Aeris\CustomerPortal\Models\PortalPurchase;
use MM\Aeris\CustomerPortal\Models\PortalSiteRequest;
use MM\Aeris\CustomerPortal\Models\PortalUser;
use MM\Aeris\CustomerPortal\Services\CustomerFulfillment;
use MM\Aeris\Features\Models\FeatureConfiguration;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareR2Storage;
use MM\Aeris\Integrations\Models\Integration;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Sites\Services\OrganizationSiteProvisioner;
use MM\Aeris\Workers\Models\WorkerConnection;
use Mockery;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class CustomerPurchaseTest extends TestCase
{
    use RefreshDatabase;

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
        $site = $org->sites()->create(['slug' => 'existing', 'title' => 'Existing']);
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
                'slug' => 'existing', 'title' => 'Operator site', 'environment' => 'production',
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
     * Signed checkout events fulfill a held production-only plan exactly once even after disabling the UI.
     *
     * @return void
     */
    public function test_signed_paid_checkout_fulfills_once_when_customer_ui_is_disabled(): void
    {
        [$org, $plan] = $this->setupPurchase();
        $storage = Mockery::mock(CloudflareR2Storage::class);
        $storage->shouldReceive('defaultLocation')->andReturn('aeris-r2:operator');
        $storage->shouldReceive('verifiedLocations')->andReturn(['aeris-r2:operator' => 'Private bucket']);
        $this->app->instance(CloudflareR2Storage::class, $storage);
        Integration::create(['provider' => 'cloudflare', 'enabled' => true, 'settings' => [
            'connected' => true, 'storage_enabled' => true, 'backup_storage' => 'aeris-r2:operator',
        ]]);
        $held = null;
        $creates = 0;
        Http::fake(function (ClientRequest $request) use (&$held, &$creates) {
            $url = $request->url();
            if (str_ends_with($url, '/v1/worker')) {
                return Http::response(['service' => 'aeris-worker', 'api_version' => '1',
                    'resources' => $this->workerCapacity() + ['resource_holds_supported' => true]]);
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

                return Http::response($this->checkoutResponse($request));
            }
            if (str_ends_with($url, '/v1/sites') && $request->method() === 'POST') {
                $creates++;
                $this->assertSame($held['id'], $request['resource_hold_id']);

                return Http::response(['slug' => 'example', 'title' => 'Example', 'port' => 45678, 'url' => 'http://localhost:45678',
                    'status' => 'provisioning', 'environment' => 'production', 'resources' => $request['resources']], 202);
            }
            if (str_ends_with($url, '/v1/sites/example')) {
                return Http::response(['slug' => 'example', 'title' => 'Example', 'port' => 45678, 'url' => 'http://localhost:45678',
                    'status' => 'ready', 'environment' => 'production', 'resources' => $held['environments']['production']['resources']]);
            }
            $this->fail('Unexpected HTTP request: '.$url);
        });
        $this->post("/customer/organizations/{$org->id}/checkout", $this->input($plan) + ['backup_location' => 'aeris'])->assertRedirect('https://checkout.stripe.com/c/pay/cs_test_123');
        $purchase = PortalPurchase::firstOrFail();
        $this->assertSame('checkout', $purchase->state);
        $this->assertStringNotContainsString('example-password', (string) DB::table('portal_purchases')->value('admin_password'));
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
        $purchase->refresh();
        $this->assertSame('ready', $purchase->state);
        $this->assertSame('sub_123', $purchase->stripe_subscription_id);
        $this->assertNull($purchase->admin_password);
        $this->assertSame(1, $creates);
        $this->assertSame('production', $purchase->siteRequest->site_id ? $purchase->siteRequest->organization->sites()->first()->rootEnvironment->name : null);
        $this->assertSame('aeris-r2:operator', $purchase->siteRequest->organization->sites()->firstOrFail()->backup_location);
        $this->assertDatabaseCount('portal_stripe_events', 1);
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
                    'resources' => $this->workerCapacity() + ['resource_holds_supported' => true]]);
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
    public function test_paid_checkout_provisions_all_held_environments_on_one_worker(): void
    {
        [$org, $plan] = $this->setupPurchase();
        $plan->update(['environments' => ['development' => 'basic', 'production' => 'basic']]);
        $held = null;
        $sites = [];
        Http::fake(function (ClientRequest $request) use (&$held, &$sites) {
            $url = $request->url();
            if (str_ends_with($url, '/v1/worker')) {
                return Http::response(['service' => 'aeris-worker', 'api_version' => '1',
                    'resources' => $this->workerCapacity() + ['resource_holds_supported' => true]]);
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
                $site = ['slug' => $request['slug'], 'title' => 'Example', 'port' => 45678 + count($sites),
                    'status' => 'ready', 'environment' => $name, 'resources' => $request['resources']];
                $site['url'] = 'http://localhost:'.$site['port'];
                if ($name !== 'development') {
                    $this->assertSame('example', $request['source_site_slug']);
                    $site['source_site_slug'] = $request['source_site_slug'];
                }
                $sites[$site['slug']] = $site;

                return Http::response($site, 202);
            }
            if (str_contains($url, '/v1/sites/')) {
                return Http::response($sites[basename($url)] ?? [], isset($sites[basename($url)]) ? 200 : 404);
            }
            $this->fail('Unexpected HTTP request: '.$url);
        });
        $this->post("/customer/organizations/{$org->id}/checkout", $this->input($plan))->assertRedirect();
        $purchase = PortalPurchase::firstOrFail();
        $this->webhook($this->event($purchase))->assertOk();
        $this->assertSame('ready', $purchase->fresh()->state);
        $this->assertCount(2, $sites);
        $this->assertSame(1, $org->workerAssignments()->count());
    }

    /**
     * No capable worker means no Stripe session and an explicit unavailable result.
     *
     * @return void
     */
    public function test_no_worker_capacity_does_not_create_stripe_checkout(): void
    {
        [$org, $plan] = $this->setupPurchase();
        $capacity = $this->workerCapacity();
        $capacity['remaining'] = ['cpu_millis' => 0, 'memory_mb' => 0];
        $capacity['resource_holds_supported'] = true;
        Http::fake(['worker.example/v1/worker' => Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'resources' => $capacity])]);
        $this->post("/customer/organizations/{$org->id}/checkout", $this->input($plan))->assertSessionHasErrors('plan');
        $this->assertSame('unavailable', PortalPurchase::firstOrFail()->state);
        Http::assertNotSent(fn (ClientRequest $request) => str_contains($request->url(), 'api.stripe.com'));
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
            ->assertRedirect(route('customer.organizations.show', $org))->assertSessionHas('status');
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
        Http::fake(['api.stripe.com/v1/invoices*' => Http::response(['data' => [[
            'id' => 'in_123', 'number' => 'INV-123', 'customer' => 'cus_123', 'amount_due' => 1200, 'currency' => 'usd',
            'status' => 'open', 'hosted_invoice_url' => 'https://invoice.stripe.com/i/123',
        ]]])]);
        $this->get("/customer/organizations/{$org->id}/billing")->assertOk()->assertSee('INV-123')->assertSee('invoice.stripe.com');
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
        Http::fake(function (ClientRequest $request) {
            $customerId = $request['customer'];
            if ($customerId === 'cus_alpha') {
                if (($request['starting_after'] ?? null) === 'in_100') {
                    return Http::response(['data' => [[
                        'id' => 'in_101', 'number' => 'INV-101', 'customer' => 'cus_alpha', 'amount_due' => 1010,
                        'currency' => 'usd', 'status' => 'paid', 'created' => 101,
                    ]], 'has_more' => false]);
                }

                $data = [];
                for ($i = 1; $i <= 100; $i++) {
                    $data[] = ['id' => "in_$i", 'number' => "INV-$i", 'customer' => 'cus_alpha',
                        'amount_due' => $i * 10, 'currency' => 'usd', 'status' => 'paid', 'created' => $i];
                }

                return Http::response(['data' => $data, 'has_more' => true]);
            }
            if ($customerId === 'cus_beta') {
                return Http::response(['data' => [[
                    'id' => 'in_beta', 'number' => 'INV-BETA', 'customer' => 'cus_beta', 'amount_due' => 900,
                    'currency' => 'usd', 'status' => 'open', 'created' => 0,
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
        Http::fake(function (ClientRequest $request) {
            if ($request['customer'] === 'cus_failed') {
                return Http::response(['error' => ['message' => 'secret provider details']], 503);
            }

            return Http::response(['data' => [[
                'id' => 'in_working', 'number' => 'INV-WORKING', 'customer' => 'cus_working',
                'amount_due' => 0, 'currency' => 'usd', 'status' => 'paid', 'created' => 1,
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
        $record = PortalSiteRequest::create(['organization_id' => $org->id, 'portal_plan_id' => $plan->id,
            'slug' => 'example', 'title' => 'Example', 'admin_user' => 'admin', 'admin_email' => 'admin@example.test',
            'plan_snapshot' => $terms, 'status' => 'checkout']);
        $purchase = PortalPurchase::create(['reference' => str_repeat('b', 32), 'hold_id' => str_repeat('a', 32),
            'organization_id' => $org->id, 'portal_site_request_id' => $record->id,
            'worker_connection_id' => WorkerConnection::firstOrFail()->id, 'reserved_slug' => 'example',
            'hold_environments' => ['production' => ['slug' => 'example', 'resources' => $terms['environments']['production']['allocation']]],
            'stripe_customer_id' => 'cus_123', 'checkout_session_id' => 'cs_test_123',
            'checkout_expires_at' => now()->addMinutes(5), 'hold_expires_at' => now()->addMinutes(20),
            'admin_password' => 'example-password', 'state' => 'checkout']);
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
            $this->fail('Unexpected HTTP request: '.$request->url());
        });
        $this->post("/customer/organizations/{$org->id}/checkout/{$purchase->id}/cancel")->assertSessionHasNoErrors();
        $purchase->refresh();
        $this->assertSame('released', $purchase->state);
        $this->assertNull($purchase->admin_password);
        $this->assertNull($purchase->reserved_slug);
        $this->webhook($this->event($purchase))->assertOk();
        $purchase->refresh();
        $this->assertSame('refund_required', $purchase->state);
        $this->assertSame('recovery_required', $purchase->siteRequest->status);
        $this->assertStringContainsString('refund', $purchase->recovery_note);
    }

    /**
     * Reserve a checkout slot, optionally already represented by a retained site.
     *
     * @param  Organization  $organization  Owning organization.
     * @param  PortalPlan  $plan  Selected plan.
     * @param  int|null  $siteId  Retained site identifier.
     * @return void
     */
    private function reserveSiteSlot(Organization $organization, PortalPlan $plan, ?int $siteId = null): void
    {
        $record = PortalSiteRequest::create(['organization_id' => $organization->id, 'portal_plan_id' => $plan->id,
            'slug' => 'existing', 'title' => 'Existing', 'admin_user' => 'admin', 'admin_email' => 'admin@example.test',
            'plan_snapshot' => $plan->snapshot(), 'status' => 'checkout', 'site_id' => $siteId]);
        PortalPurchase::create(['organization_id' => $organization->id, 'portal_site_request_id' => $record->id,
            'reference' => str_repeat('c', 32), 'hold_id' => str_repeat('d', 32), 'reserved_slug' => 'existing',
            'hold_environments' => [], 'state' => $siteId === null ? 'checkout' : 'waiting_root']);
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
        config(['services.aeris_worker.local_portal_enabled' => true, 'aeris.organizations_enabled' => true]);
        $setting = PortalSetting::current();
        $setting->id = 1;
        $setting->customer_portals_enabled = true;
        $setting->saveOrFail();
        FeatureConfiguration::updateOrCreate(['feature' => 'aeris.customer-portals', 'scope_key' => 'operator'], ['settings' => ['plan_mode' => 'purchase', 'self_registration' => false]]);
        Integration::create(['provider' => 'stripe', 'enabled' => true, 'credentials' => ['secret_key' => 'sk_test_123', 'webhook_secret' => 'whsec_123'], 'settings' => []]);
        WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('w', 32)]);
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $customer = PortalUser::create(['name' => 'Customer', 'email' => 'customer@example.test', 'password' => 'customer-password']);
        $customer->forceFill(['email_verified_at' => now()])->saveOrFail();
        PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $customer->id, 'role' => 'owner']);
        $this->actingAs($customer, 'customer')->withSession(['customer_password_version' => hash_hmac('sha256', $customer->password, config('app.key'))]);
        $plan = PortalPlan::create(['name' => 'Launch', 'enabled' => true, 'currency' => 'USD', 'monthly_price' => 1200, 'environments' => ['production' => 'basic']]);

        return [$org, $plan];
    }

    /**
     * Build a customer checkout request.
     *
     * @param  PortalPlan  $plan  Available plan.
     * @return array<string, mixed>
     */
    private function input(PortalPlan $plan): array
    {
        return ['plan' => $plan->id, 'period' => 'monthly', 'slug' => 'example', 'title' => 'Example',
            'admin_user' => 'admin', 'admin_email' => 'admin@example.test', 'password' => 'example-password', 'password_confirmation' => 'example-password'];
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
                    'resources' => $this->workerCapacity() + ['resource_holds_supported' => true]]);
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
