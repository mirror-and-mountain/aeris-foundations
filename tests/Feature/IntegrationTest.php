<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Models\CloudflareDeployment;
use MM\Aeris\Models\Integration;
use MM\Aeris\Models\Organization;
use MM\Aeris\Models\Site;
use MM\Aeris\Models\User;
use MM\Aeris\Models\WorkerConnection;
use MM\Aeris\Services\CloudflareApi;
use MM\Aeris\Services\CloudflareOperationException;
use MM\Aeris\Services\CloudflareRouting;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class IntegrationTest extends TestCase
{
    use RefreshDatabase;
    use UsesPortalAuthentication;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortalAuthentication();
        $this->signInManager();
        config([
            'services.aeris_worker.local_portal_enabled' => true,
            'services.aeris_worker.url' => 'http://127.0.0.1:8081',
        ]);
        $this->withSession(['auth.password_confirmed_at' => time()]);
        Http::preventStrayRequests();
    }

    public function test_credentials_are_encrypted_write_only_and_not_flashed_on_validation_failure(): void
    {
        $data = [
            'enabled' => '1', 'token' => str_repeat('secret', 8),
            'account_id' => str_repeat('a', 32), 'zone_id' => str_repeat('b', 32),
            'base_domain' => 'sites.example.com', 'automatic_domains' => '0',
        ];
        $this->from('/management/integrations/cloudflare')->put('/management/integrations/cloudflare', $data)
            ->assertRedirect('/management/integrations/cloudflare')->assertSessionHasNoErrors();
        $record = Integration::firstOrFail();
        $this->assertSame($data['token'], $record->credentials['token']);
        $raw = DB::connection()->table('integrations')->value('credentials');
        $this->assertStringNotContainsString($data['token'], $raw);
        $this->get('/management/integrations/cloudflare')->assertOk()->assertDontSee($data['token']);
        $this->put('/management/integrations/cloudflare', array_replace($data, ['token' => '', 'write_token' => '']))
            ->assertSessionHasNoErrors();
        $this->assertSame($data['token'], $record->fresh()->credentials['token']);
        $this->put('/management/integrations/cloudflare', array_replace($data, ['zone_id' => 'invalid']))
            ->assertSessionHasErrors('zone_id');
        $this->assertNull(session('_old_input.token'));
        Http::assertNothingSent();
    }

    public function test_provider_failures_expose_only_safe_diagnostic_codes(): void
    {
        $this->integration();
        Http::fake(['api.cloudflare.com/*' => Http::response([
            'success' => false, 'errors' => [['code' => 10000, 'message' => 'sensitive provider detail']],
        ], 403)]);
        try {
            app(CloudflareApi::class)->request('POST', '/accounts/test/cfd_tunnel', [], true);
            $this->fail('A failed Cloudflare request was accepted.');
        } catch (CloudflareOperationException $exception) {
            $this->assertStringContainsString('HTTP 403; Cloudflare error codes: 10000', $exception->getMessage());
            $this->assertStringNotContainsString('sensitive provider detail', $exception->getMessage());
        }
    }

    public function test_cloudflare_setup_guide_explains_configuration_and_disabling(): void
    {
        $this->get('/management/integrations/cloudflare')->assertOk()
            ->assertSee('Setup guide')->assertSee('Zone ID')
            ->assertSee('Cloudflare Tunnel')->assertSee('SSL and Certificates')
            ->assertSee('tunnel and DNS write permissions are checked when those operations run')
            ->assertSee('does not stop running connectors or remove DNS records')
            ->assertSee('Stop managed connector');
    }

    public function test_global_integration_settings_are_not_available_to_scoped_operators(): void
    {
        auth('management')->user()->update(['role' => PortalRole::OrganizationManager]);
        $this->get('/management/integrations')->assertForbidden();
        $this->put('/management/integrations/cloudflare', [])->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_dns_conflicts_do_not_change_existing_dns_or_tunnel_ingress(): void
    {
        $this->integration();
        $deployment = $this->deployment();
        $route = $deployment->routes()->create(['hostname' => 'dev.example.sites.example.com', 'origin' => 'http://localhost:18082', 'kind' => 'site']);
        Http::fake(['api.cloudflare.com/client/v4/zones/*/dns_records*' => Http::response([
            'success' => true, 'result' => [['name' => $route->hostname, 'type' => 'A', 'content' => '192.0.2.1']],
        ])]);
        try {
            app(CloudflareRouting::class)->reconcile($route);
            $this->fail('An unrelated DNS record was adopted.');
        } catch (CloudflareOperationException $exception) {
            $this->assertStringContainsString('not owned', $exception->getMessage());
        }
        Http::assertSentCount(1);
        $this->assertSame('error', $route->fresh()->state);
    }

    public function test_reconciliation_preserves_unmanaged_ingress_and_recovers_owned_dns_without_duplicates(): void
    {
        $this->integration();
        $deployment = $this->deployment();
        $route = $deployment->routes()->create(['hostname' => 'dev.example.sites.example.com', 'origin' => 'http://localhost:18082', 'kind' => 'site']);
        $existing = [
            'id' => str_repeat('c', 32), 'type' => 'CNAME', 'name' => $route->hostname,
            'content' => $deployment->tunnel_id.'.cfargotunnel.com', 'proxied' => true,
            'comment' => 'aeris:instance:route:'.$route->id,
        ];
        Http::fake(function ($request) use ($existing) {
            if (str_contains($request->url(), '/dns_records')) {
                return Http::response(['success' => true, 'result' => [$existing]]);
            }
            if ($request->method() === 'GET') {
                return Http::response(['success' => true, 'result' => ['config' => [
                    'ingress' => [['hostname' => 'other.example.com', 'service' => 'http://localhost:9000'], ['service' => 'http_status:404']],
                    'warp-routing' => ['enabled' => true],
                ]]]);
            }

            return Http::response(['success' => true, 'result' => []]);
        });
        app(CloudflareRouting::class)->reconcile($route);
        $this->assertSame('configured', $route->fresh()->state);
        $this->assertSame($existing['id'], $route->fresh()->dns_id);
        Http::assertSent(fn ($request) => $request->method() === 'PUT'
            && $request['config']['ingress'] === [
                ['hostname' => $route->hostname, 'service' => $route->origin],
                ['hostname' => 'other.example.com', 'service' => 'http://localhost:9000'],
                ['service' => 'http_status:404'],
            ] && $request['config']['warp-routing']['enabled'] === true);
        Http::assertNotSent(fn ($request) => $request->method() === 'POST');
    }

    public function test_new_tunnel_with_empty_initial_configuration_can_publish_its_first_route(): void
    {
        $this->integration();
        $deployment = $this->deployment();
        $route = $deployment->routes()->create(['hostname' => 'dev.example.sites.example.com', 'origin' => 'http://localhost:18082', 'kind' => 'site']);
        Http::fake(function ($request) use ($deployment) {
            if (str_contains($request->url(), '/dns_records')) {
                return Http::response(['success' => true, 'result' => $request->method() === 'GET'
                    ? [] : $request->data() + ['id' => str_repeat('c', 32)]]);
            }

            return Http::response(['success' => true, 'result' => $request->method() === 'GET'
                ? ['tunnel_id' => $deployment->tunnel_id, 'version' => 0, 'config' => null, 'source' => 'cloudflare']
                : $request->data()]);
        });
        app(CloudflareRouting::class)->reconcile($route);
        $this->assertSame('configured', $route->fresh()->state);
        Http::assertSent(fn ($request) => $request->method() === 'PUT' && $request['config']['ingress'] === [
            ['hostname' => $route->hostname, 'service' => $route->origin], ['service' => 'http_status:404'],
        ]);
    }

    #[DataProvider('routeKinds')]
    public function test_stale_reconciliation_does_not_restore_a_deleting_route(string $kind): void
    {
        $this->integration();
        $deployment = $this->deployment();
        $route = $deployment->routes()->create(['hostname' => 'site.example.com', 'origin' => 'http://localhost:18082',
            'kind' => $kind, 'state' => 'configured']);
        $deployment->routes()->whereKey($route->id)->update(['state' => 'deleting']);
        Http::fake();
        try {
            $routing = app(CloudflareRouting::class);
            $kind === 'custom' ? $routing->reconcileCustomHost($route) : $routing->reconcile($route);
            $this->fail('A deleting route was reconciled from a stale snapshot.');
        } catch (CloudflareOperationException $exception) {
            $this->assertNotSame('', $exception->getMessage());
        }
        $this->assertSame('deleting', $route->fresh()->state);
        Http::assertNothingSent();
    }

    public static function routeKinds(): array
    {
        return ['vanity' => ['site'], 'custom' => ['custom']];
    }

    #[DataProvider('siteTypes')]
    public function test_automatic_vanity_domains_are_provisioned_for_local_and_organization_sites(bool $organizationSite): void
    {
        config(['services.aeris_worker.token' => str_repeat('w', 32), 'aeris.user_site_provisioning_enabled' => true,
            'aeris.organizations_enabled' => true, 'aeris.users_enabled' => true]);
        $this->integration();
        $integration = Integration::firstOrFail();
        $settings = $integration->settings;
        $settings['automatic_domains'] = true;
        $settings['base_domain'] = 'sites.example.com';
        $integration->update(['settings' => $settings]);
        $deployment = $this->deployment();
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('w', 32)]);
        $deployment->update(['worker_key' => 'worker:'.$worker->id, 'worker_connection_id' => $worker->id]);
        $path = '/management/sites';
        if ($organizationSite) {
            $organization = Organization::create(['name' => 'User', 'slug' => 'user']);
            $organization->workerAssignments()->create(['worker_connection_id' => $worker->id]);
            $user = User::factory()->create();
            $user->organizations()->attach($organization, ['role' => 'owner']);
            $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
            $path = "/user/organizations/{$organization->id}/sites";
        }
        Http::fake(function ($request) use ($deployment) {
            if (str_ends_with($request->url(), '/v1/cloudflare/connector')) {
                return Http::response(['available' => true, 'running' => true, 'tunnel_id' => $deployment->tunnel_id]);
            }
            if (str_ends_with($request->url(), '/v1/sites')) {
                $this->assertSame('https://dev-example.sites.example.com', $request['public_url']);
                $this->assertTrue($request['managed_ingress']);

                return Http::response(['slug' => 'example', 'title' => 'Example', 'port' => 45678,
                    'url' => $request['public_url'], 'status' => 'provisioning', 'error' => null], 202);
            }
            if (str_contains($request->url(), '/dns_records')) {
                return Http::response(['success' => true, 'result' => $request->method() === 'GET' ? [] : $request->data() + ['id' => str_repeat('c', 32)]]);
            }
            if (str_contains($request->url(), '/configurations')) {
                return Http::response(['success' => true, 'result' => $request->method() === 'GET'
                    ? ['config' => ['ingress' => [['service' => 'http_status:404']]]]
                    : $request->data()]);
            }

            return Http::response(['success' => true, 'result' => ['id' => str_repeat('b', 32), 'name' => 'example.com', 'account' => ['id' => str_repeat('a', 32)]]]);
        });
        $this->post($path, ['slug' => 'example', 'title' => 'Example', 'auto_port' => '1',
            'admin_user' => 'admin', 'admin_email' => 'admin@example.test',
            'password' => 'example-password', 'password_confirmation' => 'example-password'] + ($organizationSite ? [] : ['worker_connection_id' => $worker->id]))
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseHas('site_environments', ['name' => 'development', 'url' => 'https://dev-example.sites.example.com', 'port' => 45678, 'worker_claim_confirmed' => true]);
        $this->assertDatabaseHas('site_address_claims', ['hostname' => 'dev-example.sites.example.com']);
        $this->assertDatabaseHas('cloudflare_routes', ['hostname' => 'dev-example.sites.example.com', 'origin' => 'http://localhost:45678', 'state' => 'configured']);
        $site = Site::where('slug', 'example')->firstOrFail();
        $this->delete($path.'/'.$site->id, ['confirmation' => 'example'])->assertRedirect()->assertSessionHasErrors('site');
        $this->assertModelExists($site);
        Http::assertNotSent(fn ($request) => $request->method() === 'DELETE' && str_contains($request->url(), '/v1/sites/'));
        if ($organizationSite) {
            $site = $organization->sites()->firstOrFail();
            $site->developmentEnvironment->update(['worker_deletion_pending' => true]);
            $this->post("/management/organizations/{$organization->id}/sites/{$site->id}/release-reservation",
                ['confirmation' => 'example', 'inspected' => '1'])->assertRedirect()->assertSessionHasErrors('site');
            $this->assertModelExists($site);
        }
    }

    public static function siteTypes(): array
    {
        return ['local' => [false], 'organization' => [true]];
    }

    public function test_automatic_tunnel_is_created_and_started_on_its_worker(): void
    {
        $this->integration();
        $integration = Integration::firstOrFail();
        $integration->update(['settings' => $integration->settings + ['automatic_domains' => true]]);
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('w', 32)]);
        $id = '12345678-1234-1234-1234-123456789abc';
        Http::fake(function ($request) use ($id) {
            if (str_ends_with($request->url(), '/v1/cloudflare/connector')) {
                return Http::response($request->method() === 'GET'
                    ? ['available' => true, 'running' => false]
                    : ['available' => true, 'running' => true, 'tunnel_id' => $id]);
            }
            if (str_ends_with($request->url(), '/token')) {
                return Http::response(['success' => true, 'result' => str_repeat('t', 32)]);
            }

            return Http::response(['success' => true, 'result' => ['id' => $id, 'name' => $request['name']]]);
        });
        app(CloudflareRouting::class)->ensureWorkerTunnel($worker->id);
        $deployment = CloudflareDeployment::where('worker_connection_id', $worker->id)->firstOrFail();
        $this->assertSame('running', $deployment->state);
        $this->assertSame($id, $deployment->tunnel_id);
        Http::assertSent(fn ($request) => $request->method() === 'PUT'
            && $request->url() === 'https://worker.example/v1/cloudflare/connector' && $request['tunnel_id'] === $id);
    }

    public function test_unavailable_cloudflared_does_not_create_a_tunnel(): void
    {
        $this->integration();
        $integration = Integration::firstOrFail();
        $integration->update(['settings' => $integration->settings + ['automatic_domains' => true]]);
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('w', 32)]);
        Http::fake(['worker.example/*' => Http::response(['available' => false, 'running' => false])]);
        try {
            app(CloudflareRouting::class)->ensureWorkerTunnel($worker->id);
            $this->fail('Provisioning succeeded without cloudflared.');
        } catch (CloudflareOperationException $exception) {
            $this->assertStringContainsString('Install cloudflared', $exception->getMessage());
        }
        $this->assertDatabaseCount('cloudflare_deployments', 0);
        Http::assertSentCount(1);
    }

    public function test_uncertain_automatic_tunnel_creation_does_not_retry_the_provider_mutation(): void
    {
        $this->integration();
        $integration = Integration::firstOrFail();
        $integration->update(['settings' => $integration->settings + ['automatic_domains' => true]]);
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('w', 32)]);
        $providerAttempts = 0;
        Http::fake(function ($request) use (&$providerAttempts) {
            if (str_ends_with($request->url(), '/v1/cloudflare/connector')) {
                return Http::response(['available' => true, 'running' => false]);
            }

            $providerAttempts++;
            throw new ConnectionException('timeout');
        });
        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                app(CloudflareRouting::class)->ensureWorkerTunnel($worker->id);
                $this->fail('An uncertain tunnel creation was accepted.');
            } catch (CloudflareOperationException $exception) {
                $this->assertNotSame('', $exception->getMessage());
            }
        }
        $this->assertDatabaseHas('cloudflare_deployments', ['worker_connection_id' => $worker->id, 'state' => 'uncertain']);
        $this->assertSame(1, $providerAttempts);
    }

    public function test_connector_start_fences_concurrent_stop_and_retains_uncertain_worker_outcome(): void
    {
        $this->integration();
        $deployment = $this->deployment();
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('w', 32)]);
        $deployment->update(['worker_connection_id' => $worker->id]);
        $routing = app(CloudflareRouting::class);
        Http::fake(function ($request) use ($deployment, $routing) {
            if (str_ends_with($request->url(), '/token')) {
                return Http::response(['success' => true, 'result' => str_repeat('t', 32)]);
            }
            if ($request->method() === 'GET') {
                return Http::response(['available' => true, 'running' => true, 'tunnel_id' => $deployment->tunnel_id]);
            }
            try {
                $routing->stop($deployment);
                $this->fail('A concurrent stop bypassed the start fence.');
            } catch (CloudflareOperationException $exception) {
                $this->assertStringContainsString('Resolve', $exception->getMessage());
            }
            throw new ConnectionException('timeout');
        });
        try {
            $routing->start($deployment);
            $this->fail('An uncertain connector start was accepted.');
        } catch (RuntimeException $exception) {
            $this->assertNotSame('', $exception->getMessage());
        }
        $this->assertSame('starting', $deployment->fresh()->state);
        $path = "/management/integrations/cloudflare/tunnels/{$deployment->id}/recover-connector";
        $this->post($path, ['confirmation' => $deployment->name])->assertSessionHasErrors('inspected');
        Http::assertSentCount(1);
        $this->post($path, ['confirmation' => $deployment->name, 'inspected' => '1'])->assertSessionHasNoErrors();
        $this->assertSame('running', $deployment->fresh()->state);
        Http::assertSentCount(2);
    }

    public function test_deletion_fences_new_routes_and_retains_an_unconfirmed_stop(): void
    {
        $this->integration();
        $deployment = $this->deployment();
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('w', 32)]);
        $deployment->update(['worker_connection_id' => $worker->id]);
        $routing = app(CloudflareRouting::class);
        Http::fake(function ($request) use ($deployment, $routing) {
            if (str_contains($request->url(), '/zones/')) {
                return Http::response(['success' => true, 'result' => [
                    'id' => $deployment->zone_id, 'name' => 'example.com', 'account' => ['id' => $deployment->account_id],
                ]]);
            }
            try {
                $routing->reserve($deployment, 'site.example.com', 'http://localhost:18082', 'site');
                $this->fail('A route was reserved while the tunnel was being deleted.');
            } catch (CloudflareOperationException $exception) {
                $this->assertStringContainsString('Resolve', $exception->getMessage());
            }
            throw new ConnectionException('timeout');
        });
        try {
            $routing->delete($deployment, $deployment->name);
            $this->fail('An uncertain connector stop was accepted.');
        } catch (RuntimeException $exception) {
            $this->assertNotSame('', $exception->getMessage());
        }
        $this->assertSame('deleting', $deployment->fresh()->state);
        $this->assertDatabaseCount('cloudflare_routes', 0);
        Http::assertNotSent(fn ($request) => $request->method() === 'DELETE' && str_contains($request->url(), '/cfd_tunnel/'));
    }

    public function test_confirmed_tunnel_deletion_forgets_its_disabled_worker_connector(): void
    {
        $this->integration();
        $deployment = $this->deployment();
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('w', 32)]);
        $deployment->update(['worker_connection_id' => $worker->id]);
        $operations = [];
        Http::fake(function ($request) use ($deployment, &$operations) {
            $operations[] = $request->method().' '.parse_url($request->url(), PHP_URL_HOST);
            if (str_contains($request->url(), '/cfd_tunnel/')) {
                return Http::response(['success' => true, 'result' => ['id' => $deployment->tunnel_id]]);
            }

            return Http::response($request->method() === 'DELETE'
                ? ['running' => false, 'enabled' => false, 'tunnel_id' => $deployment->tunnel_id]
                : ['running' => false, 'enabled' => false]);
        });
        app(CloudflareRouting::class)->delete($deployment, $deployment->name);
        $this->assertSame(['DELETE worker.example', 'DELETE api.cloudflare.com', 'POST worker.example'], $operations);
        $this->assertNull($deployment->fresh());
    }

    #[DataProvider('deletionRecoveryCases')]
    public function test_inspected_deletion_recovery_never_repeats_a_mutation(bool $exists): void
    {
        $this->integration();
        $deployment = $this->deployment();
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('w', 32)]);
        $deployment->update(['worker_connection_id' => $worker->id, 'state' => 'deleting']);
        Http::fake(function ($request) use ($deployment, $exists) {
            if ($request->method() === 'POST') {
                return Http::response(['available' => true, 'running' => false, 'enabled' => false]);
            }

            return str_contains($request->url(), '/cfd_tunnel')
                ? Http::response(['success' => true, 'result' => $exists ? [['name' => $deployment->name, 'id' => $deployment->tunnel_id]] : []])
                : Http::response(['available' => true, 'running' => false, 'enabled' => false, 'tunnel_id' => $deployment->tunnel_id]);
        });
        $path = "/management/integrations/cloudflare/tunnels/{$deployment->id}/recover-deletion";
        $this->post($path, ['confirmation' => $deployment->name])->assertSessionHasErrors('inspected');
        Http::assertNothingSent();
        $this->post($path, ['confirmation' => $deployment->name, 'inspected' => '1'])->assertSessionHasNoErrors();
        if ($exists) {
            $this->assertSame('configured', $deployment->fresh()->state);
        } else {
            $this->assertNull($deployment->fresh());
        }
        Http::assertNotSent(fn ($request) => $request->method() === 'DELETE');
        Http::assertSentCount($exists ? 2 : 3);
    }

    public static function deletionRecoveryCases(): array
    {
        return ['tunnel exists' => [true], 'tunnel absent' => [false]];
    }

    public function test_automatic_tunnel_does_not_replace_an_unowned_disabled_connector(): void
    {
        $this->integration();
        $integration = Integration::firstOrFail();
        $integration->update(['settings' => $integration->settings + ['automatic_domains' => true]]);
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('w', 32)]);
        Http::fake(['worker.example/*' => Http::response(['available' => true, 'running' => false,
            'enabled' => false, 'tunnel_id' => '22345678-1234-1234-1234-123456789abc'])]);
        try {
            app(CloudflareRouting::class)->ensureWorkerTunnel($worker->id);
            $this->fail('An unowned disabled connector was replaced.');
        } catch (CloudflareOperationException $exception) {
            $this->assertStringContainsString('already has a managed connector', $exception->getMessage());
        }
        $this->assertDatabaseCount('cloudflare_deployments', 0);
        Http::assertSentCount(1);
    }

    private function integration(): void
    {
        Integration::create([
            'provider' => 'cloudflare', 'enabled' => true,
            'credentials' => ['token' => str_repeat('r', 32), 'write_token' => str_repeat('w', 32)],
            'settings' => ['account_id' => str_repeat('a', 32), 'zone_id' => str_repeat('b', 32), 'instance_id' => 'instance'],
        ]);
    }

    private function deployment(): CloudflareDeployment
    {
        return CloudflareDeployment::create([
            'worker_key' => 'default', 'account_id' => str_repeat('a', 32), 'zone_id' => str_repeat('b', 32),
            'tunnel_id' => '12345678-1234-1234-1234-123456789abc', 'name' => 'aeris-test', 'state' => 'configured',
        ]);
    }
}
