<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Models\CloudflareDeployment;
use MM\Aeris\Models\Integration;
use MM\Aeris\Models\Organization;
use MM\Aeris\Models\OrganizationDomain;
use MM\Aeris\Models\User;
use MM\Aeris\Models\WorkerConnection;
use MM\Aeris\Services\CloudflareHostnameManager;
use MM\Aeris\Services\CloudflareOperationException;
use MM\Aeris\Services\CloudflareRouting;
use MM\Aeris\Services\DomainDns;
use Mockery;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class CloudflareHostnameTest extends TestCase
{
    use RefreshDatabase;
    use UsesPortalAuthentication;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortalAuthentication();
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        config([
            'services.aeris_worker.local_portal_enabled' => true,
            'services.aeris_worker.url' => 'http://127.0.0.1:8081',
            'aeris.organizations_enabled' => true,
            'aeris.users_enabled' => true,
            'aeris.cloudflare_provisioning_enabled' => true,
            'services.cloudflare.zone_id' => str_repeat('a', 32),
            'services.cloudflare.write_token' => 'test-write-token',
        ]);
        Http::preventStrayRequests();
    }

    public function test_management_can_create_and_delete_a_verified_hostname(): void
    {
        [$organization, $domain] = $this->verifiedDomain();
        $this->dnsReturns($domain);
        $remoteId = '11111111-1111-4111-8111-111111111111';
        Http::fake([
            'api.cloudflare.com/*' => fn ($request) => $request->method() === 'POST'
                ? Http::response(['success' => true, 'result' => ['id' => $remoteId, 'hostname' => 'example.com']])
                : Http::response(['id' => $remoteId]),
        ]);
        $path = "/management/organizations/{$organization->id}/domains/{$domain->id}/cloudflare";
        $this->post($path)->assertRedirect()->assertSessionHas('status');
        $record = $domain->cloudflareHostname()->firstOrFail();
        $this->assertSame('recorded', $record->state);
        $this->assertSame($remoteId, $record->remote_id);
        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && $request->url() === 'https://api.cloudflare.com/client/v4/zones/'.str_repeat('a', 32).'/custom_hostnames'
            && $request->hasHeader('Authorization', 'Bearer test-write-token')
            && $request['hostname'] === 'example.com' && $request['ssl']['method'] === 'txt'
            && ! array_key_exists('custom_metadata', $request->data()));
        $this->get("/management/organizations/{$organization->id}/domain-tools")->assertNotFound();
        $this->delete($path, ['confirmation' => 'wrong'])->assertSessionHasErrors('confirmation');
        $this->delete($path, ['confirmation' => 'example.com'])->assertRedirect()->assertSessionHas('status');
        $this->assertDatabaseCount('cloudflare_hostnames', 0);
        $this->assertDatabaseHas('organization_domains', ['id' => $domain->id]);
        Http::assertSent(fn ($request) => $request->method() === 'DELETE'
            && $request->url() === 'https://api.cloudflare.com/client/v4/zones/'.str_repeat('a', 32).'/custom_hostnames/'.$remoteId);
    }

    public function test_owner_prepares_a_verified_domain_for_a_specific_environment_and_sees_validation(): void
    {
        [$organization, $domain] = $this->verifiedDomain();
        $user = User::factory()->create();
        $organization->users()->attach($user, ['role' => 'owner']);
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('w', 32)]);
        $worker->forceFill(['cloudflare_enabled' => true])->saveOrFail();
        $site = $organization->sites()->create(['title' => 'Example', 'slug' => 'example']);
        $environment = $site->environments()->create([
            'name' => 'development', 'worker_site_slug' => 'example', 'worker_connection_id' => $worker->id,
            'status' => 'ready', 'worker_claim_confirmed' => true, 'port' => 18082, 'url' => 'https://dev-example.saas.test',
        ]);
        Integration::create([
            'provider' => 'cloudflare', 'enabled' => true,
            'credentials' => ['token' => 'read-token', 'write_token' => 'write-token'],
            'settings' => ['account_id' => str_repeat('b', 32), 'zone_id' => str_repeat('a', 32),
                'zone_name' => 'saas.test', 'automatic_domains' => true, 'instance_id' => 'test'],
        ]);
        $deployment = CloudflareDeployment::create([
            'worker_key' => 'worker:'.$worker->id, 'worker_connection_id' => $worker->id,
            'account_id' => str_repeat('b', 32), 'zone_id' => str_repeat('a', 32), 'state' => 'running',
            'name' => 'test', 'tunnel_id' => '12345678-1234-1234-1234-123456789abc',
        ]);
        $deployment->routes()->create(['site_environment_id' => $environment->id, 'kind' => 'site',
            'hostname' => 'dev-example.saas.test', 'origin' => 'http://localhost:18082', 'state' => 'configured']);
        $this->dnsReturns($domain, 3);
        $dnsReady = false;
        $dnsError = false;
        $this->app->make(DomainDns::class)->shouldReceive('routesTo')->with('example.com', 'dev-example.saas.test')
            ->andReturnUsing(function () use (&$dnsReady, &$dnsError): bool {
                if ($dnsError) {
                    throw new \RuntimeException('DNS resolver temporarily unavailable.');
                }

                return $dnsReady;
            });
        $certificateReady = false;
        $preparedOrigin = 'dev-example.saas.test';
        $remoteId = '11111111-1111-4111-8111-111111111111';
        Http::fake(function ($request) use ($remoteId, &$certificateReady, &$preparedOrigin) {
            if (str_ends_with($request->url(), '/v1/sites/example/address')) {
                return Http::response(['slug' => 'example', 'title' => 'Example', 'port' => 18082,
                    'url' => $request['public_url'], 'status' => 'ready', 'error' => null]);
            }
            if (str_contains($request->url(), '/configurations')) {
                return Http::response(['success' => true, 'result' => $request->method() === 'GET'
                    ? ['config' => ['ingress' => [['hostname' => 'dev-example.saas.test', 'service' => 'http://localhost:18082'], ['service' => 'http_status:404']]]]
                    : $request->data()]);
            }
            if ($request->method() === 'POST') {
                $preparedOrigin = $request['custom_origin_server'];

                return Http::response(['success' => true, 'result' => ['id' => $remoteId, 'hostname' => 'example.com',
                    'custom_origin_server' => $preparedOrigin]]);
            }

            return Http::response(['success' => true, 'result' => ['id' => $remoteId, 'hostname' => 'example.com',
                'custom_origin_server' => $preparedOrigin, 'status' => $certificateReady ? 'active' : 'pending',
                'ownership_verification' => ['type' => 'txt', 'name' => '_cf-custom-hostname.example.com', 'value' => 'ownership-proof'],
                'ssl' => ['status' => $certificateReady ? 'active' : 'pending_validation', 'validation_records' => [
                    ['txt_name' => '_acme-challenge.example.com', 'txt_value' => 'certificate-proof'],
                    ['txt_name' => '_acme-challenge.example.com', 'txt_value' => 'second-certificate-proof'],
                ]]]]);
        });
        $path = "/user/organizations/{$organization->id}/domains";
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $sitePath = "/user/organizations/{$organization->id}/sites/{$site->id}";
        $addressPath = "$sitePath/environments/{$environment->id}/address";
        $domain->forceFill(['verified_at' => null])->saveOrFail();
        $this->get($sitePath)->assertOk()->assertDontSee('Change site address');
        $this->postJson($addressPath, ['expected_url' => $environment->url, 'public_url' => 'https://example.com'])
            ->assertUnprocessable()->assertJsonValidationErrors('public_url');
        $this->put($addressPath, ['expected_url' => $environment->url, 'public_url' => 'https://dev-example.saas.test',
            'confirmation' => 'dev-example.saas.test'])->assertSessionHasErrors('public_url');
        $domain->forceFill(['verified_at' => now()])->saveOrFail();
        $this->get($sitePath)->assertOk()->assertSee('Change site address')
            ->assertSee('https://example.com (DNS setup required)')->assertDontSee('https://example.com (custom domain)')
            ->assertDontSee('https://dev-example.saas.test (vanity)');
        $this->postJson($addressPath, ['expected_url' => $environment->url, 'public_url' => 'https://example.com', 'action' => 'check'])
            ->assertUnprocessable()->assertJsonValidationErrors('public_url');
        Http::assertNothingSent();
        $this->from($sitePath)->post($addressPath, ['expected_url' => $environment->url, 'public_url' => 'https://example.com'])
            ->assertRedirect($sitePath)->assertSessionHas('address_setup_environment', $environment->id)->assertSessionHasNoErrors();
        $setup = $this->postJson($addressPath, ['expected_url' => $environment->url, 'public_url' => 'https://example.com'])
            ->assertOk()->assertJsonPath('public_url', 'https://example.com')
            ->assertJsonPath('prepared', true)->assertJsonPath('ready', false);
        $this->assertStringContainsString('_acme-challenge.example.com', $setup->json('html'));
        $this->assertStringContainsString('certificate-proof', $setup->json('html'));
        $this->assertStringContainsString('second-certificate-proof', $setup->json('html'));
        $this->assertStringContainsString('dev-example.saas.test', $setup->json('html'));
        $connection = $domain->cloudflareHostname()->firstOrFail();
        $savedValidation = $connection->validation;
        $requestCount = count(Http::recorded());
        $this->get($sitePath)->assertOk();
        $this->assertCount($requestCount, Http::recorded());
        for ($check = 0; $check < 3; $check++) {
            $this->postJson($addressPath, ['expected_url' => $environment->url, 'public_url' => 'https://example.com', 'action' => 'check'])
                ->assertOk()->assertJsonPath('prepared', true)->assertJsonPath('ready', false)
                ->assertJsonPath('html', $setup->json('html'));
            $this->assertSame($connection->id, $domain->cloudflareHostname()->firstOrFail()->id);
            $this->assertSame($connection->request_key, $connection->fresh()->request_key);
            $this->assertSame($savedValidation, $connection->fresh()->validation);
        }
        $this->assertCount(1, Http::recorded(fn ($request) => $request->method() === 'POST'
            && str_contains($request->url(), '/custom_hostnames')));
        $this->assertDatabaseHas('cloudflare_hostnames', ['organization_domain_id' => $domain->id,
            'site_environment_id' => $environment->id, 'target_hostname' => 'dev-example.saas.test', 'state' => 'recorded']);
        $this->assertDatabaseHas('cloudflare_routes', ['site_environment_id' => $environment->id,
            'kind' => 'custom', 'hostname' => 'example.com', 'state' => 'configured']);
        $this->assertSame('https://dev-example.saas.test', $environment->fresh()->url);
        $vanity = $deployment->routes()->where('kind', 'site')->firstOrFail();
        try {
            app(CloudflareRouting::class)->remove($vanity, $vanity->hostname);
            $this->fail('A vanity route was removed while a custom hostname depended on it.');
        } catch (CloudflareOperationException $exception) {
            $this->assertStringContainsString('depends on this vanity route', $exception->getMessage());
        }
        $this->assertSame('configured', $vanity->fresh()->state);
        $this->get("/user/organizations/{$organization->id}/sites/{$site->id}")
            ->assertOk()->assertDontSee('Hosting details')->assertDontSee('Managed vanity route:')
            ->assertDontSee('Repair site routing')->assertDontSee('Remove vanity route')
            ->assertSee('name="public_url" x-model="selection"', false)
            ->assertSee('Domain DNS setup')->assertSee('Open DNS setup')->assertDontSee('Open domain settings')
            ->assertDontSee('name="routing_ready"', false)
            ->assertDontSee('I have checked that the new address works securely and backed up any external data.')
            ->assertDontSee('<option value="https://dev-example.saas.test"', false)
            ->assertSee('https://example.com (DNS check required)');
        Http::assertSent(fn ($request) => $request->method() === 'POST' && str_contains($request->url(), '/custom_hostnames')
            && $request['custom_origin_server'] === 'dev-example.saas.test'
            && ! array_key_exists('custom_metadata', $request->data()));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/dns_records'));
        $this->from($path)->followingRedirects()->post("$path/{$domain->id}/validation")->assertOk()
            ->assertSee('_cf-custom-hostname.example.com')->assertSee('ownership-proof')
            ->assertSee('_acme-challenge.example.com')->assertSee('certificate-proof')->assertSee('dev-example.saas.test');
        $staging = $site->environments()->create([
            'name' => 'staging', 'worker_site_slug' => 'example-stage', 'worker_connection_id' => $worker->id,
            'status' => 'ready', 'worker_claim_confirmed' => true, 'port' => 18083, 'url' => 'https://stage-example.saas.test',
        ]);
        $deployment->routes()->create(['site_environment_id' => $staging->id, 'kind' => 'site',
            'hostname' => 'stage-example.saas.test', 'origin' => 'http://localhost:18083', 'state' => 'configured']);
        $this->get($sitePath)->assertSee('https://example.com (DNS setup required)');
        $stagingAddressPath = "$sitePath/environments/{$staging->id}/address";
        $stagingSetup = ['expected_url' => $staging->url, 'public_url' => 'https://example.com'];
        $requestCount = count(Http::recorded());
        $this->postJson($stagingAddressPath, $stagingSetup + ['action' => 'check'])
            ->assertUnprocessable()->assertJsonValidationErrors('public_url');
        $this->postJson($stagingAddressPath, $stagingSetup + ['action' => 'prepare'])
            ->assertUnprocessable()->assertJsonValidationErrors('replace_setup');
        $this->postJson($stagingAddressPath, $stagingSetup + ['action' => 'prepare', 'replace_setup' => $connection->id + 1])
            ->assertUnprocessable()->assertJsonValidationErrors('replace_setup');
        $this->assertCount($requestCount, Http::recorded());
        $customRoute = $deployment->routes()->where('kind', 'custom')->firstOrFail();
        $customRoute->update(['state' => 'failed']);
        foreach (['check', 'prepare'] as $action) {
            $this->postJson($addressPath, ['expected_url' => $environment->url, 'public_url' => 'https://example.com', 'action' => $action])
                ->assertUnprocessable()->assertJsonValidationErrors('public_url');
        }
        $this->assertCount($requestCount, Http::recorded());
        $this->assertSame($savedValidation, $connection->fresh()->validation);
        $this->assertSame($remoteId, $connection->fresh()->remote_id);
        $customRoute->update(['state' => 'configured']);
        Http::assertNotSent(fn ($request) => $request->method() === 'DELETE');

        $this->put($addressPath, ['expected_url' => $environment->url, 'public_url' => 'https://other.example.com',
            'confirmation' => 'other.example.com'])->assertSessionHasErrors('public_url');
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/address'));
        $environment->update(['pending_url' => 'https://example.com', 'worker_action_pending' => 'address']);
        $this->postJson($addressPath, ['expected_url' => $environment->url, 'public_url' => 'https://example.com'])
            ->assertUnprocessable()->assertJsonPath('ready', false);
        try {
            app(CloudflareHostnameManager::class)->delete($organization->id, $domain->id, $domain->hostname);
            $this->fail('A hostname was deleted during a pending cutover.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('domain', $exception->errors());
        }
        Http::assertNotSent(fn ($request) => $request->method() === 'DELETE' && str_contains($request->url(), '/custom_hostnames'));
        $environment->update(['pending_url' => null, 'worker_action_pending' => null]);
        $change = ['expected_url' => $environment->url, 'public_url' => 'https://example.com',
            'confirmation' => 'example.com'];
        $this->put($addressPath, $change)->assertSessionHasErrors('public_url');
        $certificateReady = true;
        $this->postJson($addressPath, ['expected_url' => $environment->url, 'public_url' => 'https://example.com'])
            ->assertOk()->assertJsonPath('ready', false);
        $this->assertNull($domain->cloudflareHostname()->firstOrFail()->validated_at);
        $this->put($addressPath, $change)->assertSessionHasErrors('public_url');
        $dnsReady = true;
        $certificateReady = false;
        $this->postJson($addressPath, ['expected_url' => $environment->url, 'public_url' => 'https://example.com'])
            ->assertOk()->assertJsonPath('ready', false);
        $this->assertNull($domain->cloudflareHostname()->firstOrFail()->validated_at);
        $this->put($addressPath, $change)->assertSessionHasErrors('public_url');
        $certificateReady = true;
        $this->postJson($addressPath, ['expected_url' => $environment->url, 'public_url' => 'https://example.com'])
            ->assertOk()->assertJsonPath('ready', true);
        $this->assertNotNull($domain->cloudflareHostname()->firstOrFail()->validated_at);
        $dnsError = true;
        $failure = $this->postJson($addressPath, ['expected_url' => $environment->url, 'public_url' => 'https://example.com'])
            ->assertUnprocessable()->assertJsonPath('ready', false)
            ->assertJsonPath('message', 'DNS resolver temporarily unavailable.');
        $this->assertStringContainsString('_acme-challenge.example.com', $failure->json('html'));
        $this->assertNull($domain->cloudflareHostname()->firstOrFail()->validated_at);
        $dnsError = false;
        $this->postJson($addressPath, ['expected_url' => $environment->url, 'public_url' => 'https://example.com'])
            ->assertOk()->assertJsonPath('ready', true);
        $this->get($sitePath)->assertSee('https://example.com (custom domain)');
        $dnsReady = false;
        $this->put($addressPath, $change)->assertSessionHasErrors('public_url');
        $this->assertSame('https://dev-example.saas.test', $environment->fresh()->url);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/address'));
        $dnsReady = true;
        $this->postJson($addressPath, ['expected_url' => $environment->url, 'public_url' => 'https://example.com'])
            ->assertOk()->assertJsonPath('ready', true);
        $this->put($addressPath, ['expected_url' => $environment->url, 'public_url' => 'https://example.com'])
            ->assertSessionHasErrors('confirmation');
        $this->put($addressPath, ['expected_url' => $environment->url, 'public_url' => 'https://example.com',
            'confirmation' => 'example.com'])->assertRedirect()->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'Site address changed successfully.');
        $this->assertSame('https://example.com', $environment->fresh()->url);
        $this->get("/user/organizations/{$organization->id}/sites/{$site->id}")
            ->assertSee('https://dev-example.saas.test (default)')
            ->assertDontSee('<option value="https://example.com"', false)
            ->assertDontSee('id="change-site-address-'.$staging->id.'"', false);
        $site->update(['organization_domain_id' => $domain->id]);
        $this->put($addressPath, ['expected_url' => 'https://example.com', 'public_url' => 'https://dev-example.saas.test',
            'confirmation' => 'dev-example.saas.test'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('https://dev-example.saas.test', $environment->fresh()->url);
        $this->assertNull($site->fresh()->organization_domain_id);
        $this->get($sitePath)->assertSee('id="change-site-address-'.$staging->id.'"', false)
            ->assertSee('https://example.com (DNS setup required)');
        $domain->cloudflareHostname->update(['state' => 'deleting']);
        $this->get("/user/organizations/{$organization->id}/sites/{$site->id}")
            ->assertDontSee('https://example.com (custom domain)')->assertDontSee('Change site address');
        $this->put($addressPath, ['expected_url' => 'https://dev-example.saas.test', 'public_url' => 'https://example.com',
            'confirmation' => 'example.com'])->assertSessionHasErrors('public_url');
        $domain->cloudflareHostname()->update(['state' => 'recorded']);
        $this->app->make(DomainDns::class)->shouldReceive('routesTo')->with('example.com', 'stage-example.saas.test')
            ->andReturn(true);
        $this->postJson($stagingAddressPath, $stagingSetup + ['action' => 'prepare', 'replace_setup' => $connection->id])
            ->assertJsonPath('message', 'DNS and certificate checks passed. You can now confirm this address in the environment.')
            ->assertOk()->assertJsonPath('prepared', true)->assertJsonPath('ready', true);
        $replacement = $domain->cloudflareHostname()->firstOrFail();
        $this->assertNotSame($connection->request_key, $replacement->request_key);
        $this->assertSame($staging->id, $replacement->site_environment_id);
        $this->assertSame($staging->url, $staging->fresh()->url);
        $this->assertDatabaseMissing('site_address_claims', ['hostname' => 'example.com', 'site_environment_id' => $environment->id]);
        $this->assertDatabaseHas('site_address_claims', ['hostname' => 'dev-example.saas.test', 'site_environment_id' => $environment->id]);
        $this->postJson($stagingAddressPath, $stagingSetup + ['action' => 'check'])
            ->assertOk()->assertJsonPath('prepared', true)->assertJsonPath('ready', true);
        $this->assertCount(2, Http::recorded(fn ($request) => $request->method() === 'POST'
            && str_contains($request->url(), '/custom_hostnames')));
        $this->assertCount(1, Http::recorded(fn ($request) => $request->method() === 'DELETE'
            && str_contains($request->url(), '/custom_hostnames')));
    }

    public function test_customer_cannot_prepare_another_organizations_environment(): void
    {
        [$organization, $domain] = $this->verifiedDomain();
        $user = User::factory()->create();
        $organization->users()->attach($user, ['role' => 'owner']);
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $site = $other->sites()->create(['title' => 'Other', 'slug' => 'other']);
        $environment = $site->environments()->create(['name' => 'development', 'status' => 'ready']);
        Integration::create([
            'provider' => 'cloudflare', 'enabled' => true,
            'credentials' => ['token' => 'read-token', 'write_token' => 'write-token'],
            'settings' => ['account_id' => str_repeat('b', 32), 'zone_id' => str_repeat('a', 32), 'automatic_domains' => true],
        ]);
        Http::fake();
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()])
            ->post("/user/organizations/{$organization->id}/domains/{$domain->id}/prepare", ['site_environment_id' => $environment->id])
            ->assertNotFound();
        $this->assertDatabaseCount('cloudflare_hostnames', 0);
        Http::assertNothingSent();
    }

    public function test_saved_hostname_status_uses_its_original_zone_and_read_token(): void
    {
        [$organization, $domain] = $this->verifiedDomain();
        $id = '11111111-1111-4111-8111-111111111111';
        $record = $domain->cloudflareHostname()->create([
            'zone_id' => str_repeat('a', 32), 'request_key' => '22222222-2222-4222-8222-222222222222', 'state' => 'recorded',
        ]);
        $record->forceFill(['remote_id' => $id])->save();
        config(['aeris.cloudflare_provisioning_enabled' => false, 'services.cloudflare.zone_id' => str_repeat('b', 32), 'services.cloudflare.token' => 'read-token']);
        Http::fake(['api.cloudflare.com/*' => Http::response(['success' => true, 'result' => [
            'id' => $id, 'hostname' => 'example.com', 'status' => 'active', 'ssl' => ['status' => 'pending_validation'],
        ]])]);
        $path = "/management/organizations/{$organization->id}/domains/{$domain->id}/cloudflare/check";
        $this->get("/management/organizations/{$organization->id}/domain-tools")->assertNotFound();
        $this->post($path)->assertRedirect()->assertSessionHas('status', 'Cloudflare check for example.com: hostname active; certificate pending_validation. This does not verify DNS or site routing.');
        Http::assertSent(fn ($request) => $request->method() === 'GET'
            && $request->url() === 'https://api.cloudflare.com/client/v4/zones/'.str_repeat('a', 32).'/custom_hostnames/'.$id
            && $request->hasHeader('Authorization', 'Bearer read-token'));
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $this->post("/management/organizations/{$other->id}/domains/{$domain->id}/cloudflare/check")->assertNotFound();
        session()->forget('auth.password_confirmed_at');
        $this->post($path)->assertRedirect('/management/confirm-password');
        Http::assertSentCount(1);
    }

    public function test_hostname_check_rejects_mismatched_provider_identity(): void
    {
        [$organization, $domain] = $this->verifiedDomain();
        $id = '11111111-1111-4111-8111-111111111111';
        $record = $domain->cloudflareHostname()->create([
            'zone_id' => str_repeat('a', 32), 'request_key' => '22222222-2222-4222-8222-222222222222', 'state' => 'recorded',
        ]);
        $record->forceFill(['remote_id' => $id])->save();
        config(['services.cloudflare.token' => 'read-token']);
        Http::fake(['api.cloudflare.com/*' => Http::response(['success' => true, 'result' => [
            'id' => $id, 'hostname' => 'other.example', 'status' => 'active', 'ssl' => ['status' => 'active'],
        ]])]);
        $this->post("/management/organizations/{$organization->id}/domains/{$domain->id}/cloudflare/check")
            ->assertSessionHasErrors('domain');
    }

    public function test_timeout_retains_reservation_and_never_automatically_retries_or_adopts(): void
    {
        [$organization, $domain] = $this->verifiedDomain();
        $this->dnsReturns($domain, 2);
        Http::fake(fn () => throw new ConnectionException('timeout'));
        $path = "/management/organizations/{$organization->id}/domains/{$domain->id}/cloudflare";
        $this->post($path)->assertSessionHasErrors('domain');
        $record = $domain->cloudflareHostname()->firstOrFail();
        $this->assertSame('creating', $record->state);
        $this->assertNull($record->remote_id);
        Http::fake();
        $this->post($path)->assertSessionHasErrors('domain');
        Http::assertNothingSent();
        $this->post("$path/release", ['confirmation' => 'example.com'])->assertSessionHasErrors('inspected');
        $this->post("$path/release", ['confirmation' => 'wrong', 'inspected' => 1])->assertSessionHasErrors('confirmation');
        $this->post("$path/release", ['confirmation' => 'example.com', 'inspected' => 1])->assertRedirect();
        $this->assertDatabaseCount('cloudflare_hostnames', 0);
        Http::assertNothingSent();
    }

    public function test_lost_dns_control_or_unverified_domain_cannot_create_resources(): void
    {
        [$organization, $domain] = $this->verifiedDomain();
        $dns = Mockery::mock(DomainDns::class);
        $dns->shouldReceive('txtRecords')->once()->andReturn([]);
        $this->app->instance(DomainDns::class, $dns);
        Http::fake();
        $path = "/management/organizations/{$organization->id}/domains/{$domain->id}/cloudflare";
        $this->post($path)->assertSessionHasErrors('domain');
        $domain->forceFill(['verified_at' => null, 'verified_hostname' => null])->save();
        $this->post($path)->assertSessionHasErrors('domain');
        $this->assertDatabaseCount('cloudflare_hostnames', 0);
        Http::assertNothingSent();
    }

    public function test_hostname_creation_is_blocked_while_site_deletion_is_unconfirmed(): void
    {
        [$organization, $domain] = $this->verifiedDomain();
        $site = $organization->sites()->make(['slug' => 'example', 'title' => 'Example']);
        $site->organization_domain_id = $domain->id;
        $site->saveOrFail();
        $site->environments()->create(['name' => 'development', 'status' => 'ready', 'worker_deletion_pending' => true]);
        $this->dnsReturns($domain);
        Http::fake();
        $this->post("/management/organizations/{$organization->id}/domains/{$domain->id}/cloudflare")
            ->assertSessionHasErrors('domain');
        $this->assertDatabaseCount('cloudflare_hostnames', 0);
        Http::assertNothingSent();
    }

    public function test_uncertain_deletion_retains_the_original_resource_and_refuses_retry(): void
    {
        [$organization, $domain] = $this->verifiedDomain();
        $record = $domain->cloudflareHostname()->create([
            'zone_id' => str_repeat('a', 32), 'request_key' => '22222222-2222-4222-8222-222222222222', 'state' => 'recorded',
        ]);
        $record->forceFill(['remote_id' => '11111111-1111-4111-8111-111111111111'])->save();
        Http::fake(fn () => throw new ConnectionException('timeout'));
        $path = "/management/organizations/{$organization->id}/domains/{$domain->id}/cloudflare";
        $this->delete($path, ['confirmation' => 'example.com'])->assertSessionHasErrors('domain');
        $this->assertSame('deleting', $record->fresh()->state);
        $this->assertNotNull($record->fresh()->remote_id);
        Http::fake();
        $this->delete($path, ['confirmation' => 'example.com'])->assertSessionHasErrors('domain');
        Http::assertNothingSent();
    }

    public function test_stale_create_response_cannot_confirm_a_replacement_reservation(): void
    {
        [$organization, $domain] = $this->verifiedDomain();
        $this->dnsReturns($domain);
        Http::fake(function () use ($domain) {
            $domain->cloudflareHostname()->delete();
            $domain->cloudflareHostname()->create([
                'zone_id' => str_repeat('a', 32), 'request_key' => '22222222-2222-4222-8222-222222222222', 'state' => 'creating',
            ]);

            return Http::response(['success' => true, 'result' => [
                'id' => '11111111-1111-4111-8111-111111111111', 'hostname' => 'example.com',
            ]]);
        });
        $this->post("/management/organizations/{$organization->id}/domains/{$domain->id}/cloudflare")->assertSessionHasErrors('domain');
        $replacement = $domain->cloudflareHostname()->firstOrFail();
        $this->assertSame('22222222-2222-4222-8222-222222222222', $replacement->request_key);
        $this->assertSame('creating', $replacement->state);
        $this->assertNull($replacement->remote_id);
    }

    public function test_unresolved_cloudflare_resources_prevent_domain_removal(): void
    {
        [$organization, $domain] = $this->verifiedDomain();
        $domain->cloudflareHostname()->create([
            'zone_id' => str_repeat('a', 32), 'request_key' => '22222222-2222-4222-8222-222222222222', 'state' => 'creating',
        ]);
        $user = User::factory()->create();
        $organization->users()->attach($user, ['role' => 'owner']);
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()])
            ->delete("/user/organizations/{$organization->id}/domains/{$domain->id}")->assertSessionHasErrors('domain');
        $this->assertDatabaseHas('organization_domains', ['id' => $domain->id]);
    }

    public function test_provisioning_is_opt_in_and_password_protected(): void
    {
        [$organization, $domain] = $this->verifiedDomain();
        Http::fake();
        $path = "/management/organizations/{$organization->id}/domains/{$domain->id}/cloudflare";
        config(['aeris.cloudflare_provisioning_enabled' => false]);
        $this->post($path)->assertNotFound();
        config(['aeris.cloudflare_provisioning_enabled' => true]);
        session()->forget('auth.password_confirmed_at');
        $this->post($path)->assertRedirect('/management/confirm-password');
        $this->assertDatabaseCount('cloudflare_hostnames', 0);
        Http::assertNothingSent();
    }

    private function verifiedDomain(): array
    {
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $domain = $organization->domains()->create(['hostname' => 'example.com', 'verification_token' => str_repeat('a', 64)]);
        $domain->forceFill(['verified_hostname' => 'example.com', 'verified_at' => now()])->save();

        return [$organization, $domain];
    }

    private function dnsReturns(OrganizationDomain $domain, int $times = 1): void
    {
        $dns = Mockery::mock(DomainDns::class);
        $dns->shouldReceive('txtRecords')->times($times)->with('_aeris-verification.example.com')
            ->andReturn(['aeris-domain-verification='.$domain->verification_token]);
        $this->app->instance(DomainDns::class, $dns);
    }
}
