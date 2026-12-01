<?php

namespace Tests;

use Illuminate\Foundation\Application;
use Laravel\Fortify\FortifyServiceProvider;
use Laravel\Socialite\SocialiteServiceProvider;
use Livewire\LivewireServiceProvider;
use MM\Aeris\AerisServiceProvider;
use Orchestra\Testbench\TestCase as BaseTestCase;
use SocialiteProviders\Manager\ServiceProvider;

abstract class TestCase extends BaseTestCase
{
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
            SocialiteServiceProvider::class,
            ServiceProvider::class,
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
