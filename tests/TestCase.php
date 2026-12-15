<?php

namespace Tests;

use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Http;
use Laravel\Fortify\FortifyServiceProvider;
use Livewire\LivewireServiceProvider;
use MM\Aeris\AerisServiceProvider;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareRouting;
use MM\Aeris\Integrations\Models\Integration;
use MM\Aeris\Portal\Models\PortalSetting;
use Mockery;
use Mockery\MockInterface;
use Orchestra\Testbench\TestCase as BaseTestCase;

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
