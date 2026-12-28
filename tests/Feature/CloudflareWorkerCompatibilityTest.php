<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareDeployment;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareRouting;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareWorkerCompatibility;
use MM\Aeris\Integrations\Models\Integration;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Users\Models\User;
use MM\Aeris\Workers\Models\WorkerConnection;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class CloudflareWorkerCompatibilityTest extends TestCase
{
    use RefreshDatabase;
    use UsesPortalAuthentication;

    /**
     * Configure authorized local portal requests without contacting real workers.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortalAuthentication();
        $this->signInManager();
        config(['services.aeris_worker.local_portal_enabled' => true,
            'services.aeris_worker.url' => 'http://127.0.0.1:8081',
            'aeris.users_enabled' => true,
            'aeris.user_site_provisioning_enabled' => true]);
        $this->withSession(['auth.password_confirmed_at' => time()]);
        Http::preventStrayRequests();
    }

    /**
     * Describe incomplete Cloudflare setup without labelling an online worker down.
     *
     * @return void
     */
    public function test_worker_page_distinguishes_cloudflare_readiness_from_worker_health(): void
    {
        $this->cloudflare();
        $worker = $this->worker();
        $worker->forceFill(['cloudflare_enabled' => true, 'connection_status' => 'online', 'checked_at' => now()])->saveOrFail();

        $this->get(route('workers.show', $worker))->assertOk()
            ->assertSee('Cloudflare readiness')->assertSee('Setup or check needed')
            ->assertDontSee('action="'.route('integrations.cloudflare.workers.save', $worker).'"', false)->assertSee('Test compatibility')
            ->assertSee('This does not mean the worker is down.')
            ->assertDontSee('Not operational');
        $this->assertSame('online', $worker->fresh()->connection_status);
        Http::assertNothingSent();
    }

    /**
     * Persist installation changes while invalidating stale or changed-connection observations.
     *
     * @return void
     */
    public function test_worker_checks_persist_and_can_detect_cloudflared_installed_later(): void
    {
        $this->cloudflare();
        $worker = $this->worker();
        $path = "/integrations/cloudflare/workers/{$worker->id}/check";
        $available = false;
        $changeDuringCheck = false;
        Http::fake(function () use (&$available, &$changeDuringCheck, $worker) {
            if ($changeDuringCheck) {
                $worker->fresh()->update(['url' => 'https://changed.example']);
            }

            return Http::response(['available' => $available, 'running' => false]);
        });
        $this->postJson($path)->assertOk()->assertJsonPath('compatible', false);
        $this->assertFalse($worker->fresh()->cloudflare_compatible);
        $available = true;
        $this->postJson($path)->assertOk()->assertJsonPath('compatible', true);
        $this->assertTrue($worker->fresh()->cloudflare_compatible);
        $this->get(route('workers.show', $worker))->assertOk()->assertSee('action="'.route('integrations.cloudflare.workers.save', $worker).'"', false)
            ->assertDontSee('Local-only');
        $this->travel(6)->minutes();
        $this->assertNull(app(CloudflareWorkerCompatibility::class)->status($worker->fresh())['compatible']);
        $this->get(route('workers.show', $worker))->assertOk()->assertDontSee('action="'.route('integrations.cloudflare.workers.save', $worker).'"', false);
        $this->travelBack();
        $worker->refresh()->update(['token' => str_repeat('r', 32)]);
        $this->assertNull($worker->fresh()->cloudflare_compatible);
        $this->assertNull($worker->fresh()->cloudflare_checked_at);
        $changeDuringCheck = true;
        $this->postJson($path)->assertStatus(409);
        $this->assertNull($worker->fresh()->cloudflare_compatible);
    }

    /**
     * Never offer tunnel creation for known connectors or unresolved reservations.
     *
     * @return void
     */
    public function test_create_tunnel_action_requires_confirmed_absence_of_a_connector_and_reservation(): void
    {
        $this->cloudflare();
        $worker = $this->worker();
        $worker->forceFill([
            'cloudflare_compatible' => true, 'cloudflare_checked_at' => now(),
            'cloudflare_connector_status' => ['available' => true, 'running' => false, 'tunnel_id' => null],
        ])->saveOrFail();
        $action = 'action="'.route('integrations.cloudflare.workers.save', $worker).'"';
        $this->get(route('workers.show', $worker))->assertOk()->assertSee($action, false)
            ->assertSeeInOrder(['Test compatibility', '<button type="submit">Create Cloudflare tunnel</button>', 'Cloudflare integration'], false);

        foreach ([
            ['available' => true, 'running' => false, 'tunnel_id' => 'existing-tunnel'],
            ['available' => true, 'running' => true, 'tunnel_id' => null],
            ['available' => true, 'running' => false],
        ] as $connector) {
            $worker->forceFill(['cloudflare_connector_status' => $connector])->saveOrFail();
            $this->get(route('workers.show', $worker))->assertOk()->assertDontSee($action, false);
        }

        $worker->forceFill(['cloudflare_connector_status' => ['available' => true, 'running' => false, 'tunnel_id' => null]])->saveOrFail();
        $deployment = CloudflareDeployment::create([
            'worker_key' => 'worker:'.$worker->id, 'worker_connection_id' => $worker->id,
            'name' => 'Managed', 'account_id' => str_repeat('a', 32), 'zone_id' => str_repeat('b', 32),
            'state' => 'uncertain',
        ]);
        $this->get(route('workers.show', $worker))->assertOk()->assertDontSee($action, false);
        $deployment->update(['state' => 'running', 'tunnel_id' => '12345678-1234-1234-1234-123456789abc']);
        $this->get(route('workers.show', $worker))->assertOk()->assertDontSee($action, false);
        Http::assertNothingSent();
    }

    /**
     * Keep connectivity failure distinct from a confirmed missing executable.
     *
     * @return void
     */
    public function test_failed_worker_check_is_explicitly_unknown_and_never_exposes_diagnostics(): void
    {
        $worker = $this->worker();
        Http::fake(fn () => throw new ConnectionException('private-provider-diagnostic'));
        $this->postJson("/integrations/cloudflare/workers/{$worker->id}/check")
            ->assertStatus(503)->assertJsonPath('compatible', null)
            ->assertSee('could not be checked')->assertDontSee('private-provider-diagnostic')
            ->assertDontSee(str_repeat('w', 32));
        $this->assertNull($worker->fresh()->cloudflare_compatible);
        $this->assertNotNull($worker->fresh()->cloudflare_checked_at);
        $this->assertArrayNotHasKey('cloudflare_connector_status', $worker->fresh()->toArray());
    }

    /**
     * Scope customer checks to their actual assigned hosting worker.
     *
     * @return void
     */
    public function test_organization_worker_checks_enforce_assignment_and_operator_role(): void
    {
        $worker = $this->worker();
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $manager = User::factory()->create(['role' => 'organization_manager']);
        $manager->organizationAssignments()->create(['organization_id' => $organization->id]);
        $organization->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        $path = "/organizations/{$organization->id}/sites/workers/{$worker->id}/domains/check";
        session()->forget('auth.password_confirmed_at');
        $this->actingAs($manager, 'web')->post($path)->assertRedirect('/confirm-password');
        Http::fake(['worker.example/*' => Http::response(['available' => true, 'running' => false])]);
        $this->withSession(['auth.password_confirmed_at' => time()])->postJson($path)->assertOk()->assertJsonPath('compatible', true);
        $manager->organizationAssignments()->delete();
        $this->postJson($path)->assertNotFound();
        $manager->update(['role' => 'view_only']);
        $this->postJson($path)->assertForbidden();
        Http::assertSentCount(1);
    }

    /**
     * Do not turn a tunnel setup request into provider writes before service enablement.
     *
     * @return void
     */
    public function test_tunnel_setup_requires_enabled_domains(): void
    {
        $worker = $this->worker();
        $path = "/integrations/cloudflare/workers/{$worker->id}/tunnel";
        $this->post($path)->assertSessionHasErrors('worker');
        Integration::create(['provider' => 'cloudflare', 'enabled' => true,
            'credentials' => ['token' => 'r2-token'], 'settings' => ['connected' => true,
                'account_id' => str_repeat('a', 32), 'storage_enabled' => true, 'domains_enabled' => false]]);
        $this->post($path)->assertSessionHasErrors('worker');
        Http::assertNothingSent();
    }

    /**
     * Keep local workers independent of cloudflared even when the portal has Cloudflare.
     *
     * @return void
     */
    public function test_only_explicitly_assigned_workers_receive_vanity_addresses(): void
    {
        $worker = $this->worker();
        $this->cloudflare();
        $routing = app(CloudflareRouting::class);
        $this->assertNull($routing->siteUrl('example', 'development', $worker->id));
        $worker->forceFill(['cloudflare_enabled' => true])->saveOrFail();
        $this->assertSame('https://example-dev.example.com', $routing->siteUrl('example', 'development', $worker->id));
        Integration::firstOrFail()->update(['enabled' => false]);
        $this->assertNull($routing->siteUrl('example', 'development', $worker->id));
        Http::assertNothingSent();
    }

    /**
     * Distinguish an installed executable from a fresh, correctly connected managed tunnel.
     *
     * @return void
     */
    public function test_operational_status_requires_assignment_and_a_fresh_matching_running_connector(): void
    {
        $worker = $this->worker();
        $this->cloudflare();
        $worker->forceFill(['cloudflare_enabled' => true])->saveOrFail();
        $deployment = CloudflareDeployment::create(['worker_key' => 'worker:'.$worker->id, 'worker_connection_id' => $worker->id,
            'name' => 'Managed', 'account_id' => str_repeat('a', 32), 'zone_id' => str_repeat('b', 32),
            'state' => 'running', 'tunnel_id' => '12345678-1234-1234-1234-123456789abc']);
        $running = false;
        Http::fake(function () use (&$running, $deployment) {
            return Http::response(['available' => true, 'running' => $running, 'tunnel_id' => $deployment->tunnel_id]);
        });
        $path = "/integrations/cloudflare/workers/{$worker->id}/check";
        $this->postJson($path)->assertOk()->assertJsonPath('compatible', true)->assertJsonPath('operational', false);
        $running = true;
        $this->postJson($path)->assertOk()->assertJsonPath('operational', true)->assertJsonPath('mode', 'cloudflare');
        $this->get(route('workers.show', $worker))->assertOk()->assertSee('Cloudflare ready')
            ->assertDontSee('Compatible with vanity and custom domains: cloudflared is available.');
        $this->travel(6)->minutes();
        $this->assertFalse(app(CloudflareWorkerCompatibility::class)->status($worker->fresh())['operational']);
        $this->travelBack();
        $worker->forceFill(['cloudflare_enabled' => false])->saveOrFail();
        $this->assertSame('local', app(CloudflareWorkerCompatibility::class)->status($worker)['mode']);
    }

    /**
     * Serialize deprovisioning with site dependencies without renaming or deleting live sites.
     *
     * @return void
     */
    public function test_local_only_assignment_and_service_disable_are_blocked_while_public_sites_depend_on_them(): void
    {
        $worker = $this->worker();
        $this->cloudflare();
        $worker->forceFill(['cloudflare_enabled' => true])->saveOrFail();
        $this->put('/integrations/cloudflare', ['service' => 'domains', 'operation' => 'save',
            'enabled' => '0', 'zone_id' => str_repeat('b', 32)])->assertSessionHasErrors('enabled');
        $site = Site::create(['application' => 'meros', 'slug' => 'example', 'title' => 'Example']);
        $environment = $site->environments()->create(['name' => 'development', 'worker_site_slug' => 'example',
            'worker_connection_id' => $worker->id, 'url' => 'https://example-dev.example.com', 'status' => 'ready']);
        $path = "/integrations/cloudflare/workers/{$worker->id}";
        $this->put($path, ['mode' => 'local'])->assertSessionHasErrors('mode');
        $this->assertTrue($worker->fresh()->cloudflare_enabled);
        $this->assertSame('https://example-dev.example.com', $environment->fresh()->url);
        $environment->deleteOrFail();
        $this->put($path, ['mode' => 'local'])->assertSessionHasErrors('mode');
        $this->assertTrue($worker->fresh()->cloudflare_enabled);
        Http::assertNothingSent();
    }

    /**
     * Retain a possibly created provider tunnel without assigning an unverified worker.
     *
     * @return void
     */
    public function test_uncertain_worker_setup_retains_its_tunnel_reservation_for_inspection(): void
    {
        $worker = $this->worker();
        $this->cloudflare();
        Http::fake(function ($request) {
            if (str_ends_with($request->url(), '/v1/cloudflare/connector')) {
                return Http::response(['available' => true, 'running' => false]);
            }
            throw new ConnectionException('private-provider-diagnostic');
        });
        $this->put("/integrations/cloudflare/workers/{$worker->id}", ['mode' => 'cloudflare'])
            ->assertSessionHasErrors('worker');
        $this->assertFalse($worker->fresh()->cloudflare_enabled);
        $this->assertDatabaseHas('cloudflare_deployments', ['worker_connection_id' => $worker->id, 'state' => 'uncertain']);
    }

    /**
     * Save an enabled verified domain service without real provider credentials.
     *
     * @return void
     */
    private function cloudflare(): void
    {
        Integration::create(['provider' => 'cloudflare', 'enabled' => true,
            'credentials' => ['token' => 'read-token', 'write_token' => 'write-token'], 'settings' => [
                'connected' => true, 'account_id' => str_repeat('a', 32), 'zone_id' => str_repeat('b', 32),
                'zone_name' => 'example.com', 'zone_verified' => true, 'domains_enabled' => true,
            ]]);
    }

    /**
     * Create one registered worker with private credentials.
     *
     * @param  string  $name  Display name.
     * @param  string  $url  API endpoint.
     * @return WorkerConnection Registered worker.
     */
    private function worker(string $name = 'Worker', string $url = 'https://worker.example'): WorkerConnection
    {
        return WorkerConnection::create(['name' => $name, 'url' => $url, 'token' => str_repeat('w', 32)]);
    }
}
