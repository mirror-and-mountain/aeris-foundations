<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareDeployment;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareHostname;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Organizations\Models\OrganizationDomain;
use MM\Aeris\Users\Models\User;
use MM\Aeris\Workers\Models\WorkerConnection;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class OrganizationDomainTest extends TestCase
{
    use RefreshDatabase;
    use UsesPortalAuthentication;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortalAuthentication();
        config([
            'services.aeris_worker.local_portal_enabled' => true,
            'services.aeris_worker.url' => 'http://127.0.0.1:8081',
            'aeris.organizations_enabled' => true,
            'aeris.management_require_mfa' => false,
            'aeris.cloudflare_provisioning_enabled' => true,
            'services.cloudflare.zone_id' => str_repeat('a', 32),
            'services.cloudflare.write_token' => 'test-write-token',
            'services.cloudflare.token' => 'test-read-token',
        ]);
        Http::preventStrayRequests();
    }

    public function test_operator_removal_cleans_an_unused_managed_hostname_before_removing_the_claim(): void
    {
        [$organization, $domain] = $this->domain();
        $record = $this->hostname($domain);
        Http::fake(function () use ($domain, $record) {
            $this->assertFalse(Cache::lock('organization-domain:'.$domain->id, 240)->get());

            return Http::response(['success' => true, 'result' => ['id' => $record->remote_id]]);
        });

        $this->delete("/organizations/{$organization->id}/domains/{$domain->id}", ['confirmation' => $domain->hostname])
            ->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('status', 'Domain removed. Records at your DNS provider were not changed.');
        $this->assertDatabaseMissing('organization_domains', ['id' => $domain->id]);
        $this->assertDatabaseMissing('cloudflare_hostnames', ['id' => $record->id]);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->method() === 'DELETE'
            && $request->url() === 'https://api.cloudflare.com/client/v4/zones/'.str_repeat('a', 32).'/custom_hostnames/'.$record->remote_id);
    }

    public function test_prepared_hostname_removal_also_cleans_its_custom_ingress(): void
    {
        [$organization, $domain] = $this->domain();
        $site = $organization->sites()->create(['title' => 'Example', 'slug' => 'example']);
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('w', 32)]);
        $environment = $site->environments()->create([
            'name' => 'production', 'worker_site_slug' => 'example', 'status' => 'ready',
            'worker_connection_id' => $worker->id, 'url' => 'https://default.example.test',
        ]);
        $record = $this->hostname($domain, ['site_environment_id' => $environment->id, 'target_hostname' => 'default.example.test']);
        $deployment = CloudflareDeployment::create([
            'worker_key' => 'worker:'.$worker->id, 'worker_connection_id' => $worker->id,
            'account_id' => str_repeat('b', 32), 'zone_id' => str_repeat('a', 32), 'state' => 'running',
            'name' => 'preview', 'tunnel_id' => '12345678-1234-1234-1234-123456789abc',
        ]);
        $route = $deployment->routes()->create([
            'site_environment_id' => $environment->id, 'kind' => 'custom', 'hostname' => $domain->hostname,
            'origin' => 'http://localhost:18082', 'state' => 'configured',
        ]);
        Http::fake(function ($request) use ($record) {
            if ($request->method() === 'DELETE') {
                return Http::response(['success' => true, 'result' => ['id' => $record->remote_id]]);
            }

            return Http::response(['success' => true, 'result' => ['config' => ['ingress' => [
                ['hostname' => 'example.com', 'service' => 'http://localhost:18082'],
                ['service' => 'http_status:404'],
            ]]]]);
        });
        $this->delete("/organizations/{$organization->id}/domains/{$domain->id}", ['confirmation' => $domain->hostname])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('organization_domains', ['id' => $domain->id]);
        $this->assertDatabaseMissing('cloudflare_routes', ['id' => $route->id]);
        Http::assertSent(fn ($request) => $request->method() === 'PUT'
            && $request['config']['ingress'] === [['service' => 'http_status:404']]);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/dns_records'));
    }

    public function test_current_pending_and_legacy_bindings_block_cleanup_before_any_provider_request(): void
    {
        [$organization, $domain] = $this->domain();
        $this->hostname($domain);
        $site = $organization->sites()->create(['title' => 'Example', 'slug' => 'example']);
        $environment = $site->environments()->create([
            'name' => 'production', 'worker_site_slug' => 'example', 'status' => 'ready',
            'url' => 'https://default.example.test',
        ]);
        foreach ([
            ['url' => 'https://example.com', 'pending_url' => null],
            ['url' => 'http://EXAMPLE.COM:8080/path', 'pending_url' => null],
            ['url' => 'https://child.example.com/', 'pending_url' => null],
            ['url' => 'https://default.example.test', 'pending_url' => 'https://example.com'],
        ] as $addresses) {
            $environment->update($addresses);
            $this->delete("/organizations/{$organization->id}/domains/{$domain->id}", ['confirmation' => $domain->hostname])
                ->assertSessionHasErrors('domain')->assertSessionMissing('status');
            $this->assertDatabaseHas('organization_domains', ['id' => $domain->id]);
        }
        $environment->update(['url' => 'https://default.example.test', 'pending_url' => null]);
        $site->forceFill(['organization_domain_id' => $domain->id])->save();
        $this->delete("/organizations/{$organization->id}/domains/{$domain->id}", ['confirmation' => $domain->hostname])->assertSessionHasErrors('domain');
        Http::assertNothingSent();
    }

    public function test_uncertain_provider_deletion_retains_domain_and_deleting_reservation(): void
    {
        [$organization, $domain] = $this->domain();
        $record = $this->hostname($domain);
        Http::fake(fn () => throw new ConnectionException('timeout'));
        $path = "/organizations/{$organization->id}/domains/{$domain->id}";
        $this->delete($path, ['confirmation' => $domain->hostname])->assertRedirect()->assertSessionHasErrors('domain')->assertSessionMissing('status');
        $this->assertDatabaseHas('organization_domains', ['id' => $domain->id]);
        $this->assertSame('deleting', $record->fresh()->state);
        Http::fake();
        $this->delete($path, ['confirmation' => $domain->hostname])->assertSessionHasErrors('domain')->assertSessionMissing('status');
        Http::assertNothingSent();
        $this->assertDatabaseHas('organization_domains', ['id' => $domain->id]);
    }

    public function test_management_removal_requires_confirmation(): void
    {
        [$organization, $domain] = $this->domain();
        $this->signInManager();
        $path = "/organizations/{$organization->id}/domains/{$domain->id}";
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->delete($path, ['confirmation' => 'wrong'])->assertSessionHasErrors('confirmation');
        $this->delete($path, ['confirmation' => $domain->hostname])->assertRedirect()->assertSessionHas('status');
        $this->assertDatabaseMissing('organization_domains', ['id' => $domain->id]);
    }

    public function test_active_domain_lock_prevents_removal(): void
    {
        [$organization, $domain] = $this->domain();
        $lock = Cache::lock('organization-domain:'.$domain->id, 240);
        $this->assertTrue($lock->get());
        try {
            $this->delete("/organizations/{$organization->id}/domains/{$domain->id}", ['confirmation' => $domain->hostname])
                ->assertSessionHasErrors('domain')->assertSessionMissing('status');
            $this->assertDatabaseHas('organization_domains', ['id' => $domain->id]);
            Http::assertNothingSent();
        } finally {
            $lock->release();
        }
    }

    private function domain(): array
    {
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $domain = $organization->domains()->create(['hostname' => 'example.com', 'verification_token' => str_repeat('a', 64)]);
        $domain->forceFill(['verified_hostname' => 'example.com', 'verified_at' => now()])->save();
        $user = User::factory()->create(['role' => 'super_admin']);
        $this->actingAs($user, 'web')->withSession(['auth.password_confirmed_at' => time()]);

        return [$organization, $domain];
    }

    private function hostname(OrganizationDomain $domain, array $attributes = []): CloudflareHostname
    {
        $record = $domain->cloudflareHostname()->create([
            'zone_id' => str_repeat('a', 32), 'request_key' => '22222222-2222-4222-8222-222222222222',
            'state' => 'recorded', ...$attributes,
        ]);
        $record->forceFill(['remote_id' => '11111111-1111-4111-8111-111111111111'])->save();

        return $record;
    }
}
