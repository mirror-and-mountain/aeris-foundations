<?php

namespace MM\Aeris;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;
use MM\Aeris\Alerts\Services\AlertEvents;
use MM\Aeris\Analytics\Controllers\AnalyticsController;
use MM\Aeris\Analytics\Jobs\ReconcileAnalytics;
use MM\Aeris\Analytics\Services\AnalyticsEvents;
use MM\Aeris\Api\Middleware\AuthenticatePortalApi;
use MM\Aeris\Applications\ApplicationRegistry;
use MM\Aeris\Auth\OperatorSessionGuard;
use MM\Aeris\CustomerPortal\Controllers\StripeWebhookController;
use MM\Aeris\CustomerPortal\Models\PortalUser;
use MM\Aeris\CustomerPortal\Services\CustomerBillingLifecycle;
use MM\Aeris\CustomerPortal\Services\CustomerFulfillment;
use MM\Aeris\CustomerPortal\Services\CustomerPlanChanges;
use MM\Aeris\CustomerPortal\Services\CustomerPlanEnvironments;
use MM\Aeris\CustomerPortal\Services\CustomerRequestBilling;
use MM\Aeris\CustomerPortal\Services\CustomerSiteLifecycle;
use MM\Aeris\CustomerPortal\Services\CustomerSsh;
use MM\Aeris\Demos\Services\DemoCleanup;
use MM\Aeris\Demos\Services\DemoCredentials;
use MM\Aeris\Features\Features;
use MM\Aeris\Features\NativeFeatures;
use MM\Aeris\Organizations\Livewire\OrganizationManager;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Portal\Middleware\PortalAccess;
use MM\Aeris\Portal\Middleware\TrustPortalProxies;
use MM\Aeris\Portal\Services\MailLog;
use MM\Aeris\Portal\Services\OperationAttempts;
use MM\Aeris\Portal\Services\OperationTelemetry;
use MM\Aeris\Portal\Services\PortalLogRetention;
use MM\Aeris\Portal\Services\QueueWorkerHealth;
use MM\Aeris\Providers\AppServiceProvider;
use MM\Aeris\Support\Models;
use MM\Aeris\Users\Models\User;
use MM\Aeris\Workers\Controllers\InfrastructureEventController;
use MM\Aeris\Workers\Jobs\ReplenishWorkerPool;
use RuntimeException;

class AerisServiceProvider extends ServiceProvider
{
    /**
     * Copy config files keyed by the group they populate under aeris-copy.
     *
     * @var array<string, string>
     */
    public const COPY_FILES = [
        'pages' => 'aeris-page-copy',
        'forms' => 'aeris-forms-copy',
        'messages' => 'aeris-messages-copy',
    ];

    /**
     * Merge each application copy file over the package defaults into the aeris-copy config.
     *
     * @return void
     */
    protected function mergeCopyConfig(): void
    {
        if ($this->app->configurationIsCached()) {
            return;
        }
        $copy = config('aeris-copy', []);
        if (! is_array($copy)) {
            throw new \InvalidArgumentException('Aeris copy configuration must be a hierarchical array.');
        }
        foreach (self::COPY_FILES as $group => $file) {
            $overrides = config($file, []);
            if (! is_array($overrides)) {
                throw new \InvalidArgumentException('Aeris copy configuration must be a hierarchical array: '.$file);
            }
            $copy[$group] = array_replace_recursive(require __DIR__.'/../config/'.$file.'.php', $overrides);
        }
        config(['aeris-copy' => $copy]);
    }

    /**
     * Register package defaults without replacing the application's other configuration.
     *
     * @return void
     */
    public function register(): void
    {
        if (is_array(config('logging.channels')) && config('logging.channels.aeris-operations') === null) {
            config(['logging.channels.aeris-operations' => [
                'driver' => 'daily', 'path' => storage_path('logs/aeris-operations.log'), 'days' => 30, 'level' => 'info',
            ]]);
        }
        if (is_array(config('logging.channels')) && config('logging.channels.aeris-mail') === null) {
            config(['logging.channels.aeris-mail' => [
                'driver' => 'daily', 'path' => storage_path('logs/aeris-mail.log'), 'days' => 30, 'level' => 'info', 'permission' => 0640,
            ]]);
        }
        if (is_array(config('logging.channels')) && config('logging.channels.aeris-stripe') === null) {
            config(['logging.channels.aeris-stripe' => [
                'driver' => 'daily', 'path' => storage_path('logs/aeris-stripe.log'), 'days' => 30, 'level' => 'info', 'permission' => 0640,
            ]]);
        }
        PortalLogRetention::configureChannels();
        $this->mergeConfigFrom(__DIR__.'/../config/aeris.php', 'aeris');
        $this->mergeConfigFrom(__DIR__.'/../config/fortify.php', 'fortify');
        $this->mergeConfigFrom(__DIR__.'/../config/services.php', 'services');
        $this->mergeCopyConfig();
        $this->app->singleton(ApplicationRegistry::class, fn (): ApplicationRegistry => new ApplicationRegistry(config('aeris.applications', [])));
        $this->app->singleton(Features::class, function (): Features {
            $features = new Features;
            NativeFeatures::register($features);

            return $features;
        });
        config(['fortify' => array_replace(config('fortify', []), require __DIR__.'/../config/fortify.php')]);
        $this->app->register(AppServiceProvider::class);
        $this->app->singleton(TrustPortalProxies::class);
        $this->app->resolving(ExceptionHandler::class, function ($handler): void {
            if ($handler instanceof Handler) {
                (new Exceptions($handler))->dontFlash(['token', 'write_token', 'private_key', 'connector_token', 'r2_access_key_id', 'r2_secret_access_key', 'feature_settings']);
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
        OperationTelemetry::observe();
        AlertEvents::observe();
        MailLog::observe();
        AnalyticsEvents::observe();
        $this->app->singleton(QueueWorkerHealth::class);
        Event::listen(Looping::class, fn (Looping $event) => app(QueueWorkerHealth::class)->looping($event));
        Event::listen(JobProcessing::class, fn (JobProcessing $event) => app(QueueWorkerHealth::class)->processing($event->connectionName, $event->job));
        Event::listen(JobProcessed::class, fn (JobProcessed $event) => app(QueueWorkerHealth::class)->finished($event->connectionName, $event->job));
        Event::listen(JobExceptionOccurred::class, fn (JobExceptionOccurred $event) => app(QueueWorkerHealth::class)->finished($event->connectionName, $event->job));
        Event::listen(WorkerStopping::class, fn () => app(QueueWorkerHealth::class)->stopped());
        $kernel = $this->app->make(Kernel::class);
        $kernel->addToMiddlewarePriorityBefore(AuthenticatesRequests::class, TrustPortalProxies::class);
        $kernel->addToMiddlewarePriorityBefore(AuthenticatesRequests::class, PortalAccess::class);

        foreach ([
            User::class => Models::user(),
            Organization::class => Models::organization(),
        ] as $base => $configured) {
            if ($base !== $configured) {
                $this->app->bind($base, $configured);
            }
        }
        Auth::extend('aeris-operator-session', function ($app, $name, $config) {
            $guard = new OperatorSessionGuard(
                $name,
                Auth::createUserProvider($config['provider'] ?? null),
                $app['session.store'],
                rehashOnLogin: $app['config']->get('hashing.rehash_on_login', true),
                timeboxDuration: $app['config']->get('auth.timebox_duration', 200000),
                hashKey: $app['config']->get('app.key'),
            );
            $guard->setCookieJar($app['cookie']);
            $guard->setDispatcher($app['events']);
            $guard->setRequest($app->refresh('request', $guard, 'setRequest'));
            if (isset($config['remember'])) {
                $guard->setRememberDuration($config['remember']);
            }

            return $guard;
        });
        config([
            'auth.guards.web' => ['driver' => 'aeris-operator-session', 'provider' => 'users'],
            'auth.providers.users' => ['driver' => 'eloquent', 'model' => Models::user()],
            'auth.guards.customer' => ['driver' => 'session', 'provider' => 'portal_users'],
            'auth.providers.portal_users' => ['driver' => 'eloquent', 'model' => PortalUser::class],
            'auth.passwords.customers' => ['provider' => 'portal_users', 'table' => 'portal_password_reset_tokens', 'expire' => 60, 'throttle' => 60],
        ]);
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'aeris');
        View::composer(['aeris::layouts.app', 'aeris::layouts.auth', 'aeris::layouts.customer'], function (\Illuminate\View\View $view): void {
            $hashes = [];
            foreach (['js/aeris.js', 'css/aeris.css'] as $asset) {
                $path = __DIR__.'/../public/'.$asset;
                $hash = is_file($path) && is_readable($path) ? hash_file('sha256', $path) : false;
                if ($hash === false) {
                    throw new RuntimeException('The Aeris frontend assets are missing or unreadable ('.$asset.'). Run npm run build in aeris-foundations and publish the Aeris assets before serving the portal.');
                }
                $hashes[] = $hash;
            }
            $view->with('aerisAssetsVersion', hash('sha256', implode('', $hashes)));
        });
        Blade::anonymousComponentPath(__DIR__.'/../resources/views/components', 'aeris');
        Blade::directive('copy', fn (string $expression): string => '<?php echo e(\\MM\\Aeris\\Support\\Copy::text('.$expression.')); ?>');
        if (! $this->app->routesAreCached()) {
            Route::middleware(['web', TrustPortalProxies::class])->group(__DIR__.'/../routes/web.php');
            Route::middleware([TrustPortalProxies::class, 'throttle:120,1'])
                ->post('/stripe/webhook', StripeWebhookController::class)->name('stripe.webhook');
            Route::middleware([TrustPortalProxies::class, PortalAccess::class, 'throttle:30,1,provisioning-events:'])
                ->group(function (): void {
                    Route::get('/api/v1/infrastructure/provisioning/capabilities', [InfrastructureEventController::class, 'capabilities']);
                    Route::get('/api/v1/infrastructure/provisioning/installation-policy', [InfrastructureEventController::class, 'installationPolicy']);
                    Route::post('/api/v1/infrastructure/provisioning/events', [InfrastructureEventController::class, 'store']);
                    Route::get('/api/v1/infrastructure/provisioning/events/{event}', [InfrastructureEventController::class, 'show'])->whereUuid('event');
                });
            Route::middleware([TrustPortalProxies::class, PortalAccess::class, 'throttle:6,1,provisioning-bootstrap:'])
                ->post('/api/v1/infrastructure/provisioning/bootstrap-token', [InfrastructureEventController::class, 'bootstrapToken']);
            Route::middleware([TrustPortalProxies::class, PortalAccess::class, 'throttle:60,1,provisioning-bundle:'])
                ->get('/api/v1/infrastructure/provisioning/worker-bundle', [InfrastructureEventController::class, 'workerBundle']);
            Route::middleware([TrustPortalProxies::class, PortalAccess::class, 'throttle:60,1,analytics-redeem:'])
                ->post('/analytics/redeem', [AnalyticsController::class, 'redeem'])->name('analytics.redeem');
            Route::middleware([TrustPortalProxies::class, 'throttle:120,1', AuthenticatePortalApi::class, PortalAccess::class])
                ->group(__DIR__.'/../routes/api.php');
        }
        foreach ([
            'organization-manager' => OrganizationManager::class,
        ] as $name => $component) {
            Livewire::component($name, $component);
        }
        $this->publishes([__DIR__.'/../config/aeris.php' => config_path('aeris.php')], 'aeris-config');
        foreach (self::COPY_FILES as $file) {
            $this->publishes([__DIR__.'/../config/'.$file.'.php' => config_path($file.'.php')], ['aeris-config', 'aeris-copy', $file]);
        }
        $this->publishes([__DIR__.'/../resources/guides' => resource_path('guides/vendor/aeris')], 'aeris-guides');
        $this->publishes([__DIR__.'/../resources/views' => resource_path('views/vendor/aeris')], 'aeris-views');
        $this->publishes([__DIR__.'/../public' => public_path('vendor/aeris')], 'aeris-assets');
        if ($this->app->runningInConsole()) {
            require __DIR__.'/../routes/console.php';
        }
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('aeris:workers-monitor')->everyMinute()->withoutOverlapping(1);
            $schedule->command('aeris:environments-monitor')->everyFifteenSeconds()->withoutOverlapping(1);
            $schedule->command('aeris:webhooks-dispatch')->everyMinute()->withoutOverlapping(1);
            $schedule->command('aeris:alerts-dispatch')->everyMinute()->withoutOverlapping(1);
            $schedule->command('aeris:backups-schedule')->everyMinute()->withoutOverlapping(20);
            $schedule->command('aeris:backups-retain')->hourly()->withoutOverlapping(20);
            $schedule->command('aeris:sync-backup-cleanup')->everyFiveMinutes()->withoutOverlapping(20);
            $schedule->command('aeris:logs-prune')->daily()->withoutOverlapping(30);
            $schedule->command('aeris:worker-bundles-clean')->everyMinute()->withoutOverlapping();
            $schedule->call(fn () => app(CustomerSsh::class)->retryPending())
                ->name('aeris-customer-ssh-reconcile')->everyMinute()->withoutOverlapping(1);
            $schedule->call(fn () => app(CustomerFulfillment::class)->runPending())
                ->name('aeris-customer-purchases')->everyMinute()->withoutOverlapping(1);
            $schedule->call(fn () => app(CustomerRequestBilling::class)->runPending())
                ->name('aeris-customer-request-billing')->everyMinute()->withoutOverlapping(1);
            $schedule->call(fn () => app(CustomerBillingLifecycle::class)->run())
                ->name('aeris-customer-billing-reconcile')->everyMinute()->withoutOverlapping(1);
            $schedule->call(fn () => app(CustomerSiteLifecycle::class)->run())
                ->name('aeris-customer-site-lifecycle')->everyMinute()->withoutOverlapping(1);
            $schedule->call(fn () => app(CustomerPlanEnvironments::class)->runPending())
                ->name('aeris-customer-plan-environments')->everyMinute()->withoutOverlapping(1);
            $schedule->call(fn () => app(CustomerPlanChanges::class)->runPending())
                ->name('aeris-customer-plan-changes')->everyMinute()->withoutOverlapping(15);
            $schedule->call(fn () => ReplenishWorkerPool::checkAll())
                ->name('aeris-worker-pools-replenish')->everyFiveMinutes()->withoutOverlapping(5);
            $schedule->call(fn () => app(DemoCredentials::class)->purgeExpired())
                ->name('aeris-demo-credentials-purge')->everyMinute()->withoutOverlapping(1);
            $schedule->call(fn () => app(DemoCleanup::class)->dispatchDue())
                ->name('aeris-demo-cleanup')->everyMinute()->withoutOverlapping(1);
            $schedule->job(new ReconcileAnalytics)->name('aeris-analytics-reconcile')->everyFiveMinutes();
            $schedule->call(fn () => app(OperationAttempts::class)->prune())
                ->name('aeris-operation-attempts-prune')->daily()->withoutOverlapping(30);
        });
    }
}
