<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use LogicException;
use MM\Aeris\Demos\Services\DemoFeature;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareR2Storage;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareSettingsLock;
use MM\Aeris\Integrations\Models\Integration;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Models\WorkerConnection;
use Mockery;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class SiteManagementTest extends TestCase
{
    use RefreshDatabase;
    use UsesPortalAuthentication;

    /**
     * Sign in an operator on the local portal with a registered worker.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeWorkerCapacity();

        $this->setUpPortalAuthentication();
        $this->signInManager();
        config([
            'services.aeris_worker.local_portal_enabled' => true,
            'services.aeris_worker.url' => 'http://127.0.0.1:8081',
            'services.aeris_worker.token' => str_repeat('a', 32),
        ]);
        WorkerConnection::create(['name' => 'Local', 'url' => 'http://127.0.0.1:8081', 'token' => str_repeat('a', 32)]);
    }

    /**
     * Keep settings locked through nested transactions and release at the outer scope.
     *
     * @return void
     */
    public function test_cloudflare_settings_lock_survives_nested_commit_and_releases_on_commit_or_rollback(): void
    {
        foreach (['commit', 'rollBack'] as $finish) {
            app(CloudflareSettingsLock::class)->synchronized(function () use ($finish): void {
                DB::beginTransaction();
                app(CloudflareSettingsLock::class)->transaction(function (): void {
                    $this->assertFalse(Cache::lock('cloudflare-integration-settings', 10)->get());
                });
                $this->assertFalse(Cache::lock('cloudflare-integration-settings', 10)->get());
                DB::$finish();
                $this->assertFalse(Cache::lock('cloudflare-integration-settings', 10)->get());
            });
            $other = Cache::lock('cloudflare-integration-settings', 10);
            $this->assertTrue($other->get());
            $other->release();
        }
        try {
            app(CloudflareSettingsLock::class)->transaction(fn () => throw new \RuntimeException('rollback'));
            $this->fail('The failed transaction must throw.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('rollback', $exception->getMessage());
        }
        $other = Cache::lock('cloudflare-integration-settings', 10);
        $this->assertTrue($other->get());
        $other->release();
    }

    /**
     * An earlier failing commit callback must not leave the settings lock held.
     *
     * @return void
     */
    public function test_cloudflare_settings_lock_releases_when_an_earlier_commit_callback_throws(): void
    {
        $connection = DB::connection();
        try {
            app(CloudflareSettingsLock::class)->synchronized(function () use ($connection): void {
                $connection->beginTransaction();
                $connection->transaction(function () use ($connection): void {
                    $connection->afterCommit(fn () => throw new \RuntimeException('earlier callback'));
                });
                app(CloudflareSettingsLock::class)->transaction(fn () => null);
                $connection->commit();
            });
            $this->fail('The earlier commit callback must throw.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('earlier callback', $exception->getMessage());
        }
        $other = Cache::lock('cloudflare-integration-settings', 10);
        $this->assertTrue($other->get(), 'The lock must be released even when an earlier callback fails.');
        $other->release();
    }

    /**
     * Refuse R2 assignments during cleanup and after account disconnection.
     *
     * @return void
     */
    public function test_unavailable_cloudflare_state_rejects_site_location_assignments(): void
    {
        $storage = Mockery::mock(CloudflareR2Storage::class)->makePartial();
        $storage->shouldReceive('owns')->andReturnUsing(fn (string $handle): bool => str_starts_with($handle, 'aeris-r2:'));
        PortalSetting::updateOrCreate(['id' => 1], ['portal_name' => 'Aeris', 'default_backup_location' => 'aeris-r2:one']);
        $storage->shouldReceive('verifiedLocations')->andReturn(['aeris-r2:one' => 'Private bucket']);
        $this->app->instance(CloudflareR2Storage::class, $storage);
        $integration = Integration::create(['provider' => 'cloudflare', 'enabled' => true, 'settings' => [
            'connected' => true, 'storage_enabled' => true, 'cleanup_pending' => true,
        ]]);
        $site = $this->organization()->sites()->create(['application' => 'meros', 'slug' => 'existing', 'title' => 'Existing', 'backup_location' => 'aeris']);
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $url = "/organizations/{$site->organization_id}/sites/{$site->id}/backup-location";
        $this->put($url, ['backup_location' => 'aeris-r2:one'])->assertSessionHasErrors('backup_location');
        $integration->update(['settings' => ['connected' => false, 'storage_enabled' => true]]);
        $this->put($url, ['backup_location' => 'aeris-r2:one'])->assertSessionHasErrors('backup_location');
        $this->assertSame('aeris', $site->fresh()->backup_location);
    }

    /**
     * Link public addresses from environment cards only.
     *
     * @return void
     */
    public function test_hosted_public_urls_have_site_and_admin_links_only_on_environment_cards(): void
    {
        config([
            'aeris.access_mode' => 'hosted',
            'app.url' => 'https://portal.example.test',
            'app.debug' => false,
            'session.secure' => true,
            'session.http_only' => true,
            'services.aeris_worker.url' => 'https://worker.example.test',
        ]);
        $site = $this->registeredSite(array_replace($this->workerSite(), ['url' => 'https://site.example.test']));
        Http::fake();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->get('https://portal.example.test/')->assertOk()
            ->assertDontSee('href="https://site.example.test"', false)
            ->assertDontSee('href="https://site.example.test/wp-admin/"', false);
        $this->get("https://portal.example.test/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk()
            ->assertSee('href="https://site.example.test"', false)
            ->assertSee('href="https://site.example.test/wp-admin/"', false)->assertSee('>running</span>', false);
        $app = $this->registeredSite(array_replace($this->workerSite(), [
            'application' => 'laravel', 'slug' => 'app', 'port' => 8083, 'url' => 'https://app.example.test',
        ]));
        $this->get("https://portal.example.test/organizations/{$app->organization_id}/sites/{$app->id}")->assertOk()
            ->assertSee('href="https://app.example.test"', false)
            ->assertDontSee('/wp-admin/', false);
    }

    /**
     * Refuse remote clients and foreign hosts on the local management portal.
     *
     * @return void
     */
    public function test_portal_rejects_non_local_clients_and_hosts(): void
    {
        Http::fake();
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1'])->get('/')->assertForbidden();
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])->get('http://attacker.example/')->assertForbidden();
        Http::assertNothingSent();
    }

    /**
     * Apply the local-only boundary to Livewire updates.
     *
     * @return void
     */
    public function test_livewire_updates_preserve_the_local_only_boundary(): void
    {
        Http::fake();
        $page = $this->get('/organizations')->assertOk();
        $this->assertMatchesRegularExpression('/wire:snapshot="([^"]+)"/', $page->getContent());
        preg_match('/wire:snapshot="([^"]+)"/', $page->getContent(), $matches);
        $snapshot = html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5);
        $payload = ['components' => [[
            'snapshot' => $snapshot,
            'updates' => [],
            'calls' => [['path' => '', 'method' => '$refresh', 'params' => []]],
        ]]];

        $this->withHeader('X-Livewire', 'true')->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->postJson(route('livewire.update'), $payload)->assertOk();
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1'])
            ->postJson(route('livewire.update'), $payload)->assertForbidden();
        $this->postJson(route('default-livewire.update'), $payload)->assertNotFound();
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])->post('/logout')->assertRedirect();
        $this->postJson(route('livewire.update'), $payload)->assertUnauthorized();
    }

    /**
     * Select a ready, routed organization site as the single demo source.
     *
     * @return void
     */
    public function test_demo_source_selects_a_ready_routed_organization_site_once(): void
    {
        PortalSetting::current()->fill(['demo_site_enabled' => true])->saveOrFail();
        $feature = Mockery::mock(DemoFeature::class);
        $feature->shouldReceive('assertCloudflareReady');
        $this->app->instance(DemoFeature::class, $feature);
        $source = $this->registeredSite(['slug' => 'example', 'title' => 'Example', 'port' => 8082,
            'url' => 'https://example.example.test', 'status' => 'ready']);
        $pending = $this->registeredSite(['slug' => 'pending', 'title' => 'Pending', 'port' => 8083,
            'url' => 'https://pending.example.test', 'status' => 'provisioning']);
        Http::fake();

        $this->get('/settings/demo')->assertOk()->assertSee('<option value="'.$source->id.'"', false)
            ->assertDontSee('<option value="'.$pending->id.'"', false);
        $this->post('/settings/demo/source', ['site_id' => $pending->id])
            ->assertSessionHasErrors(['site_id' => Copy::text('pages.settings.demo.source-invalid')]);
        $this->assertNull(PortalSetting::current()->demo_source_site_id);
        $this->post('/settings/demo/source', ['site_id' => $source->id])->assertRedirect(route('settings.demo'))
            ->assertSessionHasNoErrors()->assertSessionHas('status', Copy::text('pages.settings.demo.source-selected'));
        $this->assertSame($source->id, PortalSetting::current()->demo_source_site_id);
        $this->get('/settings/demo')->assertOk()
            ->assertSee(route('organizations.sites.show', [$source->organization_id, $source->id]), false);
        $this->post('/settings/demo/source', ['site_id' => $source->id])
            ->assertSessionHasErrors(['site_id' => Copy::text('pages.settings.demo.source-exists')]);
        Http::assertNothingSent();
    }

    /**
     * Only portal super administrators may select the source.
     *
     * @return void
     */
    public function test_demo_source_selection_is_restricted_to_super_administrators(): void
    {
        PortalSetting::current()->fill(['demo_site_enabled' => true])->saveOrFail();
        $site = $this->registeredSite(['slug' => 'example', 'title' => 'Example', 'port' => 8082,
            'url' => 'https://example.example.test', 'status' => 'ready']);
        $user = auth('web')->user();
        $user->role = PortalRole::ViewOnly;
        $user->saveOrFail();
        $this->post('/settings/demo/source', ['site_id' => $site->id])->assertForbidden();
        $this->assertNull(PortalSetting::current()->demo_source_site_id);
    }

    /**
     * Create the organization that owns test sites, assigned to the local worker.
     *
     * @return Organization Site owner.
     */
    private function organization(): Organization
    {
        $organization = Organization::firstOrCreate(['slug' => 'example-org'], ['name' => 'Example organization']);
        $organization->workerAssignments()->firstOrCreate(['worker_connection_id' => WorkerConnection::where('name', 'Local')->value('id')]);

        return $organization;
    }

    /**
     * Create a confirmed organization site placement on the local worker.
     *
     * @param  array<string, mixed>  $data  Worker site description.
     * @return Site Confirmed site.
     */
    private function registeredSite(array $data): Site
    {
        $site = $this->organization()->sites()->create(['application' => $data['application'] ?? 'meros', 'slug' => $data['slug'], 'title' => $data['title']]);
        $site->environments()->create([
            'name' => 'development', 'worker_site_slug' => $data['slug'],
            'worker_connection_id' => WorkerConnection::where('name', 'Local')->value('id'),
            'worker_claim_confirmed' => true, 'port' => $data['port'], 'url' => $data['url'], 'status' => $data['status'],
        ]);

        return $site;
    }

    /**
     * Describe a ready worker site.
     *
     * @return array<string, mixed> Worker site response.
     */
    /**
     * A site's application is required and fixed for the site's lifetime.
     *
     * @return void
     */
    public function test_site_application_is_registered_and_immutable(): void
    {
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example-org']);
        $site = $organization->sites()->create(['application' => 'meros', 'slug' => 'example', 'title' => 'Example']);
        $this->assertSame('meros', $site->hostedApplication()->id());
        foreach ([fn () => $site->update(['application' => 'laravel']),
            fn () => $organization->sites()->create(['application' => 'unknown', 'slug' => 'other', 'title' => 'Other'])] as $attempt) {
            try {
                $attempt();
                $this->fail('Sites must keep one registered application.');
            } catch (LogicException) {
            }
        }
        $this->assertSame('meros', $site->fresh()->application);
    }

    private function workerSite(): array
    {
        return ['application' => 'meros', 'slug' => 'example', 'title' => 'Example', 'port' => 8082, 'url' => 'http://localhost:8082', 'status' => 'ready'];
    }
}
