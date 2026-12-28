<?php

use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Http\Controllers\AuthenticatedSessionController;
use Laravel\Fortify\Http\Controllers\ConfirmablePasswordController;
use Laravel\Fortify\Http\Controllers\TwoFactorAuthenticatedSessionController;
use MM\Aeris\Alerts\Controllers\AlertPreferencesController;
use MM\Aeris\Analytics\Controllers\AnalyticsController;
use MM\Aeris\Api\Controllers\ApiTokenController;
use MM\Aeris\Auth\Controllers\ManagementSecurityController;
use MM\Aeris\Auth\Controllers\ManagementTwoFactorRecoveryController;
use MM\Aeris\Auth\Middleware\RequireManagementMfa;
use MM\Aeris\Auth\Middleware\RequireOperatorChallenge;
use MM\Aeris\Backups\Controllers\BackupController;
use MM\Aeris\Backups\Controllers\BackupSettingsController;
use MM\Aeris\CustomerPortal\Controllers\CustomerPlanController;
use MM\Aeris\CustomerPortal\Controllers\OperatorBillingController;
use MM\Aeris\CustomerPortal\Controllers\OperatorCustomerAccountController;
use MM\Aeris\CustomerPortal\Controllers\OperatorCustomerController;
use MM\Aeris\CustomerPortal\Controllers\OperatorOrderController;
use MM\Aeris\CustomerPortal\Controllers\OperatorSubscriptionController;
use MM\Aeris\CustomerPortal\Controllers\OperatorWebHostingController;
use MM\Aeris\CustomerPortal\Controllers\PlanChangeController;
use MM\Aeris\CustomerPortal\Controllers\StripeIntegrationController;
use MM\Aeris\CustomerPortal\Middleware\CustomerPortalEnabled;
use MM\Aeris\Demos\Controllers\DemoSettingsController;
use MM\Aeris\Features\Controllers\FeatureController;
use MM\Aeris\Integrations\Cloudflare\Controllers\CloudflareHostnameController;
use MM\Aeris\Integrations\Cloudflare\Controllers\CloudflareRoutingController;
use MM\Aeris\Integrations\Cloudflare\Controllers\CloudflareStatusController;
use MM\Aeris\Integrations\Cloudflare\Controllers\CloudflareTunnelController;
use MM\Aeris\Integrations\Controllers\IntegrationController;
use MM\Aeris\Integrations\GitHub\Controllers\GitHubConnectorController;
use MM\Aeris\Integrations\GitHub\Controllers\GitHubIntegrationController;
use MM\Aeris\Integrations\Umami\Controllers\UmamiIntegrationController;
use MM\Aeris\Organizations\Controllers\OrganizationDirectoryController;
use MM\Aeris\Organizations\Controllers\OrganizationDomainController;
use MM\Aeris\Organizations\Controllers\OrganizationManagementController;
use MM\Aeris\Organizations\Controllers\OrganizationSiteController;
use MM\Aeris\Organizations\Controllers\OrganizationSiteReservationController;
use MM\Aeris\Organizations\Controllers\OrganizationWorkerController;
use MM\Aeris\Portal\Controllers\MailSettingsController;
use MM\Aeris\Portal\Controllers\ManagementDashboardController;
use MM\Aeris\Portal\Controllers\PortalLogsController;
use MM\Aeris\Portal\Controllers\PortalSettingsController;
use MM\Aeris\Portal\Controllers\PortalSetupController;
use MM\Aeris\Portal\Middleware\AuthorizePortalUser;
use MM\Aeris\Portal\Middleware\PortalAccess;
use MM\Aeris\Sites\Controllers\RuntimeUpgradeController;
use MM\Aeris\Sites\Controllers\SiteBackupLocationController;
use MM\Aeris\Sites\Controllers\SiteEmergencyStopController;
use MM\Aeris\Sites\Controllers\SiteEnvironmentController;
use MM\Aeris\Sites\Controllers\SiteRecoveryController;
use MM\Aeris\Sites\Controllers\SiteTransferCancellationController;
use MM\Aeris\Users\Controllers\OperatorUserController;
use MM\Aeris\Workers\Controllers\EnvironmentSizeController;
use MM\Aeris\Workers\Controllers\InfrastructureRunController;
use MM\Aeris\Workers\Controllers\LocationController;
use MM\Aeris\Workers\Controllers\ProviderSizeController;
use MM\Aeris\Workers\Controllers\ProvisioningProfileController;
use MM\Aeris\Workers\Controllers\WorkerBundleController;
use MM\Aeris\Workers\Controllers\WorkerConnectionController;
use MM\Aeris\Workers\Controllers\WorkerIdentityController;
use MM\Aeris\Workers\Controllers\WorkerPoolController;
use MM\Aeris\Workers\Controllers\WorkerResourceController;
use MM\Aeris\Workers\Middleware\NoWorkerBundleCache;

Route::middleware(PortalAccess::class)->group(function (): void {
    Route::get('/branding/logo', [PortalSettingsController::class, 'logo'])->name('branding.logo');
    require __DIR__.'/customer.php';
    Route::middleware('guest:web')->group(function (): void {
        Route::get('/login', [AuthenticatedSessionController::class, 'create'])->name('login');
        Route::post('/login', [AuthenticatedSessionController::class, 'store'])->name('management.login');
        Route::middleware(RequireOperatorChallenge::class)->group(function (): void {
            Route::get('/two-factor-challenge', [TwoFactorAuthenticatedSessionController::class, 'create'])->name('two-factor.login');
            Route::get('/two-factor-challenge/recovery', ManagementTwoFactorRecoveryController::class)->name('two-factor.recovery');
            Route::post('/two-factor-challenge', [TwoFactorAuthenticatedSessionController::class, 'store'])
                ->middleware('throttle:6,1')->name('management.two-factor.login');
        });
    });

    Route::middleware('auth:web')->group(function (): void {
        Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])->name('logout');
        Route::get('/confirm-password', [ConfirmablePasswordController::class, 'show'])->name('password.confirm');
        Route::post('/confirm-password', [ConfirmablePasswordController::class, 'store'])
            ->middleware('throttle:6,1')->name('management.password.confirm');

        Route::middleware([RequireManagementMfa::class, AuthorizePortalUser::class])->group(function (): void {
            Route::get('/', [ManagementDashboardController::class, 'show'])->name('sites.index');
            Route::get('/infrastructure/backups', [BackupController::class, 'index'])->name('backups.index');
            Route::get('/setup', [PortalSetupController::class, 'show'])->name('management.setup');
            Route::post('/setup/finish', [PortalSetupController::class, 'finish'])->name('management.setup.finish');
            Route::get('/workers/{worker}/capacity', [WorkerResourceController::class, 'preview'])
                ->middleware('throttle:30,1')->name('workers.capacity');
            Route::get('/extensions/{feature}/{page}', [FeatureController::class, 'show'])->name('extensions.show');
            Route::middleware('password.confirm')->group(function (): void {
                Route::get('/organizations/{organization}/extensions/{feature}/settings', [FeatureController::class, 'editOrganization'])->name('organizations.extensions.settings');
                Route::put('/organizations/{organization}/extensions/{feature}/settings', [FeatureController::class, 'updateOrganization'])->name('organizations.extensions.update');
                Route::get('/organizations/{organization}/extensions/{feature}/pages/{page}', [FeatureController::class, 'showOrganization'])->name('organizations.extensions.show');
            });
            Route::middleware('password.confirm')->group(function (): void {
                Route::get('/billing-recovery/{purchase}', [OperatorBillingController::class, 'show'])->name('billing-recovery.show');
                Route::get('/settings/integrations/stripe', [StripeIntegrationController::class, 'show'])->name('settings.integrations.stripe');
                Route::put('/settings/integrations/stripe', [StripeIntegrationController::class, 'update'])->name('settings.integrations.stripe.update');
                Route::get('/settings/integrations/github', [GitHubIntegrationController::class, 'show'])->name('settings.integrations.github');
                Route::put('/settings/integrations/github', [GitHubIntegrationController::class, 'update'])->name('settings.integrations.github.update');
                Route::delete('/settings/integrations/github', [GitHubIntegrationController::class, 'destroy'])->name('settings.integrations.github.destroy');
                Route::post('/settings/integrations/github/check', [GitHubIntegrationController::class, 'check'])->middleware('throttle:12,1')->name('settings.integrations.github.check');
                Route::post('/settings/integrations/github/connectors', [GitHubConnectorController::class, 'store'])->name('settings.integrations.github.connectors.store');
                Route::put('/settings/integrations/github/connectors/{connector}', [GitHubConnectorController::class, 'update'])->whereNumber('connector')->name('settings.integrations.github.connectors.update');
                Route::delete('/settings/integrations/github/connectors/{connector}', [GitHubConnectorController::class, 'destroy'])->whereNumber('connector')->name('settings.integrations.github.connectors.destroy');
                Route::post('/settings/integrations/github/connectors/{connector}/check', [GitHubConnectorController::class, 'check'])->whereNumber('connector')->middleware('throttle:12,1')->name('settings.integrations.github.connectors.check');
                Route::get('/settings/integrations/umami', [UmamiIntegrationController::class, 'show'])->name('settings.integrations.umami');
                Route::put('/settings/integrations/umami', [UmamiIntegrationController::class, 'update'])->name('settings.integrations.umami.update');
                Route::delete('/settings/integrations/umami', [UmamiIntegrationController::class, 'destroy'])->name('settings.integrations.umami.destroy');
                Route::post('/settings/integrations/umami/check', [UmamiIntegrationController::class, 'check'])->middleware('throttle:12,1')->name('settings.integrations.umami.check');
                Route::middleware(CustomerPortalEnabled::class)->group(function (): void {
                    Route::get('/customers', [OperatorCustomerAccountController::class, 'index'])->name('management.customers.index');
                    Route::get('/customers/{customer}/edit', [OperatorCustomerAccountController::class, 'edit'])
                        ->whereNumber('customer')->name('management.customers.edit');
                    Route::get('/customers/{customer}/delete', [OperatorCustomerAccountController::class, 'confirmDelete'])
                        ->whereNumber('customer')->name('management.customers.delete');
                    Route::put('/customers/{customer}', [OperatorCustomerAccountController::class, 'update'])
                        ->whereNumber('customer')->name('management.customers.update');
                    Route::post('/customers/{customer}/reset-link', [OperatorCustomerAccountController::class, 'sendResetLink'])
                        ->whereNumber('customer')->middleware('throttle:10,1')->name('management.customers.reset-link');
                    Route::post('/customers/{customer}/memberships', [OperatorCustomerAccountController::class, 'addMembership'])
                        ->whereNumber('customer')->name('management.customers.memberships.store');
                    Route::patch('/customers/{customer}/memberships/{membership}', [OperatorCustomerAccountController::class, 'updateMembership'])
                        ->whereNumber('customer')->whereNumber('membership')->name('management.customers.memberships.update');
                    Route::delete('/customers/{customer}/memberships/{membership}', [OperatorCustomerAccountController::class, 'removeMembership'])
                        ->whereNumber('customer')->whereNumber('membership')->name('management.customers.memberships.destroy');
                    Route::delete('/customers/{customer}', [OperatorCustomerAccountController::class, 'destroy'])
                        ->whereNumber('customer')->name('management.customers.destroy');
                    Route::get('/customer-plans', [CustomerPlanController::class, 'home'])->name('customer-plans.home');
                    Route::get('/customer-plans/{serviceType}', [CustomerPlanController::class, 'index'])->where('serviceType', '[a-z][a-z0-9_.-]*')->name('customer-plans.index');
                    Route::get('/customer-plans/{serviceType}/create', [CustomerPlanController::class, 'create'])->where('serviceType', '[a-z][a-z0-9_.-]*')->name('customer-plans.create');
                    Route::post('/customer-plans/{serviceType}', [CustomerPlanController::class, 'store'])->where('serviceType', '[a-z][a-z0-9_.-]*')->name('customer-plans.store');
                    Route::get('/customer-plans/{plan}/edit', [CustomerPlanController::class, 'edit'])->whereNumber('plan')->name('customer-plans.edit');
                    Route::put('/customer-plans/{plan}', [CustomerPlanController::class, 'update'])->whereNumber('plan')->name('customer-plans.update');
                    Route::delete('/customer-plans/{plan}', [CustomerPlanController::class, 'destroy'])->whereNumber('plan')->name('customer-plans.destroy');
                    Route::post('/customer-plans/{plan}/stripe', [CustomerPlanController::class, 'link'])->whereNumber('plan')->name('customer-plans.stripe');
                    Route::post('/customer-plans/{plan}/archive', [CustomerPlanController::class, 'archive'])->whereNumber('plan')->name('customer-plans.archive');
                    Route::get('/customer-orders', [OperatorOrderController::class, 'orders'])->name('customer-orders.index');
                    Route::get('/customer-orders/{purchase}', [OperatorOrderController::class, 'order'])->name('customer-orders.show');
                    Route::post('/customer-orders/{purchase}/resume', [OperatorOrderController::class, 'resumeOrder'])->name('customer-orders.resume');
                    Route::post('/customer-orders/{purchase}/billing/retry', [OperatorOrderController::class, 'retryBilling'])->name('customer-orders.billing.retry');
                    Route::post('/customer-orders/{purchase}/cancel', [OperatorOrderController::class, 'cancelOrder'])->name('customer-orders.cancel');
                    Route::get('/customer-subscriptions', [OperatorSubscriptionController::class, 'index'])->name('customer-subscriptions.index');
                    Route::post('/customer-subscriptions/{subscription}/sync', [OperatorSubscriptionController::class, 'sync'])->whereNumber('subscription')->name('customer-subscriptions.sync');
                    Route::get('/customer-subscriptions/{subscription}/plan', [PlanChangeController::class, 'operatorShow'])->whereNumber('subscription')->name('customer-subscriptions.plan');
                    Route::post('/customer-subscriptions/{subscription}/plan', [PlanChangeController::class, 'operatorStore'])->whereNumber('subscription')->middleware('throttle:10,1')->name('customer-subscriptions.plan.store');
                    Route::get('/customer-services/web-hosting/create', [OperatorWebHostingController::class, 'create'])->name('customer-services.web-hosting.create');
                    Route::post('/customer-services/web-hosting', [OperatorWebHostingController::class, 'store'])->name('customer-services.web-hosting.store');
                    Route::post('/customer-offers/{offer}/cancel', [OperatorWebHostingController::class, 'cancelOffer'])->whereNumber('offer')->name('customer-offers.cancel');
                });
                Route::get('/settings/extensions/{feature}', [FeatureController::class, 'edit'])->name('settings.extensions.edit');
                Route::put('/settings/extensions/{feature}', [FeatureController::class, 'update'])->name('settings.extensions.update');
                Route::get('/settings/extensions/{feature}/services/{serviceType}', [FeatureController::class, 'editService'])->name('settings.extensions.services.edit');
                Route::put('/settings/extensions/{feature}/services/{serviceType}', [FeatureController::class, 'updateService'])->name('settings.extensions.services.update');
                Route::get('/logs', [PortalLogsController::class, 'index'])->name('logs.index');
                Route::get('/settings/logs', [PortalSettingsController::class, 'logs'])->name('settings.logs');
                Route::put('/settings/logs', [PortalSettingsController::class, 'updateLogs'])->name('settings.logs.update');
                Route::get('/settings/alerts', [AlertPreferencesController::class, 'portal'])->name('settings.alerts');
                Route::put('/settings/alerts', [AlertPreferencesController::class, 'updatePortal'])->name('settings.alerts.update');
                Route::get('/settings/api', [ApiTokenController::class, 'index'])->name('settings.api');
                Route::post('/settings/api', [ApiTokenController::class, 'store'])->middleware('throttle:10,1')->name('settings.api.store');
                Route::patch('/settings/api/{token}', [ApiTokenController::class, 'update'])->name('settings.api.update');
                Route::post('/settings/api/{token}/rotate', [ApiTokenController::class, 'rotate'])->middleware('throttle:10,1')->name('settings.api.rotate');
                Route::delete('/settings/api/{token}', [ApiTokenController::class, 'destroy'])->name('settings.api.destroy');
                Route::delete('/backups/{backup}', [BackupController::class, 'destroy'])->name('backups.destroy');
                Route::get('/settings/integrations', [IntegrationController::class, 'index'])->name('settings.integrations');
                Route::get('/settings/integrations/cloudflare', [IntegrationController::class, 'cloudflare'])->name('settings.integrations.cloudflare');
                Route::prefix('/integrations')->name('integrations.')->group(function (): void {
                    Route::get('/', [IntegrationController::class, 'index'])->name('index');
                    Route::get('/cloudflare', [IntegrationController::class, 'cloudflare'])->name('cloudflare');
                    Route::put('/cloudflare', [IntegrationController::class, 'saveCloudflare'])->name('cloudflare.save');
                    Route::post('/cloudflare/workers/{worker}/check', [IntegrationController::class, 'checkCloudflareWorker'])->middleware('throttle:30,1')->name('cloudflare.workers.check');
                    Route::post('/cloudflare/workers/{worker}/tunnel', [IntegrationController::class, 'setupCloudflareWorker'])->middleware('throttle:10,1')->name('cloudflare.workers.tunnel');
                    Route::put('/cloudflare/workers/{worker}', [IntegrationController::class, 'saveCloudflareWorker'])->middleware('throttle:10,1')->name('cloudflare.workers.save');
                    Route::post('/cloudflare/connection/test', [IntegrationController::class, 'testCloudflareConnection'])->middleware('throttle:10,1')->name('cloudflare.connection.test');
                    Route::post('/cloudflare/connection', [IntegrationController::class, 'connectCloudflare'])->name('cloudflare.connection.store');
                    Route::delete('/cloudflare/connection', [IntegrationController::class, 'disconnectCloudflare'])->name('cloudflare.connection.destroy');
                    Route::post('/cloudflare/check', [IntegrationController::class, 'checkCloudflare'])->middleware('throttle:10,1')->name('cloudflare.check');
                    Route::post('/cloudflare/storage/check', [IntegrationController::class, 'checkCloudflareStorage'])->middleware('throttle:10,1')->name('cloudflare.storage.check');
                    Route::post('/cloudflare/email/check', [IntegrationController::class, 'checkCloudflareEmail'])->middleware('throttle:10,1')->name('cloudflare.email.check');
                    Route::post('/cloudflare/tunnels', [CloudflareRoutingController::class, 'store'])->name('cloudflare.tunnels.store');
                    Route::post('/cloudflare/tunnels/{deployment}/connector', [CloudflareRoutingController::class, 'start'])->name('cloudflare.tunnels.connector');
                    Route::post('/cloudflare/tunnels/{deployment}/stop', [CloudflareRoutingController::class, 'stop'])->name('cloudflare.tunnels.stop');
                    Route::post('/cloudflare/tunnels/{deployment}/recover', [CloudflareRoutingController::class, 'recover'])->name('cloudflare.tunnels.recover');
                    Route::post('/cloudflare/tunnels/{deployment}/recover-connector', [CloudflareRoutingController::class, 'recoverConnector'])->name('cloudflare.tunnels.recover-connector');
                    Route::post('/cloudflare/tunnels/{deployment}/repair', [CloudflareRoutingController::class, 'repair'])->middleware('throttle:10,1')->name('cloudflare.tunnels.repair');
                    Route::post('/cloudflare/tunnels/{deployment}/recover-deletion', [CloudflareRoutingController::class, 'recoverDeletion'])->name('cloudflare.tunnels.recover-deletion');
                    Route::delete('/cloudflare/tunnels/{deployment}', [CloudflareRoutingController::class, 'destroy'])->name('cloudflare.tunnels.destroy');
                    Route::post('/cloudflare/tunnels/{deployment}/routes', [CloudflareRoutingController::class, 'route'])->name('cloudflare.routes.store');
                    Route::post('/cloudflare/routes/{route}/retry', [CloudflareRoutingController::class, 'retry'])->name('cloudflare.routes.retry');
                    Route::delete('/cloudflare/routes/{route}', [CloudflareRoutingController::class, 'remove'])->name('cloudflare.routes.destroy');
                });
                Route::get('/users', [OperatorUserController::class, 'index'])->name('management.users.index');
                Route::get('/users/create', [OperatorUserController::class, 'create'])->name('management.users.create');
                Route::post('/users', [OperatorUserController::class, 'store'])
                    ->middleware('throttle:10,1')->name('management.users.store');
                Route::get('/users/{user}/edit', [OperatorUserController::class, 'edit'])->name('management.users.edit');
                Route::get('/users/{user}/delete', [OperatorUserController::class, 'confirmDelete'])->name('management.users.delete');
                Route::delete('/users/{user}', [OperatorUserController::class, 'destroy'])->name('management.users.destroy');
                Route::put('/users/{user}', [OperatorUserController::class, 'update'])->name('management.users.update');
                Route::post('/users/{user}/organizations', [OperatorUserController::class, 'assign'])->name('management.users.assign');
                Route::delete('/users/{user}/organizations/{assignment}', [OperatorUserController::class, 'unassign'])->name('management.users.unassign');
                Route::get('/cloudflare', [CloudflareStatusController::class, 'show'])->name('settings.cloudflare');
                Route::post('/cloudflare/check', [CloudflareStatusController::class, 'check'])
                    ->middleware('throttle:10,1')->name('settings.cloudflare.check');
                Route::get('/organizations/{organization}/api', [ApiTokenController::class, 'index'])->name('organizations.api');
                Route::post('/organizations/{organization}/api', [ApiTokenController::class, 'store'])->middleware('throttle:10,1')->name('organizations.api.store');
                Route::patch('/organizations/{organization}/api/{token}', [ApiTokenController::class, 'update'])->name('organizations.api.update');
                Route::post('/organizations/{organization}/api/{token}/rotate', [ApiTokenController::class, 'rotate'])->middleware('throttle:10,1')->name('organizations.api.rotate');
                Route::delete('/organizations/{organization}/api/{token}', [ApiTokenController::class, 'destroy'])->name('organizations.api.destroy');
                Route::delete('/organizations/{organization}/sites/{site}/backups/{backup}', [BackupController::class, 'destroyForSite'])->name('organizations.sites.backups.destroy');
                Route::post('/organizations/{organization}/sites/{site}/backups/{backup}/restore', [SiteRecoveryController::class, 'restore'])->name('organizations.sites.backups.restore');
                Route::post('/organizations/{organization}/sites/{site}/clone', [SiteRecoveryController::class, 'clone'])->name('organizations.sites.clone');
                Route::post('/organizations/{organization}/sites/{site}/migrate', [SiteRecoveryController::class, 'migrate'])->name('organizations.sites.migrate');
                Route::get('/organizations/{organization}/sites/{site}/migration-resources', [SiteRecoveryController::class, 'resources'])
                    ->middleware('throttle:30,1')->name('organizations.sites.migration-resources');
                Route::post('/organizations/{organization}/sites/{site}/recoveries/{recovery}/routing', [SiteRecoveryController::class, 'confirmRouting'])->name('organizations.sites.recoveries.routing');
                Route::post('/organizations/{organization}/sites/{site}/recoveries/{recovery}/resume', [SiteRecoveryController::class, 'resume'])->name('organizations.sites.recoveries.resume');
                Route::post('/organizations/{organization}/sites/{site}/recoveries/{recovery}/pause', [SiteRecoveryController::class, 'pause'])->name('organizations.sites.recoveries.pause');
                Route::post('/organizations/{organization}/sites/{site}/recoveries/{recovery}/release', [SiteRecoveryController::class, 'release'])->name('organizations.sites.recoveries.release');
                Route::post('/organizations/{organization}/sites/{site}/backups/{backup}/cancel-transfer', SiteTransferCancellationController::class)->name('organizations.sites.backups.cancel-transfer');
                Route::post('/organizations/{organization}/sites/{site}/emergency-stop', SiteEmergencyStopController::class)->name('organizations.sites.emergency-stop');
                Route::post('/organizations/{organization}/sites/{site}/emergency-stop/check', [SiteEmergencyStopController::class, 'check'])->name('organizations.sites.emergency-stop.check');
                Route::post('/organizations/{organization}/sites/{site}/emergency-stop/retry', [SiteEmergencyStopController::class, 'retry'])->name('organizations.sites.emergency-stop.retry');
                Route::post('/organizations/{organization}/sites/{site}/emergency-stop/release', [SiteEmergencyStopController::class, 'release'])->name('organizations.sites.emergency-stop.release');
                Route::prefix('/organizations/{organization}/sites/{site}/environments')->name('organizations.sites.environments.')->group(function (): void {
                    Route::get('/{environment}/domain', [SiteEnvironmentController::class, 'domain'])->name('domain');
                    Route::post('/{environment}/analytics', [AnalyticsController::class, 'operator'])->whereNumber('environment')->middleware('throttle:10,1')->name('analytics');
                    Route::get('/{environment}/runtime', [RuntimeUpgradeController::class, 'show'])->name('runtime.show');
                    Route::post('/{environment}/runtime/resolve', [RuntimeUpgradeController::class, 'resolve'])->name('runtime.resolve');
                    Route::post('/{environment}/runtime', [RuntimeUpgradeController::class, 'start'])->name('runtime.start');
                    Route::post('/{environment}/runtime/{run}/submit', [RuntimeUpgradeController::class, 'submit'])->whereUuid('run')->name('runtime.submit');
                    Route::post('/{environment}/runtime/{run}/check', [RuntimeUpgradeController::class, 'check'])->whereUuid('run')->name('runtime.check');
                    Route::post('/{environment}/runtime/{run}/retry', [RuntimeUpgradeController::class, 'retry'])->whereUuid('run')->name('runtime.retry');
                    Route::post('/{environment}/runtime/{run}/recover', [RuntimeUpgradeController::class, 'recover'])->whereUuid('run')->name('runtime.recover');
                    Route::post('/{environment}/runtime/{run}/cancel', [RuntimeUpgradeController::class, 'cancel'])->whereUuid('run')->name('runtime.cancel');
                    Route::post('/{environment}/backup', [SiteEnvironmentController::class, 'backup'])->name('backup');
                    Route::get('/sync/tables/{environment}', [SiteEnvironmentController::class, 'syncTables'])->name('sync.tables');
                    Route::post('/sync/{run}/reconcile', [SiteEnvironmentController::class, 'reconcileSync'])->name('sync.reconcile');
                    Route::post('/sync/{run}/release', [SiteEnvironmentController::class, 'releaseSync'])->name('sync.release');
                    Route::delete('/sync/history', [SiteEnvironmentController::class, 'clearSyncHistory'])->name('sync.history.clear');
                    Route::get('/{environment}/theme', [SiteEnvironmentController::class, 'editTheme'])->name('theme.edit');
                    Route::get('/{environment}/theme/status', [SiteEnvironmentController::class, 'themeEditorStatus'])->name('theme.status');
                    Route::post('/{environment}/theme/browser', [SiteEnvironmentController::class, 'openThemeBrowser'])->name('theme.browser');
                    Route::get('/{environment}/ssh', [SiteEnvironmentController::class, 'showSSH'])->name('ssh.show');
                    Route::get('/{environment}/ssh/status', [SiteEnvironmentController::class, 'sshStatus'])->name('ssh.status');
                    Route::put('/{environment}/ssh', [SiteEnvironmentController::class, 'updateSSH'])->name('ssh.update');
                    Route::delete('/{environment}/ssh', [SiteEnvironmentController::class, 'disableSSH'])->name('ssh.disable');
                    Route::get('/{environment}/ssh/connection/{kind}', [SiteEnvironmentController::class, 'sshConnectionFile'])->name('ssh.connection');
                    Route::delete('/{environment}/theme', [SiteEnvironmentController::class, 'stopThemeEditor'])->name('theme.stop');
                    Route::get('/create', [SiteEnvironmentController::class, 'create'])->name('create');
                    Route::get('/create/capacity', [SiteEnvironmentController::class, 'creationCapacity'])->middleware('throttle:30,1')->name('create.capacity');
                    Route::post('/remote-seeds', [SiteEnvironmentController::class, 'prepareRemote'])->name('remote-seeds.store');
                    Route::post('/remote-seeds/{recovery}/create', [SiteEnvironmentController::class, 'createRemote'])->whereUuid('recovery')->name('remote-seeds.create');
                    Route::post('/sync/run', [SiteEnvironmentController::class, 'syncRun'])->name('sync.run');
                    Route::get('/{environment}/wordpress-administrators/create', [SiteEnvironmentController::class, 'createWordPressAdministrator'])->name('wordpress-administrators.create');
                    Route::post('/{environment}/wordpress-administrators', [SiteEnvironmentController::class, 'storeWordPressAdministrator'])->middleware('throttle:10,1')->name('wordpress-administrators.store');
                    Route::post('/{environment}/information', [SiteEnvironmentController::class, 'information'])->name('information');
                    Route::post('/{environment}/recover', [SiteEnvironmentController::class, 'recover'])->name('recover');
                    Route::get('/', [SiteEnvironmentController::class, 'index'])->name('index');
                    Route::post('/', [SiteEnvironmentController::class, 'store'])->name('store');
                    Route::post('/{environment}/refresh', [SiteEnvironmentController::class, 'refresh'])->name('refresh');
                    Route::post('/{environment}/lifecycle', [SiteEnvironmentController::class, 'lifecycle'])->name('lifecycle');
                    Route::put('/{environment}/resources', [SiteEnvironmentController::class, 'resources'])->name('resources');
                    Route::put('/{environment}/uptime', [SiteEnvironmentController::class, 'uptime'])->name('uptime');
                    Route::get('/{environment}/resources/capacity', [SiteEnvironmentController::class, 'resourceCapacity'])
                        ->middleware('throttle:30,1')->name('resources.capacity');
                    Route::delete('/{environment}', [SiteEnvironmentController::class, 'destroy'])->name('destroy');
                    Route::post('/{environment}/routes/reconcile', [SiteEnvironmentController::class, 'reconcileRoute'])->name('routes.reconcile');
                    Route::delete('/{environment}/routes', [SiteEnvironmentController::class, 'removeRoute'])->name('routes.remove');
                    Route::put('/{environment}/address', [SiteEnvironmentController::class, 'changeAddress'])->name('address');
                    Route::post('/{environment}/address', [SiteEnvironmentController::class, 'prepareAddress'])->name('address.prepare');
                    Route::post('/{environment}/address/reconcile', [SiteEnvironmentController::class, 'reconcileAddress'])->name('address.reconcile');
                });
                Route::get('/organizations/create', [OrganizationDirectoryController::class, 'create'])->name('organizations.create');
                Route::get('/organizations/{organization}', [OrganizationManagementController::class, 'show'])->name('organizations.show');
                Route::middleware(CustomerPortalEnabled::class)->group(function (): void {
                    Route::get('/organizations/{organization}/users', [OrganizationManagementController::class, 'show'])->name('organizations.users');
                    Route::patch('/organizations/{organization}/customer-mfa', [OrganizationManagementController::class, 'updateCustomerMfa'])->middleware('throttle:10,1')->name('organizations.customer-mfa.update');
                    Route::put('/organizations/{organization}/customer-billing-contact', [OrganizationManagementController::class, 'updateCustomerBillingContact'])->middleware('throttle:10,1')->name('organizations.customer-billing-contact.update');
                    Route::put('/organizations/{organization}/customer-alerts', [OrganizationManagementController::class, 'updateCustomerAlerts'])->middleware('throttle:10,1')->name('organizations.customer-alerts.update');
                    Route::get('/organizations/{organization}/users/{customer}', [OrganizationManagementController::class, 'showCustomer'])
                        ->whereNumber('customer')->name('organizations.users.customer');
                    Route::post('/organizations/{organization}/users', [OperatorCustomerController::class, 'store'])
                        ->middleware('throttle:10,1')->name('organizations.users.store');
                    Route::post('/organizations/{organization}/users/invitations/{invitation}/resend', [OperatorCustomerController::class, 'resend'])
                        ->middleware('throttle:10,1')->name('organizations.users.invitations.resend');
                    Route::delete('/organizations/{organization}/users/invitations/{invitation}', [OperatorCustomerController::class, 'cancel'])
                        ->name('organizations.users.invitations.cancel');
                });
                Route::get('/organizations/{organization}/settings', [OrganizationManagementController::class, 'show'])->name('organizations.settings');
                Route::put('/organizations/{organization}/operator-alerts', [OrganizationManagementController::class, 'updateOperatorAlerts'])->middleware('throttle:10,1')->name('organizations.operator-alerts.update');
                Route::get('/organizations/{organization}/workers', [OrganizationManagementController::class, 'show'])->name('organizations.workers');
                Route::get('/organizations/{organization}/domains', [OrganizationDomainController::class, 'index'])->name('organizations.domains');
                Route::post('/organizations/{organization}/domains', [OrganizationDomainController::class, 'store'])->name('organizations.domains.store');
                Route::post('/organizations/{organization}/domains/{domain}/verify', [OrganizationDomainController::class, 'verify'])->middleware('throttle:10,1')->name('organizations.domains.verify');
                Route::post('/organizations/{organization}/domains/{domain}/prepare', [OrganizationDomainController::class, 'prepareCloudflare'])->middleware('throttle:10,1')->name('organizations.domains.prepare');
                Route::post('/organizations/{organization}/domains/{domain}/validation', [OrganizationDomainController::class, 'checkCloudflare'])->middleware('throttle:10,1')->name('organizations.domains.validation');
                Route::get('/organizations/{organization}/sites/create', [OrganizationSiteController::class, 'create'])->name('organizations.sites.create');
                Route::get('/organizations/{organization}/sites/workers/{worker}/capacity', [WorkerResourceController::class, 'preview'])
                    ->middleware('throttle:30,1')->name('organizations.sites.workers.capacity');
                Route::post('/organizations/{organization}/sites/workers/{worker}/domains/check', [OrganizationSiteController::class, 'checkDomainWorker'])->middleware('throttle:10,1')->name('organizations.sites.workers.check');
                Route::post('/organizations/{organization}/sites', [OrganizationSiteController::class, 'store'])->name('organizations.sites.store');
                Route::post('/organizations/{organization}/sites/{site}/refresh', [OrganizationSiteController::class, 'refresh'])->name('organizations.sites.refresh');
                Route::put('/organizations/{organization}/sites/{site}/backup-location', [SiteBackupLocationController::class, 'organization'])->name('organizations.sites.backup-location.update');
                Route::post('/organizations/{organization}/sites/{site}/lifecycle', [OrganizationSiteController::class, 'lifecycle'])->name('organizations.sites.lifecycle');
                Route::delete('/organizations/{organization}/sites/{site}', [OrganizationSiteController::class, 'destroy'])->name('organizations.sites.destroy');
                Route::get('/organizations/{organization}/sites/{site}', [OrganizationManagementController::class, 'showSite'])->name('organizations.sites.show');
                Route::put('/organizations/{organization}/details', [OrganizationManagementController::class, 'updateDetails'])->name('organizations.details.update');
                Route::put('/organizations/{organization}/customer-ssh', [OrganizationManagementController::class, 'updateCustomerSsh'])->name('organizations.customer-ssh.update');
                Route::put('/organizations/{organization}/customer-vscode', [OrganizationManagementController::class, 'updateCustomerVscode'])->name('organizations.customer-vscode.update');
                Route::delete('/organizations/{organization}/domains/{domain}', [OrganizationManagementController::class, 'removeDomain'])->name('organizations.domains.destroy');
                Route::post('/organizations/{organization}/sites/{site}/release-reservation', [OrganizationSiteReservationController::class, 'destroy'])
                    ->name('organizations.sites.release-reservation');
                Route::post('/organizations/{organization}/sites/{site}/release-action', [OrganizationSiteReservationController::class, 'releaseAction'])
                    ->name('organizations.sites.release-action');
                Route::post('/organizations/{organization}/workers', [OrganizationWorkerController::class, 'store'])->name('organizations.workers.store');
                Route::delete('/organizations/{organization}/workers/{worker}', [OrganizationWorkerController::class, 'destroy'])->name('organizations.workers.destroy');
                Route::delete('/organizations/{organization}', [OrganizationManagementController::class, 'destroy'])->name('organizations.destroy');
                Route::post('/organizations/{organization}/domains/{domain}/cloudflare', [CloudflareHostnameController::class, 'store'])
                    ->middleware('throttle:10,1')->name('organizations.domains.cloudflare.store');
                Route::post('/organizations/{organization}/domains/{domain}/cloudflare/check', [CloudflareHostnameController::class, 'check'])
                    ->middleware('throttle:10,1')->name('organizations.domains.cloudflare.check');
                Route::delete('/organizations/{organization}/domains/{domain}/cloudflare', [CloudflareHostnameController::class, 'destroy'])
                    ->middleware('throttle:10,1')->name('organizations.domains.cloudflare.destroy');
                Route::post('/organizations/{organization}/domains/{domain}/cloudflare/release', [CloudflareHostnameController::class, 'release'])
                    ->name('organizations.domains.cloudflare.release');
            });
            Route::get('/settings', [PortalSettingsController::class, 'edit'])->name('settings.edit');
            Route::get('/settings/backups', [BackupSettingsController::class, 'edit'])->name('settings.backups');
            Route::put('/settings/backups', [BackupSettingsController::class, 'update'])->name('settings.backups.update');
            Route::put('/settings/backups/location', [BackupSettingsController::class, 'updateLocation'])->name('settings.backups.location');
            Route::get('/settings/features', [PortalSettingsController::class, 'features'])->name('settings.features');
            Route::put('/settings', [PortalSettingsController::class, 'update'])->name('settings.update');
            Route::put('/settings/security', [PortalSettingsController::class, 'updateSecurity'])->name('settings.security.update');
            Route::put('/settings/features', [PortalSettingsController::class, 'updateFeatures'])->name('settings.features.update');
            Route::get('/settings/demo', [DemoSettingsController::class, 'edit'])->name('settings.demo');
            Route::put('/settings/demo', [DemoSettingsController::class, 'update'])->name('settings.demo.update');
            Route::post('/settings/demo/source', [DemoSettingsController::class, 'createSource'])->name('settings.demo.source.store');
            Route::post('/settings/demo/tests', [DemoSettingsController::class, 'createTest'])
                ->middleware(['password.confirm', 'throttle:6,1'])->name('settings.demo.tests.store');
            Route::post('/settings/demo/tests/{demo}/credentials', [DemoSettingsController::class, 'claimTest'])
                ->whereUuid('demo')->middleware(['password.confirm', 'throttle:6,1'])->name('settings.demo.tests.credentials');
            Route::get('/organizations', [OrganizationDirectoryController::class, 'index'])->name('organizations.index');

            Route::middleware('password.confirm')->group(function (): void {
                Route::get('/settings/mail', [MailSettingsController::class, 'edit'])->name('settings.mail');
                Route::put('/settings/currency', [PortalSettingsController::class, 'updateCurrency'])->name('settings.currency.update');
                Route::put('/settings/mail', [MailSettingsController::class, 'update'])->name('settings.mail.update');
                Route::post('/settings/mail/test', [MailSettingsController::class, 'test'])->middleware('throttle:6,1')->name('settings.mail.test');
                Route::get('/infrastructure/sizes', [EnvironmentSizeController::class, 'edit'])->name('infrastructure.sizes');
                Route::get('/infrastructure/calculator', [EnvironmentSizeController::class, 'calculator'])->name('infrastructure.calculator');
                Route::get('/infrastructure/provider-sizes', [ProviderSizeController::class, 'edit'])->name('infrastructure.provider-sizes');
                Route::put('/infrastructure/provider-sizes', [ProviderSizeController::class, 'update'])->name('infrastructure.provider-sizes.update');
                Route::get('/infrastructure/profiles', [ProvisioningProfileController::class, 'edit'])->name('infrastructure.profiles');
                Route::put('/infrastructure/profiles', [ProvisioningProfileController::class, 'update'])->name('infrastructure.profiles.update');
                Route::get('/infrastructure/locations', [LocationController::class, 'index'])->name('infrastructure.locations.index');
                Route::post('/infrastructure/locations', [LocationController::class, 'store'])->name('infrastructure.locations.store');
                Route::put('/infrastructure/locations/{location}', [LocationController::class, 'update'])->whereNumber('location')->name('infrastructure.locations.update');
                Route::delete('/infrastructure/locations/{location}', [LocationController::class, 'destroy'])->whereNumber('location')->name('infrastructure.locations.destroy');
                Route::get('/infrastructure/pools', [WorkerPoolController::class, 'index'])->name('infrastructure.pools.index');
                Route::get('/infrastructure/pools/{pool}/runs', [InfrastructureRunController::class, 'index'])->whereNumber('pool')->name('infrastructure.runs.index');
                Route::post('/infrastructure/pools/{pool}/runs', [InfrastructureRunController::class, 'store'])->whereNumber('pool')->middleware('throttle:6,1')->name('infrastructure.runs.store');
                Route::post('/infrastructure/pools/{pool}/runs/{run}', [InfrastructureRunController::class, 'refresh'])->whereNumber('pool')->whereUuid('run')->middleware('throttle:30,1')->name('infrastructure.runs.refresh');
                Route::post('/infrastructure/pools/{pool}/runs/{run}/failure', [InfrastructureRunController::class, 'markFailed'])->whereNumber('pool')->whereUuid('run')->middleware('throttle:6,1')->name('infrastructure.runs.failure');
                Route::get('/infrastructure/pools/create', [WorkerPoolController::class, 'create'])->name('infrastructure.pools.create');
                Route::post('/infrastructure/pools', [WorkerPoolController::class, 'store'])->name('infrastructure.pools.store');
                Route::get('/infrastructure/pools/{pool}/edit', [WorkerPoolController::class, 'edit'])->whereNumber('pool')->name('infrastructure.pools.edit');
                Route::put('/infrastructure/pools/{pool}', [WorkerPoolController::class, 'update'])->whereNumber('pool')->name('infrastructure.pools.update');
                Route::delete('/infrastructure/pools/{pool}', [WorkerPoolController::class, 'destroy'])->whereNumber('pool')->name('infrastructure.pools.destroy');
                Route::put('/infrastructure/sizes', [EnvironmentSizeController::class, 'update'])->name('infrastructure.sizes.update');
                Route::get('/workers', [WorkerConnectionController::class, 'index'])->name('workers.index');
                Route::get('/workers/{worker}/usage', [WorkerResourceController::class, 'usage'])->middleware('throttle:6,1')->name('workers.usage');
                Route::get('/workers/bundle', [WorkerBundleController::class, 'create'])
                    ->middleware(NoWorkerBundleCache::class)->name('workers.bundle.create');
                Route::post('/workers/bundle', [WorkerBundleController::class, 'store'])
                    ->middleware(['throttle:2,1', NoWorkerBundleCache::class])->name('workers.bundle.store');
                Route::get('/workers/bundle/{build}', [WorkerBundleController::class, 'show'])
                    ->middleware(NoWorkerBundleCache::class)->name('workers.bundle.show');
                Route::post('/workers/bundle/{build}/download', [WorkerBundleController::class, 'download'])
                    ->middleware(NoWorkerBundleCache::class)->name('workers.bundle.download');
                Route::get('/workers/create', [WorkerConnectionController::class, 'create'])->name('workers.create');
                Route::post('/workers', [WorkerConnectionController::class, 'store'])->name('workers.store');
                Route::get('/workers/{worker}/edit', [WorkerConnectionController::class, 'edit'])->name('workers.edit');
                Route::get('/workers/{worker}', [WorkerConnectionController::class, 'show'])->name('workers.show');
                Route::post('/workers/{worker}/identity', [WorkerIdentityController::class, 'store'])
                    ->middleware(['throttle:2,1', NoWorkerBundleCache::class])->name('workers.identity.store');
                Route::post('/workers/{worker}/identity/download', [WorkerIdentityController::class, 'download'])
                    ->middleware(NoWorkerBundleCache::class)->name('workers.identity.download');
                Route::post('/workers/{worker}/identity/reissue', [WorkerIdentityController::class, 'reissue'])
                    ->middleware(['throttle:2,1', NoWorkerBundleCache::class])->name('workers.identity.reissue');
                Route::post('/workers/{worker}/identity/activate', [WorkerIdentityController::class, 'activate'])
                    ->middleware('throttle:10,1')->name('workers.identity.activate');
                Route::delete('/workers/{worker}/identity', [WorkerIdentityController::class, 'destroy'])
                    ->middleware('throttle:10,1')->name('workers.identity.destroy');
                Route::post('/workers/{worker}/updates', [WorkerConnectionController::class, 'remoteUpdate'])
                    ->middleware('throttle:3,1')->name('workers.updates.store');
                Route::get('/workers/{worker}/runtime', [WorkerConnectionController::class, 'runtime'])->name('workers.runtime.show');
                Route::post('/workers/{worker}/runtime/resolve', [WorkerConnectionController::class, 'resolveRuntime'])
                    ->middleware('throttle:3,1,worker-runtime-resolve:')->name('workers.runtime.resolve');
                Route::post('/workers/{worker}/runtime/default', [WorkerConnectionController::class, 'selectRuntime'])
                    ->middleware('throttle:3,1,worker-runtime-default:')->name('workers.runtime.default');
                Route::put('/workers/{worker}', [WorkerConnectionController::class, 'update'])->name('workers.update');
                Route::post('/workers/{worker}/check', [WorkerConnectionController::class, 'check'])
                    ->middleware('throttle:10,1')->name('workers.check');
                Route::delete('/workers/{worker}', [WorkerConnectionController::class, 'destroy'])->name('workers.destroy');
                Route::post('/workers/{worker}/cloudflare-tunnel', [CloudflareTunnelController::class, 'store'])
                    ->middleware('throttle:10,1')->name('workers.cloudflare.store');
                Route::post('/workers/{worker}/cloudflare-tunnel/check', [CloudflareTunnelController::class, 'check'])
                    ->middleware('throttle:10,1')->name('workers.cloudflare.check');
                Route::delete('/workers/{worker}/cloudflare-tunnel', [CloudflareTunnelController::class, 'destroy'])
                    ->middleware('throttle:10,1')->name('workers.cloudflare.destroy');
                Route::post('/workers/{worker}/cloudflare-tunnel/release', [CloudflareTunnelController::class, 'release'])
                    ->name('workers.cloudflare.release');
                Route::get('/security', [ManagementSecurityController::class, 'show'])->name('management.security');
                Route::put('/security/profile', [ManagementSecurityController::class, 'updateProfile'])
                    ->middleware('throttle:6,1')->name('management.security.profile');
                Route::put('/security/password', [ManagementSecurityController::class, 'updatePassword'])
                    ->middleware('throttle:6,1')->name('management.security.password');
                Route::post('/security/two-factor', [ManagementSecurityController::class, 'enable'])->name('management.security.enable');
                Route::post('/security/two-factor/confirm', [ManagementSecurityController::class, 'confirm'])
                    ->middleware('throttle:6,1')->name('management.security.confirm');
                Route::delete('/security/two-factor', [ManagementSecurityController::class, 'disable'])->name('management.security.disable');
            });
        });
    });
});
