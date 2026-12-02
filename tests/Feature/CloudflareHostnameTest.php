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
        $this->get("/management/organizations/{$organization->id}/domain-tools")->assertSee($remoteId)->assertDontSee('test-write-token');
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
        $site = $organization->sites()->create(['title' => 'Example', 'slug' => 'example']);
        $environment = $site->environments()->create([
            'name' => 'development', 'worker_site_slug' => 'example', 'worker_connection_id' => $worker->id,
            'status' => 'ready', 'worker_claim_confirmed' => true, 'port' => 18082, 'url' => 'https://dev-example.saas.test',
        ]);
        Integration::create([
            'provider' => 'cloudflare', 'enabled' => true,
            'credentials' => ['token' => 'read-token', 'write_token' => 'write-token'],
            'settings' => ['account_id' => str_repeat('b', 32), 'zone_id' => str_repeat('a', 32),
                'base_domain' => 'saas.test', 'automatic_domains' => true, 'instance_id' => 'test'],
        ]);
        $deployment = CloudflareDeployment::create([
            'worker_key' => 'worker:'.$worker->id, 'worker_connection_id' => $worker->id,
            'account_id' => str_repeat('b', 32), 'zone_id' => str_repeat('a', 32), 'state' => 'running',
            'name' => 'test', 'tunnel_id' => '12345678-1234-1234-1234-123456789abc',
        ]);
        $deployment->routes()->create(['site_environment_id' => $environment->id, 'kind' => 'site',
            'hostname' => 'dev-example.saas.test', 'origin' => 'http://localhost:18082', 'state' => 'configured']);
        $this->dnsReturns($domain, 2);
        $remoteId = '11111111-1111-4111-8111-111111111111';
        Http::fake(function ($request) use ($remoteId) {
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
                return Http::response(['success' => true, 'result' => ['id' => $remoteId, 'hostname' => 'example.com',
                    'custom_origin_server' => 'dev-example.saas.test']]);
            }

            return Http::response(['success' => true, 'result' => ['id' => $remoteId, 'hostname' => 'example.com',
                'custom_origin_server' => 'dev-example.saas.test', 'status' => 'pending',
                'ownership_verification' => ['type' => 'txt', 'name' => '_cf-custom-hostname.example.com', 'value' => 'ownership-proof'],
                'ssl' => ['status' => 'pending_validation', 'validation_records' => [['txt_name' => '_acme-challenge.example.com', 'txt_value' => 'certificate-proof']]]]]);
        });
        $path = "/user/organizations/{$organization->id}/domains";
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $sitePath = "/user/organizations/{$organization->id}/sites/{$site->id}";
        $addressPath = "$sitePath/environments/{$environment->id}/address";
        $domain->forceFill(['verified_at' => null])->saveOrFail();
        $this->get($sitePath)->assertOk()->assertDontSee('Change site address');
        $this->put($addressPath, ['expected_url' => $environment->url, 'public_url' => 'https://dev-example.saas.test',
            'confirmation' => 'dev-example.saas.test', 'routing_ready' => '1'])->assertSessionHasErrors('public_url');
        $domain->forceFill(['verified_at' => now()])->saveOrFail();
        $this->get($sitePath)->assertOk()->assertSee('Change site address')
            ->assertSee('https://dev-example.saas.test (vanity)')->assertDontSee('https://example.com (custom domain)');
        $this->from($path)->post("$path/{$domain->id}/prepare", ['site_environment_id' => $environment->id])
            ->assertRedirect()->assertSessionHasNoErrors();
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
            ->assertSee('<select name="public_url" required>', false)
            ->assertSee('<option value="https://dev-example.saas.test" selected>https://dev-example.saas.test (vanity)</option>', false)
            ->assertSee('https://example.com (custom domain)');
        Http::assertSent(fn ($request) => $request->method() === 'POST' && str_contains($request->url(), '/custom_hostnames')
            && $request['custom_origin_server'] === 'dev-example.saas.test'
            && ! array_key_exists('custom_metadata', $request->data()));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/dns_records'));
        $this->from($path)->followingRedirects()->post("$path/{$domain->id}/validation")->assertOk()
            ->assertSee('_cf-custom-hostname.example.com')->assertSee('ownership-proof')
            ->assertSee('_acme-challenge.example.com')->assertSee('certificate-proof')->assertSee('dev-example.saas.test');

        $this->put($addressPath, ['expected_url' => $environment->url, 'public_url' => 'https://other.example.com',
            'confirmation' => 'other.example.com', 'routing_ready' => '1'])->assertSessionHasErrors('public_url');
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/address'));
        $environment->update(['pending_url' => 'https://example.com', 'worker_action_pending' => 'address']);
        try {
            app(CloudflareHostnameManager::class)->delete($organization->id, $domain->id, $domain->hostname);
            $this->fail('A hostname was deleted during a pending cutover.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('domain', $exception->errors());
        }
        Http::assertNotSent(fn ($request) => $request->method() === 'DELETE' && str_contains($request->url(), '/custom_hostnames'));
        $environment->update(['pending_url' => null, 'worker_action_pending' => null]);
        $this->put($addressPath, ['expected_url' => $environment->url, 'public_url' => 'https://example.com',
            'confirmation' => 'example.com', 'routing_ready' => '1'])->assertSessionHasNoErrors();
        $this->assertSame('https://example.com', $environment->fresh()->url);
        $this->get("/user/organizations/{$organization->id}/sites/{$site->id}")
            ->assertSee('<option value="https://example.com" selected>https://example.com (custom domain)</option>', false);
        $this->put($addressPath, ['expected_url' => 'https://example.com', 'public_url' => 'https://dev-example.saas.test',
            'confirmation' => 'dev-example.saas.test', 'routing_ready' => '1'])->assertSessionHasNoErrors();
        $this->assertSame('https://dev-example.saas.test', $environment->fresh()->url);
        $domain->cloudflareHostname->update(['state' => 'deleting']);
        $this->get("/user/organizations/{$organization->id}/sites/{$site->id}")
            ->assertDontSee('https://example.com (custom domain)');
        $this->put($addressPath, ['expected_url' => 'https://dev-example.saas.test', 'public_url' => 'https://example.com',
            'confirmation' => 'example.com', 'routing_ready' => '1'])->assertSessionHasErrors('public_url');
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
        $this->get("/management/organizations/{$organization->id}/domain-tools")->assertSee('Check Cloudflare status');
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
