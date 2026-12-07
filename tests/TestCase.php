<?php

namespace Tests;

use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Http;
use Laravel\Fortify\FortifyServiceProvider;
use Livewire\LivewireServiceProvider;
use MM\Aeris\AerisServiceProvider;
use Orchestra\Testbench\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function fakeWorkerCapacity(): void
    {
        Http::fake(['*/v1/worker' => Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'resources' => array_replace($this->workerCapacity(), ['size_presets' => 'recommended'])])]);
    }

    protected function workerCapacity(): array
    {
        return [
            'host_id' => str_repeat('a', 32), 'configured' => true,
            'budget' => ['cpu_millis' => 100000, 'memory_mb' => 100000],
            'reserved' => ['cpu_millis' => 0, 'memory_mb' => 0],
            'remaining' => ['cpu_millis' => 100000, 'memory_mb' => 100000],
            'full_site_reservations' => false, 'hybrid_reservations' => true,
            'site_limit' => 15, 'sites_reserved' => 0, 'sites_remaining' => 15, 'legacy_sites' => 0,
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
