<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use MM\Aeris\Api\Models\ApiToken;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareDeployment;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareHostname;
use MM\Aeris\Integrations\Models\Integration;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Organizations\Services\DomainDns;
use MM\Aeris\Workers\Models\WorkerConnection;
use Mockery;
use Tests\TestCase;

class PortalApiDomainsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Configure isolated API requests with no real provider or DNS traffic.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.aeris_worker.local_portal_enabled' => true,
            'aeris.cloudflare_provisioning_enabled' => true, 'services.cloudflare.zone_id' => str_repeat('a', 32),
            'services.cloudflare.write_token' => 'test-write', 'services.cloudflare.token' => 'test-read']);
        Http::preventStrayRequests();
        Integration::create(['provider' => 'cloudflare', 'enabled' => true,
            'credentials' => ['token' => 'test-read', 'write_token' => 'test-write'],
            'settings' => ['connected' => true, 'domains_enabled' => true, 'zone_id' => str_repeat('a', 32)]]);
    }

    public function test_domain_claim_records_and_verification_are_independently_scoped_and_do_not_claim_routing_is_ready(): void
    {
        $owner = Organization::create(['name' => 'Owner', 'slug' => 'owner']);
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $base = "/api/v1/organizations/{$owner->id}/domains";
        $key = ApiToken::issue('Customer domains', ['domains:write'], $owner->id);
        $this->withToken($key['secret']);
        $domain = $this->postJson($base, ['hostname' => 'EXAMPLE.COM'])->assertCreated()
            ->assertJsonPath('data.hostname', 'example.com')
            ->assertJsonPath('data.ownership_verified', false)->assertJsonPath('data.ready_for_use', false)
            ->assertJsonMissingPath('data.verification_token')->json('data');
        $record = $domain['records'][0];
        $this->assertSame('TXT', $record['type']);
        $this->assertSame('_aeris-verification.example.com', $record['name']);
        $this->assertStringStartsWith('aeris-domain-verification=', $record['value']);
        $this->getJson($base)->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("/api/v1/organizations/{$other->id}/domains")->assertNotFound();
        $this->postJson("/api/v1/organizations/{$other->id}/domains", ['hostname' => 'other.example'])->assertNotFound();
        $this->getJson('/api/v1/sites')->assertForbidden();

        $dns = Mockery::mock(DomainDns::class);
        $dns->shouldReceive('txtRecords')->once()->with($record['name'])->andReturn([]);
        $dns->shouldReceive('txtRecords')->once()->with($record['name'])->andReturn([$record['value']]);
        $this->app->instance(DomainDns::class, $dns);
        $this->postJson($base."/{$domain['id']}/verify")->assertOk()
            ->assertJsonPath('data.ownership_verified', false)->assertJsonPath('data.ready_for_use', false);
        $this->postJson($base."/{$domain['id']}/verify")->assertOk()
            ->assertJsonPath('data.ownership_verified', true)->assertJsonPath('data.ready_for_use', false);
        $this->getJson($base."/{$domain['id']}")->assertOk()->assertJsonPath('data.records.0.value', $record['value']);
        $this->withToken(ApiToken::issue('Read only', ['domains:read'], $owner->id)['secret']);
        $this->postJson($base, ['hostname' => 'no.example'])->assertForbidden();
        $this->postJson($base."/{$domain['id']}/verify")->assertForbidden();
        $this->withToken(ApiToken::issue('Sites only', ['sites:write'], $owner->id)['secret']);
        $this->getJson($base)->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_verification_checks_provider_certificate_and_routing_before_reporting_ready(): void
    {
        $owner = Organization::create(['name' => 'Owner', 'slug' => 'owner']);
        $domain = $owner->domains()->create(['hostname' => 'example.com', 'verification_token' => 'challenge']);
        $resource = new CloudflareHostname(['zone_id' => str_repeat('a', 32), 'request_key' => 'request',
            'state' => 'recorded', 'target_hostname' => 'site.worker.example']);
        $resource->forceFill(['organization_domain_id' => $domain->id, 'remote_id' => '12345678-1234-1234-1234-123456789abc'])->save();
        $dns = Mockery::mock(DomainDns::class);
        $dns->shouldReceive('txtRecords')->twice()->andReturn(['aeris-domain-verification=challenge']);
        $dns->shouldReceive('routesTo')->once()->andReturn(false);
        $dns->shouldReceive('routesTo')->once()->andReturn(true);
        $this->app->instance(DomainDns::class, $dns);
        Http::fake(['api.cloudflare.com/*' => Http::response(['success' => true, 'result' => [
            'id' => $resource->remote_id, 'hostname' => 'example.com', 'custom_origin_server' => 'site.worker.example',
            'status' => 'active', 'ssl' => ['status' => 'active', 'validation_records' => [
                ['txt_name' => '_acme-challenge.example.com', 'txt_value' => 'certificate-challenge'],
            ]],
        ]])]);
        $this->withToken(ApiToken::issue('Domains', ['domains:write'], $owner->id)['secret']);
        $base = "/api/v1/organizations/{$owner->id}/domains/{$domain->id}";
        $this->postJson($base.'/verify')->assertOk()->assertJsonPath('data.ownership_verified', true)
            ->assertJsonPath('data.ready_for_use', false)->assertJsonPath('data.readiness.dns_matches', false);
        $this->postJson($base.'/verify')->assertOk()->assertJsonPath('data.ready_for_use', true)
            ->assertJsonPath('data.readiness.certificate_status', 'active')->assertJsonPath('data.readiness.dns_matches', true);
        $records = $this->getJson($base)->assertOk()->json('data.records');
        $this->assertContains(['purpose' => 'routing', 'type' => 'CNAME', 'name' => 'example.com', 'value' => 'site.worker.example'], $records);
        $this->assertContains(['purpose' => 'certificate_validation', 'type' => 'TXT', 'name' => '_acme-challenge.example.com', 'value' => 'certificate-challenge'], $records);
    }

    public function test_domain_deletion_requires_hostname_confirmation_and_cannot_access_another_organisation(): void
    {
        $owner = Organization::create(['name' => 'Owner', 'slug' => 'owner']);
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $domain = $owner->domains()->create(['hostname' => 'example.com', 'verification_token' => 'challenge']);
        $key = ApiToken::issue('Domains', ['domains:write'], $owner->id);
        $this->withToken($key['secret']);
        $this->deleteJson("/api/v1/organizations/{$other->id}/domains/{$domain->id}", ['confirmation' => 'example.com'])->assertNotFound();
        $base = "/api/v1/organizations/{$owner->id}/domains/{$domain->id}";
        $this->deleteJson($base)->assertUnprocessable();
        $this->deleteJson($base, ['confirmation' => 'example.com'])->assertOk()->assertJsonPath('data.deleted', true);
        Http::assertNothingSent();
    }

    public function test_customer_flow_prepares_records_for_its_environment_then_changes_address_only_when_ready(): void
    {
        $owner = Organization::create(['name' => 'Owner', 'slug' => 'owner']);
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('w', 32)]);
        $worker->forceFill(['cloudflare_enabled' => true])->save();
        $owner->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        $site = $owner->sites()->create(['application' => 'meros', 'title' => 'Site', 'slug' => 'site']);
        $environment = $site->environments()->create(['name' => 'production', 'worker_site_slug' => 'site',
            'worker_connection_id' => $worker->id, 'worker_claim_confirmed' => true,
            'status' => 'ready', 'url' => 'https://site.saas.test', 'port' => 18082]);
        $foreign = $other->sites()->create(['application' => 'meros', 'title' => 'Other', 'slug' => 'other'])->environments()->create(['name' => 'production', 'status' => 'ready']);
        $integration = Integration::sole();
        $integration->update(['settings' => $integration->settings + [
            'account_id' => str_repeat('b', 32), 'zone_name' => 'saas.test', 'instance_id' => 'test',
        ]]);
        $deployment = CloudflareDeployment::create(['worker_key' => 'worker:'.$worker->id, 'worker_connection_id' => $worker->id,
            'account_id' => str_repeat('b', 32), 'zone_id' => str_repeat('a', 32), 'state' => 'running',
            'name' => 'test', 'tunnel_id' => '12345678-1234-1234-1234-123456789abc']);
        $deployment->routes()->create(['site_environment_id' => $environment->id, 'kind' => 'site',
            'hostname' => 'site.saas.test', 'origin' => 'http://localhost:18082', 'state' => 'configured']);
        $this->withToken(ApiToken::issue('Customer', ['domains:write', 'sites:write'], $owner->id)['secret']);
        $base = "/api/v1/organizations/{$owner->id}/domains";
        $domain = $this->postJson($base, ['hostname' => 'customer.example'])->assertCreated()->json('data');
        $base .= '/'.$domain['id'];
        $dns = Mockery::mock(DomainDns::class);
        $dns->shouldReceive('txtRecords')->with($domain['records'][0]['name'])->andReturn([$domain['records'][0]['value']]);
        $ready = false;
        $dns->shouldReceive('routesTo')->with('customer.example', 'site.saas.test')->andReturnUsing(function () use (&$ready): bool {
            return $ready;
        });
        $this->app->instance(DomainDns::class, $dns);
        $remote = '11111111-1111-4111-8111-111111111111';
        Http::fake(function ($request) use ($remote, &$ready) {
            if (str_starts_with($request->url(), 'https://worker.example/')) {
                if (str_ends_with($request->url(), '/environment-config')) {
                    return Http::response(['configured' => true, 'environments' => ['production'], 'pending' => []]);
                }

                return Http::response(['application' => 'meros', 'slug' => 'site', 'title' => 'Site', 'port' => 18082,
                    'url' => $request['public_url'] ?? 'https://site.saas.test', 'status' => 'ready', 'error' => null]);
            }
            if (str_contains($request->url(), '/configurations')) {
                return Http::response(['success' => true, 'result' => $request->method() === 'GET'
                    ? ['config' => ['ingress' => [['hostname' => 'site.saas.test', 'service' => 'http://localhost:18082'], ['service' => 'http_status:404']]]]
                    : $request->data()]);
            }

            return Http::response(['success' => true, 'result' => ['id' => $remote, 'hostname' => 'customer.example',
                'custom_origin_server' => 'site.saas.test', 'status' => $ready ? 'active' : 'pending',
                'ssl' => ['status' => $ready ? 'active' : 'pending_validation', 'validation_records' => [
                    ['txt_name' => '_acme-challenge.customer.example', 'txt_value' => 'certificate-proof'],
                ]]]]);
        });
        $this->postJson($base.'/verify')->assertOk()->assertJsonPath('data.ready_for_use', false);
        $this->postJson($base.'/prepare', ['site_environment_id' => $foreign->id])->assertNotFound();
        Http::assertNothingSent();
        $this->postJson($base.'/prepare', ['site_environment_id' => $environment->id])->assertOk()
            ->assertJsonPath('data.readiness.site_environment_id', $environment->id)
            ->assertJsonPath('data.ready_for_use', false)->assertJsonCount(3, 'data.records');
        $address = "/api/v1/sites/{$site->id}/environments/{$environment->id}/address";
        $input = ['expected_url' => $environment->url, 'public_url' => 'https://customer.example', 'confirmation' => 'customer.example'];
        $this->putJson($address, $input)->assertUnprocessable();
        $ready = true;
        $this->postJson($base.'/verify')->assertOk()->assertJsonPath('data.ready_for_use', true);
        $this->putJson($address, $input)->assertOk()->assertJsonPath('data.url', 'https://customer.example');
        $this->getJson("/api/v1/sites/{$site->id}/environments/{$environment->id}")
            ->assertOk()->assertJsonPath('data.runtime_ready', true)->assertJsonPath('data.links.site', 'https://customer.example')
            ->assertJsonPath('data.links.wordpress_admin', 'https://customer.example/wp-admin/');
    }
}
