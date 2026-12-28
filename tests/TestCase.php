<?php

namespace Tests;

use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Http;
use Laravel\Fortify\FortifyServiceProvider;
use Livewire\LivewireServiceProvider;
use MM\Aeris\AerisServiceProvider;
use MM\Aeris\Applications\ApplicationRegistry;
use MM\Aeris\Applications\Meros\MerosApplication;
use MM\Aeris\CustomerPortal\Models\PortalPlan;
use MM\Aeris\Features\Models\FeatureConfiguration;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareRouting;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareWorkerCompatibility;
use MM\Aeris\Integrations\Models\Integration;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Workers\Models\Location;
use MM\Aeris\Workers\Models\ProviderSize;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Models\WorkerPool;
use MM\Aeris\Workers\Services\AerisWorker;
use Mockery;
use Mockery\MockInterface;
use Orchestra\Testbench\TestCase as BaseTestCase;
use Tests\Fixtures\TestApplication;

abstract class TestCase extends BaseTestCase
{
    /**
     * Set the portal-wide management MFA requirement; off needs no settings row because it is the default.
     *
     * @param  bool  $required  Whether operators must enrol in two-factor authentication.
     * @return void
     */
    protected function requireManagementMfa(bool $required): void
    {
        if (! $required && ! PortalSetting::query()->exists()) {
            return;
        }
        PortalSetting::current()->forceFill(['id' => 1, 'management_require_mfa' => $required])->save();
    }

    /**
     * Satisfy the site creation prerequisites: a connected Cloudflare account and a worker tunnel.
     *
     * @return MockInterface Routing double that accepts tunnel and publication calls.
     */
    protected function fakeCloudflareSiteRouting(): MockInterface
    {
        Integration::updateOrCreate(['provider' => 'cloudflare'], ['enabled' => true, 'settings' => [
            'connected' => true, 'domains_enabled' => true, 'zone_name' => 'example.test',
        ]]);
        $routing = Mockery::mock(CloudflareRouting::class)->shouldIgnoreMissing();
        $routing->shouldReceive('siteUrl')->andReturnUsing(fn (string $slug, string $environment): string => "https://{$slug}-{$environment}.example.test");
        $this->app->instance(CloudflareRouting::class, $routing);

        return $routing;
    }

    protected function fakeWorkerCapacity(): void
    {
        Http::fake(['*/v1/worker' => Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'resources' => $this->workerCapacity()])]);
    }

    protected function workerCapacity(): array
    {
        return [
            'host_id' => str_repeat('a', 32), 'configured' => true,
            'budget' => ['cpu_millis' => 100000, 'memory_mb' => 100000],
            'reserved' => ['cpu_millis' => 0, 'memory_mb' => 0],
            'remaining' => ['cpu_millis' => 100000, 'memory_mb' => 100000],
            'environment_reservations' => true,
            'disk_quota_supported' => false, 'disk_budget_mb' => 0, 'disk_reserved_mb' => 0, 'disk_remaining_mb' => 0,
        ];
    }

    /**
     * Report worker capacity with the environment-limit fields that sized pool placement requires.
     *
     * @return array<string, mixed> Worker resource status.
     */
    protected function poolWorkerCapacity(): array
    {
        return $this->workerCapacity() + ['environment_limit_supported' => true, 'max_environments' => 0,
            'environment_slots_used' => 0, 'environments_registered' => 0];
    }

    /**
     * Register an additional hosted application alongside Meros for the current test.
     *
     * @param  string  $id  Application ID.
     * @param  array<int, string>  $capabilities  Declared capabilities.
     * @return void
     */
    protected function registerTestApplication(string $id, array $capabilities = []): void
    {
        $this->app->instance(ApplicationRegistry::class,
            new ApplicationRegistry([MerosApplication::class, new TestApplication($id, $capabilities)]));
    }

    /**
     * Enable Web Hosting with a London pool for a machine size, returning the plan form placement fields.
     *
     * @param  string  $usage  Machine size usage, either shared or dedicated.
     * @return array{provider_size_id: int, location_ids: array<int, int>, applications: array<int, string>} Plan placement and application input.
     */
    protected function hostingPlacement(string $usage = 'shared'): array
    {
        FeatureConfiguration::updateOrCreate(['feature' => 'service:web-hosting', 'scope_key' => 'operator'],
            ['settings' => ['application_meros' => true]]);
        $location = Location::firstOrCreate(['name' => 'London']);
        $size = ProviderSize::where('name', 'Rock '.$usage)->first() ?? ProviderSize::forceCreate(['provider' => 'Katapult',
            'name' => 'Rock '.$usage, 'memory_gb' => 64, 'cpu_cores' => 32, 'storage_gb' => 500, 'usage' => $usage]);
        WorkerPool::serving($size->id, $location->id)
            ?? WorkerPool::create(['name' => $size->name.' · London', 'mode' => $usage, 'provider_size_id' => $size->id, 'location_id' => $location->id]);

        return ['provider_size_id' => $size->id, 'location_ids' => [$location->id], 'applications' => ['meros']];
    }

    /**
     * Get the enabled London pool for a machine size, creating its size and location when needed.
     *
     * @param  string  $usage  Machine size usage, either shared or dedicated.
     * @return WorkerPool Sized, located pool.
     */
    protected function placementPool(string $usage = 'shared'): WorkerPool
    {
        $placement = $this->hostingPlacement($usage);

        return WorkerPool::serving($placement['provider_size_id'], $placement['location_ids'][0]);
    }

    /**
     * Offer a plan in one location through an enabled pool, moving workers into it as ready.
     *
     * @param  PortalPlan  $plan  Plan to place; its sizes must fit the machine size.
     * @param  string  $usage  Machine size usage, either shared or dedicated.
     * @param  array<int, WorkerConnection>|null  $workers  Workers to move into the pool; null moves every registered worker.
     * @return WorkerPool Pool serving the plan.
     */
    protected function offerThroughPool(PortalPlan $plan, string $usage = 'shared', ?array $workers = null): WorkerPool
    {
        $pool = $this->placementPool($usage);
        $plan->update(['provider_size_id' => $pool->provider_size_id, 'location_ids' => [$pool->location_id]]);
        $compatibility = Mockery::mock(CloudflareWorkerCompatibility::class)->shouldIgnoreMissing();
        $compatibility->shouldReceive('status')->andReturn(['operational' => true]);
        $this->app->instance(CloudflareWorkerCompatibility::class, $compatibility);
        // Registered first so its answer is used ahead of each test's own worker fake.
        Http::fake(['*/v1/worker/runtime-default' => Http::response(['release' => $this->workerRuntimeCandidate()])]);
        foreach ($workers ?? WorkerConnection::all() as $worker) {
            $worker->forceFill(['worker_pool_id' => $pool->id])->saveOrFail();
            $worker->forceFill(['connection_status' => 'online', 'checked_at' => now(),
                'pool_runtime_ready' => true, 'pool_runtime_checked_at' => now(),
                'resource_status' => $this->poolWorkerCapacity() + ['resource_holds_supported' => true]])->saveOrFail();
        }

        return $pool;
    }

    /**
     * Construct a valid immutable release candidate for worker API fixtures.
     *
     * @param  string  $digestCharacter  Hex character repeated to form every digest.
     * @param  string  $version  Release version.
     * @param  string  $commitCharacter  Hex character repeated to form the source commit.
     * @param  string  $mariadbSeries  Database series.
     * @return array{reference: string, manifest: array<string, mixed>}
     */
    protected function workerRuntimeCandidate(string $digestCharacter = 'a', string $version = 'v1.0.0', string $commitCharacter = 'b', string $mariadbSeries = '10.11'): array
    {
        $digest = 'sha256:'.str_repeat($digestCharacter, 64);
        $images = ['mariadb' => 'docker.io/library/mariadb@'.$digest];
        foreach (AerisWorker::SHARED_RUNTIME_IMAGES as $role) {
            $images[$role] = 'ghcr.io/mirror-and-mountain/aeris-worker-'.$role.'@'.$digest;
        }
        $applications = [];
        foreach (['meros', 'laravel'] as $application) {
            foreach (AerisWorker::APPLICATION_RUNTIME_IMAGES as $role) {
                $applications[$application][$role] = 'ghcr.io/mirror-and-mountain/aeris-worker-'.$application.'-'.$role.'@'.$digest;
            }
        }

        return [
            'reference' => 'ghcr.io/mirror-and-mountain/aeris-worker-release@'.$digest,
            'manifest' => ['schema_version' => 2, 'version' => $version, 'source_commit' => str_repeat($commitCharacter, 40),
                'site_uid' => 33, 'site_gid' => 33, 'mariadb_series' => $mariadbSeries, 'images' => $images, 'applications' => $applications],
        ];
    }

    /**
     * Load the package and its framework integrations in a clean Laravel host.
     *
     * @param  Application  $app  The test application.
     * @return array<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            FortifyServiceProvider::class,
            LivewireServiceProvider::class,
            AerisServiceProvider::class,
        ];
    }

    /**
     * Configure an ephemeral single database and stable local test origin.
     *
     * @param  Application  $app  The test application.
     */
    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('a', 32)));
        $app['config']->set('app.url', 'http://localhost:8000');
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
        ]);
        $app['config']->set('mail.default', 'array');
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('session.driver', 'array');
        $app['config']->set('cache.default', 'array');
    }
}
