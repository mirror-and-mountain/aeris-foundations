<?php

namespace MM\Aeris;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;
use MM\Aeris\Http\Middleware\TrustPortalProxies;
use MM\Aeris\Jobs\RotateSiteSshKey;
use MM\Aeris\Livewire\CreateLocalSiteForm;
use MM\Aeris\Livewire\LocalSiteRecord;
use MM\Aeris\Livewire\OrganizationManager;
use MM\Aeris\Livewire\SiteList;
use MM\Aeris\Models\Organization;
use MM\Aeris\Models\PortalUser;
use MM\Aeris\Models\SiteSshCredential;
use MM\Aeris\Models\User;
use MM\Aeris\Providers\AppServiceProvider;
use MM\Aeris\Support\Models;

class AerisServiceProvider extends ServiceProvider
{
    /**
     * Register package defaults without replacing the application's other configuration.
     *
     * @return void
     */
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/aeris.php', 'aeris');
        $this->mergeConfigFrom(__DIR__.'/../config/fortify.php', 'fortify');
        $this->mergeConfigFrom(__DIR__.'/../config/services.php', 'services');
        if (! $this->app->configurationIsCached()) {
            $copy = config('aeris-copy', []);
            if (! is_array($copy)) {
                throw new \InvalidArgumentException('Aeris copy configuration must be a hierarchical array.');
            }
            config(['aeris-copy' => array_replace_recursive(require __DIR__.'/../config/aeris-copy.php', $copy)]);
        }
        config(['fortify' => array_replace(config('fortify', []), require __DIR__.'/../config/fortify.php')]);
        $this->app->register(AppServiceProvider::class);
        $this->app->singleton(TrustPortalProxies::class);
        $this->app->resolving(ExceptionHandler::class, function ($handler): void {
            if ($handler instanceof Handler) {
                (new Exceptions($handler))->dontFlash(['token', 'write_token', 'private_key', 'connector_token', 'r2_access_key_id', 'r2_secret_access_key']);
            }
        });
    }

    /**
     * Boot package migrations, namespaced views, guarded routes and console integration.
     *
     * @return void
     */
    public function boot(): void
    {
        foreach ([
            PortalUser::class => Models::portalUser(),
            User::class => Models::user(),
            Organization::class => Models::organization(),
        ] as $base => $configured) {
            if ($base !== $configured) {
                $this->app->bind($base, $configured);
            }
        }
        config([
            'auth.guards.management' => ['driver' => 'session', 'provider' => 'portal_users'],
            'auth.providers.portal_users' => ['driver' => 'eloquent', 'model' => Models::portalUser()],
            'auth.guards.web' => ['driver' => 'session', 'provider' => 'users'],
            'auth.providers.users' => ['driver' => 'eloquent', 'model' => Models::user()],
        ]);
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'aeris');
        Blade::anonymousComponentPath(__DIR__.'/../resources/views/components', 'aeris');
        Blade::directive('copy', fn (string $expression): string => '<?php echo e(\\MM\\Aeris\\Support\\Copy::text('.$expression.')); ?>');
        if (! $this->app->routesAreCached()) {
            Route::middleware(['web', TrustPortalProxies::class])->group(__DIR__.'/../routes/web.php');
        }
        foreach ([
            'site-list' => SiteList::class,
            'local-site-record' => LocalSiteRecord::class,
            'create-local-site-form' => CreateLocalSiteForm::class,
            'organization-manager' => OrganizationManager::class,
        ] as $name => $component) {
            Livewire::component($name, $component);
        }
        $this->publishes([__DIR__.'/../config/aeris.php' => config_path('aeris.php')], 'aeris-config');
        $this->publishes([__DIR__.'/../config/aeris-copy.php' => config_path('aeris-copy.php')], ['aeris-config', 'aeris-copy']);
        $this->publishes([__DIR__.'/../resources/views' => resource_path('views/vendor/aeris')], 'aeris-views');
        $this->publishes([__DIR__.'/../public' => public_path('vendor/aeris')], 'aeris-assets');
        if ($this->app->runningInConsole()) {
            require __DIR__.'/../routes/console.php';
        }
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('aeris:workers-monitor')->everyMinute()->withoutOverlapping(1);
            $schedule->command('aeris:environments-monitor')->everyMinute()->withoutOverlapping(1);
            $schedule->command('aeris:worker-bundles-clean')->everyMinute()->withoutOverlapping();
            $schedule->call(function (): void {
                SiteSshCredential::where(fn ($query) => $query->where('state', 'pending')->orWhereNotNull('error')->orWhere('rotate_after', '<=', now()))
                    ->chunkById(100, function ($credentials): void {
                        foreach ($credentials as $credential) {
                            RotateSiteSshKey::dispatch($credential->site_environment_id);
                        }
                    });
            })->name('rotate-site-ssh-keys')->hourly()->withoutOverlapping();
        });
    }
}
