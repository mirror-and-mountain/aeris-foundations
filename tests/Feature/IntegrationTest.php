<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Models\CloudflareDeployment;
use MM\Aeris\Models\Integration;
use MM\Aeris\Models\Organization;
use MM\Aeris\Models\Site;
use MM\Aeris\Models\User;
use MM\Aeris\Models\WorkerConnection;
use MM\Aeris\Services\CloudflareOperationException;
use MM\Aeris\Services\CloudflareRouting;
use PHPUnit\Framework\Attributes\DataProvider;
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
        $path = '/management/sites';
        if ($organizationSite) {
            $organization = Organization::create(['name' => 'User', 'slug' => 'user']);
            $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('w', 32)]);
            $organization->workerAssignments()->create(['worker_connection_id' => $worker->id]);
            $deployment->update(['worker_key' => 'worker:'.$worker->id, 'worker_connection_id' => $worker->id]);
            $user = User::factory()->create();
            $user->organizations()->attach($organization, ['role' => 'owner']);
            $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
            $path = "/user/organizations/{$organization->id}/sites";
        }
        Http::fake(function ($request) {
            if (str_ends_with($request->url(), '/v1/sites')) {
                $this->assertSame('https://dev.example.sites.example.com', $request['public_url']);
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
            'password' => 'example-password', 'password_confirmation' => 'example-password'])
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseHas('site_environments', ['name' => 'development', 'url' => 'https://dev.example.sites.example.com', 'port' => 45678, 'worker_claim_confirmed' => true]);
        $this->assertDatabaseHas('site_address_claims', ['hostname' => 'dev.example.sites.example.com']);
        $this->assertDatabaseHas('cloudflare_routes', ['hostname' => 'dev.example.sites.example.com', 'origin' => 'http://localhost:45678', 'state' => 'configured']);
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
