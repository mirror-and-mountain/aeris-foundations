<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use MM\Aeris\CustomerPortal\Models\PortalMembership;
use MM\Aeris\CustomerPortal\Models\PortalPlan;
use MM\Aeris\CustomerPortal\Models\PortalSiteRequest;
use MM\Aeris\CustomerPortal\Models\PortalUser;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareDeployment;
use MM\Aeris\Integrations\Models\Integration;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Organizations\Services\DomainDns;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Models\WorkerConnection;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CustomerEnvironmentDomainTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Configure isolated services and forbid real network access.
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
    }

    /**
     * An owner or assigned site administrator can prepare, validate, connect, return and remove only their included environment's domain.
     *
     * @param  string  $role  Customer membership role.
     * @param  bool  $complimentary  Use a site without a hosting-plan link.
     * @return void
     */
    #[DataProvider('managerRoles')]
    public function test_manager_connects_included_domain_and_returns_to_managed_address(string $role, bool $complimentary = false): void
    {
        [$organization, $environment, $domain, $membership, $billing] = $this->hosting();
        if ($complimentary) {
            $billing->subscription->delete();
            $billing->delete();
        }
        $membership->update(['role' => $role]);
        if ($role === 'site_admin') {
            $membership->sites()->attach($environment->site_id);
        }
        $path = $this->path($environment);
        $ready = false;
        $lostResponse = false;
        $workerUrl = $environment->url;
        $remote = '11111111-1111-4111-8111-111111111111';
        $dns = Mockery::mock(DomainDns::class);
        $dns->shouldReceive('txtRecords')->with('_aeris-verification.example.com')
            ->andReturn(['aeris-domain-verification='.$domain->verification_token]);
        $dns->shouldReceive('routesTo')->with('example.com', 'site.saas.test')->andReturnUsing(function () use (&$ready): bool {
            return $ready;
        });
        $this->app->instance(DomainDns::class, $dns);
        Http::fake(function ($request) use (&$ready, &$lostResponse, &$workerUrl, $remote) {
            if (str_ends_with($request->url(), '/v1/sites/site/address')) {
                $workerUrl = $request['public_url'];
                if ($lostResponse) {
                    throw new ConnectionException('Lost worker response.');
                }

                return Http::response(['application' => 'meros', 'slug' => 'site', 'title' => 'Site', 'port' => 18082,
                    'url' => $workerUrl, 'status' => 'ready', 'error' => null]);
            }
            if (str_ends_with($request->url(), '/v1/sites/site')) {
                return Http::response(['application' => 'meros', 'slug' => 'site', 'title' => 'Site', 'port' => 18082,
                    'url' => $workerUrl, 'status' => 'ready', 'error' => null]);
            }
            if (str_contains($request->url(), '/configurations')) {
                return Http::response(['success' => true, 'result' => $request->method() === 'GET'
                    ? ['config' => ['ingress' => [['hostname' => 'site.saas.test', 'service' => 'http://localhost:18082'],
                        ['service' => 'http_status:404']]]] : $request->data()]);
            }
            if ($request->method() === 'DELETE') {
                return Http::response(['success' => true, 'result' => ['id' => $remote]]);
            }

            return Http::response(['success' => true, 'result' => ['id' => $remote, 'hostname' => 'example.com',
                'custom_origin_server' => 'site.saas.test', 'status' => $ready ? 'active' : 'pending',
                'ssl' => ['status' => $ready ? 'active' : 'pending_validation', 'validation_records' => [
                    ['txt_name' => '_acme-challenge.example.com', 'txt_value' => 'certificate-proof'],
                ]]]]);
        });
        $data = ['expected_url' => $environment->url, 'public_url' => 'https://example.com'];
        $organizationUrl = route('customer.organizations.show', $organization->id);
        $siteUrl = route('customer.sites.show', [$organization->id, $environment->site_id]);
        $page = $this->get($path)->assertOk()
            ->assertSee($complimentary ? Copy::text('pages.customer-portals.domain-complimentary') : 'One custom domain is included')
            ->assertSee('example.com')
            ->assertSee('<nav class="breadcrumb" aria-label="Breadcrumb"><a href="'.$organizationUrl.'">Example</a> / <a href="'.$organizationUrl.'">Sites</a> / <a href="'.$siteUrl.'">Site</a> / <span aria-current="page">Production custom domain</span></nav>', false);
        if ($complimentary) {
            $page->assertDontSee(Copy::text('pages.customer-portals.domain-billing-inactive'))
                ->assertDontSee(Copy::text('pages.customer-portals.domain-not-included'));
        }
        $this->from($path)->post("$path/prepare", $data)->assertRedirect($path)->assertSessionHasNoErrors();
        $this->get($path)->assertOk()->assertSee('certificate-proof')->assertSee('site.saas.test');
        $this->from($path)->put($path, $data + ['confirmation' => 'example.com'])->assertSessionHasErrors('public_url');
        $this->assertSame('https://site.saas.test', $environment->fresh()->url);
        $ready = true;
        $this->from($path)->post("$path/prepare", $data + ['action' => 'check'])->assertSessionHasNoErrors();
        $this->from($path)->put($path, $data + ['confirmation' => 'wrong.example.com'])->assertSessionHasErrors('confirmation');
        $lostResponse = true;
        $this->from($path)->put($path, $data + ['confirmation' => 'example.com'])->assertSessionHasErrors('address');
        $this->assertSame('address', $environment->fresh()->worker_action_pending);
        $this->from($path)->post("$path/reconcile")->assertSessionHasNoErrors();
        $this->assertSame('https://example.com', $environment->fresh()->url);
        $this->assertNull($environment->fresh()->worker_action_pending);
        $this->from($path)->delete("$path/{$domain->id}", ['confirmation' => 'example.com'])->assertStatus(409);
        $lostResponse = false;
        $this->from($path)->put($path, ['expected_url' => 'https://example.com',
            'public_url' => 'https://site.saas.test', 'confirmation' => 'site.saas.test'])->assertSessionHasNoErrors();
        $this->from($path)->delete("$path/{$domain->id}", ['confirmation' => 'example.com'])->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('cloudflare_hostnames', ['organization_domain_id' => $domain->id]);
        $this->assertDatabaseHas('organization_domains', ['id' => $domain->id, 'verified_hostname' => 'example.com']);
        $this->assertDatabaseMissing('cloudflare_routes', ['site_environment_id' => $environment->id, 'kind' => 'custom']);
        $this->assertSame('https://site.saas.test', $environment->fresh()->url);
    }

    /**
     * Customer roles that may manage custom domains on their sites.
     *
     * @return array<string, array{0: string, 1?: bool}> Role and hosting-plan cases.
     */
    public static function managerRoles(): array
    {
        return ['owner' => ['owner'], 'assigned site administrator' => ['site_admin'],
            'complimentary owner' => ['owner', true], 'complimentary assigned site administrator' => ['site_admin', true]];
    }

    /**
     * Complimentary sites still require verified domains and authorized site managers.
     *
     * @return void
     */
    public function test_complimentary_domain_setup_requires_verification_and_site_access(): void
    {
        [$organization, $environment, $domain, $membership, $billing] = $this->hosting();
        $billing->subscription->delete();
        $billing->delete();
        $path = $this->path($environment);
        $domain->forceFill(['verified_at' => null, 'verified_hostname' => null])->saveOrFail();
        $data = ['expected_url' => $environment->url, 'public_url' => 'https://example.com'];
        $this->get($path)->assertOk()->assertDontSee('<option value="https://example.com">', false);
        $this->post("$path/prepare", $data)->assertSessionHasErrors('public_url');
        $domain->forceFill(['verified_at' => now(), 'verified_hostname' => $domain->hostname])->saveOrFail();
        $membership->update(['role' => 'reader']);
        $this->get($path)->assertForbidden();
        $this->post("$path/prepare", $data)->assertForbidden();
        $membership->update(['role' => 'site_admin']);
        $this->get($path)->assertNotFound();
        $this->post("$path/prepare", $data)->assertNotFound();
        $membership->sites()->attach($environment->site_id);
        $this->get($path)->assertOk()->assertSee('example.com');
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $this->post(str_replace("/organizations/{$organization->id}/", "/organizations/{$other->id}/", "$path/prepare"), $data)
            ->assertNotFound();
        $this->assertDatabaseCount('cloudflare_hostnames', 0);
        Http::assertNothingSent();
    }

    /**
     * Snapshot inclusion, active hosting, organization boundaries and site assignment are mandatory.
     *
     * @return void
     */
    public function test_domain_access_cannot_escape_hosting_plan_or_site_boundaries(): void
    {
        [$organization, $environment, $domain, $membership, $billing] = $this->hosting();
        $path = $this->path($environment);
        $data = ['expected_url' => $environment->url, 'public_url' => 'https://example.com'];
        $terms = $billing->plan_snapshot;
        $billing->update(['plan_snapshot' => array_replace($terms, ['included_domains' => []])]);
        $this->get($path)->assertOk()->assertSee('does not include a custom domain');
        $this->post("$path/prepare", $data)->assertForbidden();
        $billing->update(['plan_snapshot' => $terms]);
        $billing->subscription->update(['billing_status' => 'payment_issue']);
        $this->post("$path/prepare", $data)->assertForbidden();
        $billing->subscription->update(['billing_status' => 'active']);
        $membership->update(['role' => 'reader']);
        $this->get($path)->assertForbidden();
        $this->post("$path/prepare", $data)->assertForbidden();
        $this->delete("$path/{$domain->id}", ['confirmation' => 'example.com'])->assertForbidden();
        $membership->update(['role' => 'site_admin']);
        $this->get($path)->assertNotFound();
        $this->post("$path/prepare", $data)->assertNotFound();
        $this->delete("$path/{$domain->id}", ['confirmation' => 'example.com'])->assertNotFound();
        $membership->sites()->attach($environment->site_id);
        $this->get($path)->assertOk()->assertSee(Copy::text('pages.customer-portals.domain-owner-verifies'))
            ->assertDontSee(route('customer.domains.index', $organization->id));
        $this->get(route('customer.domains.index', $organization->id))->assertForbidden();
        $membership->sites()->detach();
        $membership->update(['role' => 'owner']);
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $this->get(str_replace("/organizations/{$organization->id}/", "/organizations/{$other->id}/", $path))->assertNotFound();
        $otherSite = $organization->sites()->create(['application' => 'meros', 'title' => 'Other site', 'slug' => 'other-site']);
        $this->get(str_replace("/sites/{$environment->site_id}/", "/sites/{$otherSite->id}/", $path))->assertNotFound();
        $this->assertDatabaseMissing('cloudflare_hostnames', ['organization_domain_id' => $domain->id]);
        Http::assertNothingSent();
    }

    /**
     * An already prepared connection cannot be stolen by another included environment or expanded.
     *
     * @return void
     */
    public function test_preparation_is_bound_to_one_environment_and_one_domain(): void
    {
        [$organization, $environment, $domain, , $billing] = $this->hosting();
        $resource = $domain->cloudflareHostname()->create(['zone_id' => str_repeat('a', 32),
            'request_key' => '22222222-2222-4222-8222-222222222222', 'state' => 'recorded',
            'site_environment_id' => $environment->id, 'target_hostname' => 'site.saas.test']);
        $resource->forceFill(['remote_id' => '11111111-1111-4111-8111-111111111111'])->saveOrFail();
        $second = $organization->domains()->create(['hostname' => 'second.example.com', 'verification_token' => str_repeat('c', 64)]);
        $second->forceFill(['verified_at' => now(), 'verified_hostname' => $second->hostname])->saveOrFail();
        $this->post($this->path($environment).'/prepare', ['expected_url' => $environment->url,
            'public_url' => 'https://second.example.com'])->assertStatus(409);
        $staging = $environment->site->environments()->create(['name' => 'staging',
            'worker_site_slug' => 'site-stage', 'worker_connection_id' => $environment->worker_connection_id,
            'status' => 'ready', 'worker_claim_confirmed' => true, 'port' => 18083, 'url' => 'https://stage.saas.test']);
        $terms = $billing->plan_snapshot;
        $terms['environments']['staging'] = $terms['environments']['production'];
        $terms['included_domains'][] = 'staging';
        $billing->update(['plan_snapshot' => $terms]);
        $this->post($this->path($staging).'/prepare', ['expected_url' => $staging->url,
            'public_url' => 'https://example.com', 'replace_setup' => $resource->id])->assertStatus(409);
        $this->assertSame($environment->id, $resource->fresh()->site_environment_id);
        Http::assertNothingSent();
    }

    /**
     * Ownership revoked during DNS lookup cannot authorize provider-resource creation.
     *
     * @return void
     */
    public function test_preparation_rechecks_customer_permissions_after_dns_lookup(): void
    {
        [, $environment, $domain, $membership] = $this->hosting();
        $dns = Mockery::mock(DomainDns::class);
        $dns->shouldReceive('txtRecords')->once()->andReturnUsing(function () use ($domain, $membership): array {
            $membership->update(['role' => 'reader']);

            return ['aeris-domain-verification='.$domain->verification_token];
        });
        $this->app->instance(DomainDns::class, $dns);
        $this->post($this->path($environment).'/prepare', ['expected_url' => $environment->url,
            'public_url' => 'https://example.com'])->assertForbidden();
        $this->assertDatabaseCount('cloudflare_hostnames', 0);
        Http::assertNothingSent();
    }

    /**
     * An unpaid legacy domain offer does not silently become an included entitlement.
     *
     * @return void
     */
    public function test_legacy_paid_offer_does_not_grant_domain_access(): void
    {
        [, $environment, , , $billing] = $this->hosting();
        $terms = $billing->plan_snapshot;
        unset($terms['included_domains']);
        $terms['period'] = 'monthly';
        $terms['domain_prices'] = ['production' => ['monthly' => 500]];
        $billing->update(['plan_snapshot' => $terms]);
        $this->post($this->path($environment).'/prepare', ['expected_url' => $environment->url,
            'public_url' => 'https://example.com'])->assertForbidden();
        $terms['domain_prices']['production']['monthly'] = 0;
        $billing->update(['plan_snapshot' => $terms]);
        $this->get($this->path($environment))->assertOk()->assertSee('One custom domain is included');
        Http::assertNothingSent();
    }

    /**
     * Unconfirmed provider removal retains the hostname reservation for operator recovery.
     *
     * @return void
     */
    public function test_failed_connection_removal_does_not_free_the_reserved_hostname(): void
    {
        [, $environment, $domain] = $this->hosting();
        $resource = $domain->cloudflareHostname()->create(['zone_id' => str_repeat('a', 32),
            'request_key' => '22222222-2222-4222-8222-222222222222', 'state' => 'recorded',
            'site_environment_id' => $environment->id, 'target_hostname' => 'site.saas.test']);
        $resource->forceFill(['remote_id' => '11111111-1111-4111-8111-111111111111'])->saveOrFail();
        Http::fake(['*' => Http::response([], 503)]);
        $path = $this->path($environment);
        $this->from($path)->delete("$path/{$domain->id}", ['confirmation' => 'example.com'])
            ->assertRedirect($path)->assertSessionHasErrors('domain');
        $this->assertSame('deleting', $resource->fresh()->state);
        $this->assertSame($environment->id, $resource->fresh()->site_environment_id);
        $this->assertSame('https://site.saas.test', $environment->fresh()->url);
    }

    /**
     * Build a hosted site with snapshotted inclusion and an authenticated verified owner.
     *
     * @return array Customer organization, environment, verified domain, membership and billing record.
     */
    private function hosting(): array
    {
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $owner = PortalUser::create(['name' => 'Customer', 'email' => 'owner@example.test', 'password' => 'customer-password']);
        $owner->forceFill(['email_verified_at' => now()])->saveOrFail();
        $membership = PortalMembership::create(['organization_id' => $organization->id, 'portal_user_id' => $owner->id, 'role' => 'owner']);
        $this->actingAs($owner, 'customer')->withSession(['customer_password_version' => hash_hmac('sha256', $owner->password, config('app.key'))]);
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('w', 32)]);
        $worker->forceFill(['cloudflare_enabled' => true])->saveOrFail();
        $site = $organization->sites()->create(['application' => 'meros', 'title' => 'Site', 'slug' => 'site']);
        $environment = $site->environments()->create(['name' => 'production', 'worker_site_slug' => 'site',
            'worker_connection_id' => $worker->id, 'status' => 'ready', 'worker_claim_confirmed' => true,
            'port' => 18082, 'url' => 'https://site.saas.test']);
        $billing = PortalSiteRequest::create(['application' => 'meros', 'organization_id' => $organization->id, 'site_id' => $site->id,
            'portal_plan_id' => PortalPlan::create(['applications' => ['meros'], 'name' => 'Launch', 'enabled' => true, 'currency' => 'USD', 'monthly_price' => 1200, 'environments' => ['production' => 'basic']])->id,
            'slug' => 'site', 'title' => 'Site', 'admin_user' => 'admin', 'admin_email' => 'admin@example.test',
            'plan_snapshot' => ['environments' => ['production' => ['name' => 'Basic']], 'included_domains' => ['production']],
            'status' => 'submitted']);
        $billing->subscription->update(['stripe_subscription_id' => 'sub_123', 'billing_status' => 'active']);
        $domain = $organization->domains()->create(['hostname' => 'example.com', 'verification_token' => str_repeat('a', 64)]);
        $domain->forceFill(['verified_at' => now(), 'verified_hostname' => $domain->hostname])->saveOrFail();
        Integration::create(['provider' => 'cloudflare', 'enabled' => true,
            'credentials' => ['token' => 'read-token', 'write_token' => 'write-token'],
            'settings' => ['account_id' => str_repeat('b', 32), 'zone_id' => str_repeat('a', 32),
                'zone_name' => 'saas.test', 'automatic_domains' => true, 'instance_id' => 'test']]);
        $deployment = CloudflareDeployment::create(['worker_key' => 'worker:'.$worker->id,
            'worker_connection_id' => $worker->id, 'account_id' => str_repeat('b', 32), 'zone_id' => str_repeat('a', 32),
            'state' => 'running', 'name' => 'test', 'tunnel_id' => '12345678-1234-1234-1234-123456789abc']);
        $deployment->routes()->create(['site_environment_id' => $environment->id, 'kind' => 'site',
            'hostname' => 'site.saas.test', 'origin' => 'http://localhost:18082', 'state' => 'configured']);

        return [$organization, $environment, $domain, $membership, $billing];
    }

    /**
     * Build the canonical customer environment domain URL.
     *
     * @param  SiteEnvironment  $environment  Customer-owned environment.
     * @return string Setup URL.
     */
    private function path(SiteEnvironment $environment): string
    {
        return route('customer.environment-domain.show', [$environment->site->organization_id, $environment->site_id, $environment->id]);
    }
}
