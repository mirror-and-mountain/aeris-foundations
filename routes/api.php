<?php

use Illuminate\Support\Facades\Route;
use MM\Aeris\Api\Controllers\ApiWebhookController;
use MM\Aeris\Api\Controllers\PortalApiController;
use MM\Aeris\Api\Middleware\RequireApiAbility;
use MM\Aeris\Api\Middleware\ResolveEnvironmentSize;
use MM\Aeris\Demos\Controllers\DemoApiController;
use MM\Aeris\Organizations\Controllers\OrganizationDomainController;
use MM\Aeris\Organizations\Middleware\RequireOrganizationsEnabled;
use MM\Aeris\Sites\Controllers\SiteEnvironmentController;
use MM\Aeris\Users\Controllers\OperatorUserController;
use MM\Aeris\Workers\Controllers\WorkerResourceController;

Route::prefix('api/v1')->name('api.v1.')->where(array_fill_keys(
    ['user', 'organization', 'worker', 'site', 'environment', 'assignment', 'domain', 'webhook'], '[1-9][0-9]*',
))->group(function (): void {
    Route::middleware(RequireApiAbility::class.':demos:read')->group(function (): void {
        Route::get('/demos/{demo}', [DemoApiController::class, 'show'])->whereUuid('demo')->name('demos.show');
    });
    Route::middleware(RequireApiAbility::class.':demos:write')->group(function (): void {
        Route::post('/demos', [DemoApiController::class, 'store'])->name('demos.store');
        Route::post('/demos/{demo}/credentials', [DemoApiController::class, 'claim'])->whereUuid('demo')->name('demos.credentials');
    });
    Route::middleware(RequireApiAbility::class.':webhooks:read')->group(function (): void {
        Route::get('/webhooks', [ApiWebhookController::class, 'index'])->name('webhooks.index');
        Route::get('/webhooks/{webhook}', [ApiWebhookController::class, 'show'])->name('webhooks.show');
        Route::get('/webhooks/{webhook}/deliveries', [ApiWebhookController::class, 'deliveries'])->name('webhooks.deliveries');
    });
    Route::middleware(RequireApiAbility::class.':webhooks:write')->group(function (): void {
        Route::post('/webhooks', [ApiWebhookController::class, 'store'])->name('webhooks.store');
        Route::patch('/webhooks/{webhook}', [ApiWebhookController::class, 'update'])->name('webhooks.update');
        Route::post('/webhooks/{webhook}/rotate', [ApiWebhookController::class, 'rotate'])->name('webhooks.rotate');
        Route::delete('/webhooks/{webhook}', [ApiWebhookController::class, 'destroy'])->name('webhooks.destroy');
        Route::post('/webhooks/{webhook}/deliveries/{delivery}/retry', [ApiWebhookController::class, 'retry'])->whereUuid('delivery')->name('webhooks.retry');
    });
    Route::middleware(RequireApiAbility::class.':users:read')->group(function (): void {
        Route::get('/users', [PortalApiController::class, 'users'])->name('users.index');
        Route::get('/users/{user}', [PortalApiController::class, 'user'])->name('users.show');
    });
    Route::middleware(RequireApiAbility::class.':users:write')->group(function (): void {
        Route::post('/users', [OperatorUserController::class, 'store'])->name('users.store');
        Route::put('/users/{user}', [OperatorUserController::class, 'update'])->name('users.update');
        Route::delete('/users/{user}', [OperatorUserController::class, 'destroy'])->name('users.destroy');
        Route::post('/users/{user}/organizations', [OperatorUserController::class, 'assign'])->name('users.organizations.store');
        Route::delete('/users/{user}/organizations/{assignment}', [OperatorUserController::class, 'unassign'])->name('users.organizations.destroy');
    });
    Route::middleware(RequireApiAbility::class.':workers:read')->group(function (): void {
        Route::get('/workers', [PortalApiController::class, 'workers'])->name('workers.index');
        Route::get('/workers/{worker}', [PortalApiController::class, 'worker'])->name('workers.show');
        Route::get('/workers/{worker}/capacity', [WorkerResourceController::class, 'preview'])->name('workers.capacity');
        Route::get('/workers/{worker}/sizes', [WorkerResourceController::class, 'sizes'])->name('workers.sizes');
    });
    Route::middleware(RequireOrganizationsEnabled::class)->group(function (): void {
        Route::middleware(RequireApiAbility::class.':domains:read')->group(function (): void {
            Route::get('/organizations/{organization}/domains', [PortalApiController::class, 'domains'])->name('domains.index');
            Route::get('/organizations/{organization}/domains/{domain}', [PortalApiController::class, 'domain'])->name('domains.show');
        });
        Route::middleware(RequireApiAbility::class.':domains:write')->group(function (): void {
            Route::post('/organizations/{organization}/domains', [OrganizationDomainController::class, 'store'])->name('domains.store');
            Route::post('/organizations/{organization}/domains/{domain}/verify', [OrganizationDomainController::class, 'verify'])->name('domains.verify');
            Route::post('/organizations/{organization}/domains/{domain}/prepare', [OrganizationDomainController::class, 'prepareCloudflare'])->name('domains.prepare');
            Route::post('/organizations/{organization}/domains/{domain}/check', [OrganizationDomainController::class, 'checkCloudflare'])->name('domains.check');
            Route::delete('/organizations/{organization}/domains/{domain}', [OrganizationDomainController::class, 'destroy'])->name('domains.destroy');
        });
        Route::middleware(RequireApiAbility::class.':organizations:read')->group(function (): void {
            Route::get('/organizations', [PortalApiController::class, 'organizations'])->name('organizations.index');
            Route::get('/organizations/{organization}', [PortalApiController::class, 'organization'])->name('organizations.show');
        });
        Route::middleware(RequireApiAbility::class.':organizations:write')->group(function (): void {
            Route::post('/organizations', [PortalApiController::class, 'createOrganization'])->name('organizations.store');
            Route::put('/organizations/{organization}', [PortalApiController::class, 'updateOrganization'])->name('organizations.update');
            Route::delete('/organizations/{organization}', [PortalApiController::class, 'deleteOrganization'])->name('organizations.destroy');
            Route::put('/organizations/{organization}/limits', [PortalApiController::class, 'organizationLimits'])->name('organizations.limits');
            Route::post('/organizations/{organization}/workers', [PortalApiController::class, 'assignWorker'])->name('organizations.workers.store');
            Route::delete('/organizations/{organization}/workers/{worker}', [PortalApiController::class, 'unassignWorker'])->name('organizations.workers.destroy');
        });
    });
    Route::middleware(RequireApiAbility::class.':sites:read')->group(function (): void {
        Route::get('/sizes', [WorkerResourceController::class, 'catalog'])->name('sizes.index');
        Route::get('/sites', [PortalApiController::class, 'sites'])->name('sites.index');
        Route::get('/sites/{site}', [PortalApiController::class, 'site'])->name('sites.show');
        Route::get('/sites/{site}/environments', [PortalApiController::class, 'environments'])->name('environments.index');
        Route::get('/sites/{site}/environments/capacity', [SiteEnvironmentController::class, 'creationCapacity'])->name('environments.capacity');
        Route::get('/sites/{site}/environments/{environment}', [PortalApiController::class, 'environment'])->name('environments.show');
        Route::get('/sites/{site}/environments/{environment}/addresses', [PortalApiController::class, 'addresses'])->name('environments.addresses');
        Route::get('/sites/{site}/synchronizations/{run}', [PortalApiController::class, 'synchronization'])->whereUuid('run')->name('synchronizations.show');
        Route::get('/sites/{site}/recoveries/{recovery}', [PortalApiController::class, 'recovery'])->whereUuid('recovery')->name('recoveries.show');
        Route::get('/sites/{site}/environments/{environment}/sync-tables', [SiteEnvironmentController::class, 'syncTables'])->name('environments.sync-tables');
    });
    Route::middleware(RequireApiAbility::class.':sites:write')->group(function (): void {
        Route::post('/sites', [PortalApiController::class, 'createSite'])->middleware(ResolveEnvironmentSize::class)->name('sites.store');
        Route::delete('/sites/{site}', [PortalApiController::class, 'deleteSite'])->name('sites.destroy');
        Route::post('/sites/{site}/environments', [SiteEnvironmentController::class, 'store'])->middleware(ResolveEnvironmentSize::class)->name('environments.store');
        Route::post('/sites/{site}/environment-seeds', [SiteEnvironmentController::class, 'prepareRemote'])->middleware(ResolveEnvironmentSize::class)->name('environment-seeds.store');
        Route::post('/sites/{site}/environment-seeds/{recovery}/create', [SiteEnvironmentController::class, 'createRemote'])->whereUuid('recovery')->name('environment-seeds.create');
        Route::post('/sites/{site}/environment-seeds/{recovery}/{action}', [SiteEnvironmentController::class, 'manageRemoteSeed'])->whereUuid('recovery')->whereIn('action', ['pause', 'resume', 'release'])->name('environment-seeds.manage');
        Route::post('/sites/{site}/environments/{environment}/lifecycle', [SiteEnvironmentController::class, 'lifecycle'])->name('environments.lifecycle');
        Route::put('/sites/{site}/environments/{environment}/uptime', [SiteEnvironmentController::class, 'uptime'])->name('environments.uptime');
        Route::delete('/sites/{site}/environments/{environment}', [SiteEnvironmentController::class, 'destroy'])->name('environments.destroy');
        Route::put('/sites/{site}/environments/{environment}/address', [SiteEnvironmentController::class, 'changeAddress'])->name('environments.address');
        Route::post('/sites/{site}/synchronizations', [SiteEnvironmentController::class, 'syncRun'])->name('synchronizations.store');
        Route::post('/sites/{site}/synchronizations/{run}/reconcile', [SiteEnvironmentController::class, 'reconcileSync'])->whereUuid('run')->name('synchronizations.reconcile');
        Route::post('/sites/{site}/clone', [PortalApiController::class, 'cloneEnvironment'])->name('sites.clone');
    });
});
