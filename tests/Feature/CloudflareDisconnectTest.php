<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use MM\Aeris\Backups\Models\SiteBackup;
use MM\Aeris\Integrations\Cloudflare\Exceptions\CloudflareOperationException;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareDeployment;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareApi;
use MM\Aeris\Integrations\Models\Integration;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Workers\Models\WorkerConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class CloudflareDisconnectTest extends TestCase
{
    use RefreshDatabase;
    use UsesPortalAuthentication;

    /**
     * Authenticate management and reject all unexpected external requests.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortalAuthentication();
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        config(['services.aeris_worker.local_portal_enabled' => true]);
        Http::preventStrayRequests();
    }

    /**
     * Delete only unused recorded resources while retaining customer DNS and buckets.
     *
     * @param  bool  $enabled  Whether ordinary domain provisioning is enabled.
     * @return void
     */
    #[DataProvider('domainServiceStates')]
    public function test_cleanup_deletes_owned_resources_before_disconnect_and_keeps_buckets(bool $enabled): void
    {
        $fixture = $this->unusedResources();
        $fixture['integration']->update(['enabled' => $enabled, 'settings' => array_replace(
            $fixture['integration']->settings, ['domains_enabled' => $enabled],
        )]);
        $this->fakeResources($fixture);
        $this->get('/integrations/cloudflare')->assertOk()
            ->assertSee('Disconnect and clean up')->assertSee('name="cleanup_confirmation"', false)
            ->assertSee('Buckets, bucket contents, organization domain registrations and customer-managed DNS are never deleted.');
        $this->delete('/integrations/cloudflare/connection', $this->confirmation())
            ->assertRedirect()->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'Cloudflare disconnected and unused managed routing cleaned up. Buckets and their contents were retained.');
        foreach (['cloudflare_hostnames', 'cloudflare_routes', 'cloudflare_deployments', 'cloudflare_tunnels'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->assertFalse($fixture['integration']->fresh()->connected());
        $this->assertSame([], $fixture['integration']->fresh()->credentials);
        $this->assertFalse($fixture['worker']->fresh()->cloudflare_enabled);
        $this->assertDatabaseHas('organization_domains', ['id' => $fixture['domain']->id]);
        $this->assertSame('http://localhost:18082', $fixture['environment']->fresh()->url);
        $this->assertCount(4, Http::recorded(fn ($request) => $request->method() === 'DELETE'
            && str_starts_with($request->url(), 'https://api.cloudflare.com/')));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/r2/') || str_contains($request->url(), 'r2.cloudflarestorage'));
    }

    /**
     * Keep safe cleanup available for enabled and previously disabled services.
     *
     * @return array<string, array{bool}> Domain-service enablement cases.
     */
    public static function domainServiceStates(): array
    {
        return ['enabled domains' => [true], 'disabled domains' => [false]];
    }

    /**
     * Reject unsafe cleanup before pausing assignments or making external requests.
     *
     * @param  string  $blocker  The dependency or uncertain state.
     * @return void
     */
    #[DataProvider('cleanupBlockers')]
    public function test_dependencies_block_cleanup_without_mutation(string $blocker): void
    {
        $fixture = $this->unusedResources();
        if ($blocker === 'site') {
            $fixture['environment']->update(['url' => 'https://theme.example.com']);
        } elseif ($blocker === 'external-address') {
            $fixture['environment']->update(['url' => 'https://external.customer.test']);
        } elseif ($blocker === 'pending-address') {
            $fixture['environment']->update(['pending_url' => 'https://customer.example.net']);
        } elseif ($blocker === 'site-task') {
            $fixture['environment']->update(['worker_action_pending' => 'address']);
        } elseif ($blocker === 'backup') {
            SiteBackup::create(['worker_site_slug' => 'theme', 'site_slug' => 'theme', 'environment' => 'development',
                'storage_disk' => 'aeris-r2:'.str_repeat('a', 64)]);
        } elseif ($blocker === 'backup-location') {
            $fixture['environment']->site->update(['backup_location' => 'aeris-r2:'.str_repeat('a', 64)]);
        } elseif ($blocker === 'legacy-backup-location') {
            PortalSetting::updateOrCreate(['id' => 1], ['portal_name' => 'Aeris', 'default_backup_location' => 'aeris-r2:'.str_repeat('a', 64)]);
        } elseif ($blocker === 'mail-sender') {
            PortalSetting::updateOrCreate(['id' => 1], ['portal_name' => 'Aeris', 'customer_mailer' => 'cloudflare']);
        } else {
            $fixture['deployment']->update(['state' => 'uncertain']);
        }
        $attributes = $fixture['integration']->fresh()->getAttributes();
        $this->delete('/integrations/cloudflare/connection', $this->confirmation())
            ->assertSessionHasErrors('connection');
        $this->assertSame($attributes, $fixture['integration']->fresh()->getAttributes());
        $this->assertTrue($fixture['worker']->fresh()->cloudflare_enabled);
        $this->assertDatabaseCount('cloudflare_hostnames', 1);
        Http::assertNothingSent();
    }

    /**
     * Enumerate conditions requiring an operator to resolve dependencies first.
     *
     * @return array<string, array{string}> Protected dependency cases.
     */
    public static function cleanupBlockers(): array
    {
        return [
            'current public site' => ['site'],
            'public address without routing inventory' => ['external-address'],
            'pending custom address' => ['pending-address'],
            'worker operation in progress' => ['site-task'],
            'native R2 restore credentials' => ['backup'],
            'site assigned to R2' => ['backup-location'],
            'legacy site inheriting R2' => ['legacy-backup-location'],
            'selected mail sender' => ['mail-sender'],
            'uncertain tunnel reservation' => ['uncertain'],
        ];
    }

    /**
     * Require additional confirmation without weakening ordinary disconnect.
     *
     * @return void
     */
    public function test_cleanup_requires_typed_confirmation_and_regular_disconnect_does_not_delete(): void
    {
        $this->unusedResources();
        $this->delete('/integrations/cloudflare/connection', ['confirmed' => '1', 'cleanup' => '1'])
            ->assertSessionHasErrors('cleanup_confirmation');
        $this->delete('/integrations/cloudflare/connection', ['confirmed' => '1', 'cleanup' => '0'])
            ->assertSessionHasErrors('connection');
        Http::assertNothingSent();
    }

    /**
     * Preserve partial progress; a retry re-reads the mismatched record and changes nothing.
     *
     * @return void
     */
    public function test_partial_cleanup_retains_credentials_and_blocks_new_provisioning(): void
    {
        $fixture = $this->unusedResources();
        $this->fakeResources($fixture, foreignDns: true);
        $this->delete('/integrations/cloudflare/connection', $this->confirmation())
            ->assertSessionHasErrors('connection');
        $this->assertTrue($fixture['integration']->fresh()->connected());
        $this->assertTrue($fixture['integration']->fresh()->settings['cleanup_pending']);
        $this->assertNotEmpty($fixture['integration']->fresh()->credentials);
        $this->assertDatabaseCount('cloudflare_hostnames', 0);
        $this->assertDatabaseHas('cloudflare_routes', ['id' => $fixture['route']->id, 'state' => 'deleting']);
        $this->assertFalse(app(CloudflareApi::class)->automaticDomains());
        $this->get('/integrations/cloudflare')->assertOk()->assertSee('Use Check and fix on any tunnel below that needs it');
        $count = count(Http::recorded());
        $this->delete('/integrations/cloudflare/connection', $this->confirmation())
            ->assertSessionHasErrors('connection');
        $this->assertSame(['GET'], collect(Http::recorded())->skip($count)->map(fn ($pair) => $pair[0]->method())->unique()->values()->all());
        $this->assertDatabaseHas('cloudflare_routes', ['id' => $fixture['route']->id, 'state' => 'deleting']);
        $count = count(Http::recorded());
        try {
            app(CloudflareApi::class)->request('POST', '/zones/'.str_repeat('b', 32).'/custom_hostnames', [], true);
            $this->fail('Provisioning was allowed during incomplete cleanup.');
        } catch (CloudflareOperationException $exception) {
            $this->assertStringContainsString('Automatic domain provisioning is paused', $exception->getMessage());
        }
        $this->assertCount($count, Http::recorded());
        $this->put('/integrations/cloudflare', ['service' => 'domains', 'zone_id' => str_repeat('b', 32)])
            ->assertSessionHasErrors('connection');
        Http::assertNotSent(fn ($request) => $request->method() === 'DELETE' && str_contains($request->url(), '/dns_records/'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/r2/'));
    }

    /**
     * Retain an ambiguous tunnel deletion, then resume cleanup by confirming its outcome instead of repeating it.
     *
     * @return void
     */
    public function test_unconfirmed_tunnel_deletion_retains_its_reservation_and_credentials(): void
    {
        $fixture = $this->unusedResources();
        $this->fakeResources($fixture, unconfirmedTunnelDeletion: true);
        $this->delete('/integrations/cloudflare/connection', $this->confirmation())
            ->assertSessionHasErrors('connection');
        $this->assertTrue($fixture['integration']->fresh()->connected());
        $this->assertTrue($fixture['integration']->fresh()->settings['cleanup_pending']);
        $this->assertDatabaseHas('cloudflare_deployments', ['id' => $fixture['deployment']->id, 'state' => 'deleting']);
        $this->assertDatabaseCount('cloudflare_routes', 0);
        $tunnelDeletes = fn () => count(Http::recorded(fn ($request) => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/cfd_tunnel/'.$fixture['deployment']->tunnel_id)));
        $this->assertSame(1, $tunnelDeletes());
        $this->delete('/integrations/cloudflare/connection', $this->confirmation())
            ->assertSessionHasNoErrors();
        $this->assertSame(1, $tunnelDeletes());
        $this->assertDatabaseCount('cloudflare_deployments', 0);
        $this->assertFalse($fixture['integration']->fresh()->connected());
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/r2/'));
    }

    /**
     * Build unused owned routing and a separate legacy worker tunnel.
     *
     * @return array<string, mixed> The saved resources and their original environment.
     */
    private function unusedResources(): array
    {
        $integration = Integration::create([
            'provider' => 'cloudflare', 'enabled' => true,
            'credentials' => ['token' => 'read-token', 'write_token' => 'write-token'],
            'settings' => ['connected' => true, 'domains_enabled' => true, 'automatic_domains' => true,
                'account_id' => str_repeat('a', 32), 'zone_id' => str_repeat('b', 32), 'zone_name' => 'example.com',
                'instance_id' => 'cleanup-test', 'r2_bucket' => 'keep-this-bucket'],
        ]);
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('w', 32)]);
        $worker->forceFill(['cloudflare_enabled' => true])->saveOrFail();
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $site = $organization->sites()->create(['application' => 'meros', 'title' => 'Theme', 'slug' => 'theme']);
        $environment = $site->environments()->create([
            'name' => 'development', 'worker_connection_id' => $worker->id, 'worker_site_slug' => 'theme',
            'url' => 'http://localhost:18082', 'port' => 18082, 'status' => 'ready', 'worker_claim_confirmed' => true,
        ]);
        $deployment = CloudflareDeployment::create([
            'worker_key' => 'worker:'.$worker->id, 'worker_connection_id' => $worker->id,
            'account_id' => str_repeat('a', 32), 'zone_id' => str_repeat('b', 32),
            'name' => 'aeris-test', 'state' => 'running', 'tunnel_id' => '11111111-1111-4111-8111-111111111111',
        ]);
        $route = $deployment->routes()->create([
            'hostname' => 'theme.example.com', 'origin' => 'http://localhost:18082', 'kind' => 'site',
            'site_environment_id' => $environment->id, 'state' => 'configured',
        ]);
        $domain = $organization->domains()->create(['hostname' => 'customer.example.net', 'verification_token' => str_repeat('v', 64)]);
        $hostname = $domain->cloudflareHostname()->create([
            'zone_id' => str_repeat('b', 32), 'request_key' => '22222222-2222-4222-8222-222222222222',
            'state' => 'recorded', 'site_environment_id' => $environment->id, 'target_hostname' => 'theme.example.com',
        ]);
        $hostname->forceFill(['remote_id' => '33333333-3333-4333-8333-333333333333'])->saveOrFail();
        $deployment->routes()->create([
            'hostname' => $domain->hostname, 'origin' => 'http://localhost:18082', 'kind' => 'custom',
            'site_environment_id' => $environment->id, 'state' => 'configured',
        ]);
        $legacyWorker = WorkerConnection::create(['name' => 'Legacy', 'url' => 'https://legacy.example', 'token' => str_repeat('l', 32)]);
        $legacy = $legacyWorker->cloudflareTunnel()->create([
            'account_id' => str_repeat('a', 32), 'request_key' => '44444444-4444-4444-8444-444444444444',
            'name' => 'aeris-legacy', 'state' => 'recorded',
        ]);
        $legacy->forceFill(['remote_id' => '55555555-5555-4555-8555-555555555555'])->saveOrFail();

        return compact('integration', 'worker', 'environment', 'deployment', 'route', 'domain', 'legacy');
    }

    /**
     * Simulate only the exact owned resources; unexpected provider calls fail visibly.
     *
     * @param  array<string, mixed>  $fixture  Recorded resource fixtures.
     * @param  bool  $foreignDns  Whether the saved DNS record has lost its ownership marker.
     * @param  bool  $unconfirmedTunnelDeletion  Whether tunnel deletion returns an ambiguous response.
     * @return void
     */
    private function fakeResources(array $fixture, bool $foreignDns = false, bool $unconfirmedTunnelDeletion = false): void
    {
        $config = ['ingress' => [
            ['hostname' => 'theme.example.com', 'service' => 'http://localhost:18082'],
            ['hostname' => 'customer.example.net', 'service' => 'http://localhost:18082'],
            ['service' => 'http_status:404'],
        ]];
        Http::fake(function ($request) use ($fixture, $foreignDns, $unconfirmedTunnelDeletion, &$config) {
            if (str_ends_with($request->url(), '/configurations')) {
                if ($request->method() === 'PUT') {
                    $config = $request['config'];
                }

                return Http::response(['success' => true, 'result' => ['config' => $config]]);
            }
            if (str_contains($request->url(), '/dns_records') && $request->method() === 'GET') {
                return Http::response(['success' => true, 'result' => [[
                    'id' => str_repeat('d', 32), 'name' => $fixture['route']->hostname, 'type' => 'CNAME',
                    'content' => $fixture['deployment']->tunnel_id.'.cfargotunnel.com',
                    'comment' => $foreignDns ? 'someone-else' : 'aeris:cleanup-test:route:'.$fixture['route']->id,
                ]]]);
            }
            if (str_starts_with($request->url(), 'https://api.cloudflare.com/') && $request->method() === 'DELETE') {
                if ($unconfirmedTunnelDeletion && str_ends_with($request->url(), '/cfd_tunnel/'.$fixture['deployment']->tunnel_id)) {
                    return Http::response(['success' => true, 'result' => []]);
                }

                return Http::response(['success' => true, 'result' => ['id' => basename($request->url())]]);
            }
            if ($request->method() === 'GET' && str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/cfd_tunnel')) {
                return Http::response(['success' => true, 'result' => []]);
            }
            if (str_ends_with($request->url(), '/v1/sites/theme/ingress')) {
                return Http::response(['status' => 'released']);
            }
            if (str_ends_with($request->url(), '/v1/cloudflare/connector')) {
                return Http::response($request->method() === 'DELETE'
                    ? ['running' => false, 'tunnel_id' => $fixture['deployment']->tunnel_id]
                    : ['available' => true, 'running' => false, 'enabled' => false]);
            }
            throw new RuntimeException('Unexpected cleanup request: '.$request->method().' '.$request->url());
        });
    }

    /**
     * Provide the explicit destructive-option confirmation.
     *
     * @return array<string, string> Disconnect form values.
     */
    private function confirmation(): array
    {
        return ['confirmed' => '1', 'cleanup' => '1', 'cleanup_confirmation' => 'CLEAN UP'];
    }
}
