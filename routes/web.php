<?php

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Http\Controllers\AuthenticatedSessionController;
use Laravel\Fortify\Http\Controllers\ConfirmablePasswordController;
use Laravel\Fortify\Http\Controllers\TwoFactorAuthenticatedSessionController;
use MM\Aeris\Http\Controllers\BackupController;
use MM\Aeris\Http\Controllers\CloudflareHostnameController;
use MM\Aeris\Http\Controllers\CloudflareRoutingController;
use MM\Aeris\Http\Controllers\CloudflareStatusController;
use MM\Aeris\Http\Controllers\CloudflareTunnelController;
use MM\Aeris\Http\Controllers\IntegrationController;
use MM\Aeris\Http\Controllers\ManagementDashboardController;
use MM\Aeris\Http\Controllers\ManagementSecurityController;
use MM\Aeris\Http\Controllers\OnboardingController;
use MM\Aeris\Http\Controllers\OrganizationDirectoryController;
use MM\Aeris\Http\Controllers\OrganizationManagementController;
use MM\Aeris\Http\Controllers\OrganizationWorkerController;
use MM\Aeris\Http\Controllers\PortalSettingsController;
use MM\Aeris\Http\Controllers\PortalSetupController;
use MM\Aeris\Http\Controllers\PortalUserController;
use MM\Aeris\Http\Controllers\SiteController;
use MM\Aeris\Http\Controllers\SiteEnvironmentController;
use MM\Aeris\Http\Controllers\SiteRecoveryController;
use MM\Aeris\Http\Controllers\UserChallengeController;
use MM\Aeris\Http\Controllers\UserDomainController;
use MM\Aeris\Http\Controllers\UserEmailVerificationController;
use MM\Aeris\Http\Controllers\UserInvitationController;
use MM\Aeris\Http\Controllers\UserManagementController;
use MM\Aeris\Http\Controllers\UserOrganizationController;
use MM\Aeris\Http\Controllers\UserOrganizationSettingsController;
use MM\Aeris\Http\Controllers\UserRegistrationController;
use MM\Aeris\Http\Controllers\UserSecurityController;
use MM\Aeris\Http\Controllers\UserSessionController;
use MM\Aeris\Http\Controllers\UserSiteController;
use MM\Aeris\Http\Controllers\UserSiteReservationController;
use MM\Aeris\Http\Controllers\UserSocialController;
use MM\Aeris\Http\Controllers\WorkerBundleController;
use MM\Aeris\Http\Controllers\WorkerConnectionController;
use MM\Aeris\Http\Middleware\AuthenticateOnboardingApi;
use MM\Aeris\Http\Middleware\AuthenticateUser;
use MM\Aeris\Http\Middleware\AuthorizePortalUser;
use MM\Aeris\Http\Middleware\NoWorkerBundleCache;
use MM\Aeris\Http\Middleware\PortalAccess;
use MM\Aeris\Http\Middleware\PrivateAuthenticationResponse;
use MM\Aeris\Http\Middleware\RedirectUserIfAuthenticated;
use MM\Aeris\Http\Middleware\RequireManagementMfa;
use MM\Aeris\Http\Middleware\RequireOrganizationsEnabled;
use MM\Aeris\Http\Middleware\RequireUserMfa;
use MM\Aeris\Http\Middleware\RequireUserPassword;
use MM\Aeris\Http\Middleware\RequireUsersEnabled;
use MM\Aeris\Http\Middleware\UserFortifyContext;

Route::middleware(PortalAccess::class)->group(function (): void {
    Route::get('/branding/logo', [PortalSettingsController::class, 'logo'])->name('branding.logo');
    Route::redirect('/', '/management');
    Route::post('/api/onboarding/organizations', [OnboardingController::class, 'store'])
        ->middleware(['throttle:30,1', AuthenticateOnboardingApi::class])
        ->withoutMiddleware(PreventRequestForgery::class)
        ->name('onboarding.organizations.store');
    Route::get('/api/onboarding/organizations/status', [OnboardingController::class, 'status'])
        ->middleware(['throttle:30,1', AuthenticateOnboardingApi::class])
        ->name('onboarding.organizations.status');

    Route::post('/user/logout', [UserSessionController::class, 'logout'])
        ->middleware(AuthenticateUser::class)->name('user.logout');
    Route::middleware(RequireUsersEnabled::class)->group(function (): void {
        Route::get('/user/social/{provider}', [UserSocialController::class, 'login'])
            ->middleware('throttle:10,1')->name('user.social.login');
        Route::get('/user/social/{provider}/callback', [UserSocialController::class, 'callback'])
            ->middleware([PrivateAuthenticationResponse::class, 'throttle:10,1'])->name('user.social.callback');
        Route::get('/user/invitation', [UserInvitationController::class, 'show'])->name('user.invitations.accept');
        Route::post('/user/invitation', [UserInvitationController::class, 'accept'])
            ->middleware('throttle:10,1')->name('user.invitations.submit');
        Route::middleware([RedirectUserIfAuthenticated::class, UserFortifyContext::class])->group(function (): void {
            Route::redirect('/user/login', '/login');
            Route::get('/login', [UserSessionController::class, 'show'])->name('user.login');
            Route::post('/login', [UserSessionController::class, 'store'])->name('user.login.submit');
            Route::get('/register', [UserRegistrationController::class, 'create'])->name('user.register');
            Route::post('/register', [UserRegistrationController::class, 'store'])->middleware('throttle:10,1')->name('user.register.submit');
            Route::get('/user/two-factor-challenge', [UserChallengeController::class, 'show'])->name('user.two-factor.login');
            Route::post('/user/two-factor-challenge', [UserChallengeController::class, 'store'])
                ->middleware('throttle:6,1')->name('user.two-factor.submit');
        });
        Route::middleware([AuthenticateUser::class, RequireUserMfa::class])->group(function (): void {
            Route::get('/user', [UserOrganizationController::class, 'index'])->name('user.home');
            Route::post('/user/email/verification', [UserEmailVerificationController::class, 'send'])
                ->middleware('throttle:6,1')->name('user.verification.send');
            Route::get('/user/email/verify/{user}/{hash}', [UserEmailVerificationController::class, 'verify'])
                ->middleware(['signed', PrivateAuthenticationResponse::class, 'throttle:6,1'])->name('user.verification.verify');
            Route::get('/user/organizations/create', [UserOrganizationSettingsController::class, 'create'])
                ->middleware([RequireOrganizationsEnabled::class, RequireUserPassword::class])->name('user.organizations.create');
            Route::get('/user/organizations/{organization}', [UserOrganizationController::class, 'show'])->name('user.organizations.show');
            Route::get('/user/confirm-password', [UserSecurityController::class, 'passwordForm'])->name('user.password.confirm');
            Route::post('/user/confirm-password', [UserSecurityController::class, 'confirmPassword'])
                ->middleware('throttle:6,1')->name('user.password.confirm.submit');
            Route::middleware(RequireUserPassword::class)->group(function (): void {
                Route::delete('/user/organizations/{organization}/sites/{site}/backups/{backup}', [BackupController::class, 'destroyForSite'])->name('user.organizations.sites.backups.destroy');
                Route::post('/user/organizations/{organization}/sites/{site}/backups/{backup}/restore', [SiteRecoveryController::class, 'restore'])->name('user.organizations.sites.backups.restore');
                Route::post('/user/organizations/{organization}/sites/{site}/clone', [SiteRecoveryController::class, 'clone'])->name('user.organizations.sites.clone');
                Route::post('/user/organizations', [UserOrganizationSettingsController::class, 'store'])
                    ->middleware(RequireOrganizationsEnabled::class)->name('user.organizations.store');
                Route::get('/user/organizations/{organization}/settings', [UserOrganizationSettingsController::class, 'edit'])
                    ->middleware(RequireOrganizationsEnabled::class)->name('user.organizations.settings');
                Route::put('/user/organizations/{organization}/settings', [UserOrganizationSettingsController::class, 'update'])
                    ->middleware(RequireOrganizationsEnabled::class)->name('user.organizations.settings.update');
                Route::delete('/user/organizations/{organization}/settings', [UserOrganizationSettingsController::class, 'destroy'])
                    ->middleware(RequireOrganizationsEnabled::class)->name('user.organizations.settings.destroy');
                Route::post('/user/security/social/{provider}', [UserSocialController::class, 'link'])
                    ->middleware('throttle:10,1')->name('user.social.link');
                Route::delete('/user/security/social/{provider}', [UserSocialController::class, 'unlink'])
                    ->name('user.social.unlink');
                Route::get('/user/organizations/{organization}/members', [UserOrganizationController::class, 'manage'])->name('user.organizations.members');
                Route::get('/user/organizations/{organization}/members/add', [UserOrganizationController::class, 'addMember'])->name('user.organizations.members.add');
                Route::post('/user/organizations/{organization}/members', [UserOrganizationController::class, 'createUser'])
                    ->middleware('throttle:10,1')->name('user.organizations.members.create');
                Route::get('/user/organizations/{organization}/domains', [UserDomainController::class, 'index'])->name('user.organizations.domains');
                Route::prefix('/user/organizations/{organization}/sites/{site}/environments')->name('user.organizations.sites.environments.')->group(function (): void {
                    Route::post('/{environment}/backup', [SiteEnvironmentController::class, 'backup'])->name('backup');
                    Route::get('/sync/tables/{environment}', [SiteEnvironmentController::class, 'syncTables'])->name('sync.tables');
                    Route::post('/sync/{run}/reconcile', [SiteEnvironmentController::class, 'reconcileSync'])->name('sync.reconcile');
                    Route::post('/sync/{run}/release', [SiteEnvironmentController::class, 'releaseSync'])->name('sync.release');
                    Route::delete('/sync/history', [SiteEnvironmentController::class, 'clearSyncHistory'])->name('sync.history.clear');
                    Route::get('/{environment}/theme', [SiteEnvironmentController::class, 'editTheme'])->name('theme.edit');
                    Route::get('/{environment}/theme/status', [SiteEnvironmentController::class, 'themeEditorStatus'])->name('theme.status');
                    Route::post('/{environment}/theme/browser', [SiteEnvironmentController::class, 'openThemeBrowser'])->name('theme.browser');
                    Route::post('/{environment}/theme/desktop', [SiteEnvironmentController::class, 'connectThemeDesktop'])->name('theme.desktop');
                    Route::get('/{environment}/theme/connection/{kind}', [SiteEnvironmentController::class, 'themeConnectionFile'])->name('theme.connection');
                    Route::delete('/{environment}/theme', [SiteEnvironmentController::class, 'stopThemeEditor'])->name('theme.stop');
                    Route::get('/create', [SiteEnvironmentController::class, 'create'])->name('create');
                    Route::post('/sync/run', [SiteEnvironmentController::class, 'syncRun'])->name('sync.run');
                    Route::get('/{environment}/wordpress-administrators/create', [SiteEnvironmentController::class, 'createWordPressAdministrator'])->name('wordpress-administrators.create');
                    Route::post('/{environment}/wordpress-administrators', [SiteEnvironmentController::class, 'storeWordPressAdministrator'])->middleware('throttle:10,1')->name('wordpress-administrators.store');
                    Route::post('/{environment}/information', [SiteEnvironmentController::class, 'information'])->name('information');
                    Route::get('/', [SiteEnvironmentController::class, 'index'])->name('index');
                    Route::post('/', [SiteEnvironmentController::class, 'store'])->name('store');
                    Route::put('/sync', [SiteEnvironmentController::class, 'sync'])->name('sync');
                    Route::post('/{environment}/refresh', [SiteEnvironmentController::class, 'refresh'])->name('refresh');
                    Route::post('/{environment}/lifecycle', [SiteEnvironmentController::class, 'lifecycle'])->name('lifecycle');
                    Route::delete('/{environment}', [SiteEnvironmentController::class, 'destroy'])->name('destroy');
                    Route::post('/{environment}/routes/reconcile', [SiteEnvironmentController::class, 'reconcileRoute'])->name('routes.reconcile');
                    Route::delete('/{environment}/routes', [SiteEnvironmentController::class, 'removeRoute'])->name('routes.remove');
                    Route::put('/{environment}/address', [SiteEnvironmentController::class, 'changeAddress'])->name('address');
                    Route::post('/{environment}/address', [SiteEnvironmentController::class, 'prepareAddress'])->name('address.prepare');
                    Route::post('/{environment}/address/reconcile', [SiteEnvironmentController::class, 'reconcileAddress'])->name('address.reconcile');
                });
                Route::get('/user/organizations/{organization}/sites/create', [UserSiteController::class, 'create'])->name('user.organizations.sites.create');
                Route::post('/user/organizations/{organization}/sites/workers/{worker}/domains/check', [UserSiteController::class, 'checkDomainWorker'])
                    ->middleware('throttle:10,1')->name('user.organizations.sites.workers.check');
                Route::post('/user/organizations/{organization}/sites', [UserSiteController::class, 'store'])
                    ->middleware('throttle:10,1')->name('user.organizations.sites.store');
                Route::post('/user/organizations/{organization}/sites/{site}/refresh', [UserSiteController::class, 'refresh'])
                    ->middleware('throttle:10,1')->name('user.organizations.sites.refresh');
                Route::post('/user/organizations/{organization}/sites/{site}/lifecycle', [UserSiteController::class, 'lifecycle'])
                    ->middleware('throttle:10,1')->name('user.organizations.sites.lifecycle');
                Route::delete('/user/organizations/{organization}/sites/{site}', [UserSiteController::class, 'destroy'])
                    ->middleware('throttle:10,1')->name('user.organizations.sites.destroy');
                Route::post('/user/organizations/{organization}/domains', [UserDomainController::class, 'store'])->name('user.organizations.domains.store');
                Route::post('/user/organizations/{organization}/domains/{domain}/verify', [UserDomainController::class, 'verify'])
                    ->middleware('throttle:10,1')->name('user.organizations.domains.verify');
                Route::post('/user/organizations/{organization}/domains/{domain}/prepare', [UserDomainController::class, 'prepareCloudflare'])
                    ->middleware('throttle:10,1')->name('user.organizations.domains.prepare');
                Route::post('/user/organizations/{organization}/domains/{domain}/validation', [UserDomainController::class, 'checkCloudflare'])
                    ->middleware('throttle:10,1')->name('user.organizations.domains.validation');
                Route::delete('/user/organizations/{organization}/domains/{domain}', [UserDomainController::class, 'destroy'])->name('user.organizations.domains.destroy');
                Route::post('/user/organizations/{organization}/invitations', [UserOrganizationController::class, 'invite'])
                    ->middleware('throttle:10,1')->name('user.organizations.invitations.send');
                Route::delete('/user/organizations/{organization}/invitations/{invitation}', [UserOrganizationController::class, 'revoke'])
                    ->name('user.organizations.invitations.revoke');
                Route::put('/user/organizations/{organization}/security', [UserOrganizationController::class, 'updateSecurity'])
                    ->name('user.organizations.security');
                Route::put('/user/organizations/{organization}/members/{user}', [UserOrganizationController::class, 'member'])
                    ->name('user.organizations.members.update');
                Route::get('/user/security', [UserSecurityController::class, 'show'])->name('user.security');
                Route::put('/user/security/profile', [UserSecurityController::class, 'updateProfile'])
                    ->middleware('throttle:6,1')->name('user.security.profile');
                Route::put('/user/security/password', [UserSecurityController::class, 'updatePassword'])
                    ->middleware('throttle:6,1')->name('user.security.password');
                Route::post('/user/security/two-factor', [UserSecurityController::class, 'enable'])->name('user.security.enable');
                Route::post('/user/security/two-factor/confirm', [UserSecurityController::class, 'confirm'])
                    ->middleware('throttle:6,1')->name('user.security.confirm');
                Route::delete('/user/security/two-factor', [UserSecurityController::class, 'disable'])->name('user.security.disable');
            });
            Route::get('/user/organizations/{organization}/sites/{site}', [UserOrganizationController::class, 'showSite'])
                ->name('user.organizations.sites.show');
        });
    });

    Route::middleware('guest:management')->group(function (): void {
        Route::get('/management/login', [AuthenticatedSessionController::class, 'create'])->name('login');
        Route::post('/management/login', [AuthenticatedSessionController::class, 'store'])->name('management.login');
        Route::get('/management/two-factor-challenge', [TwoFactorAuthenticatedSessionController::class, 'create'])->name('two-factor.login');
        Route::post('/management/two-factor-challenge', [TwoFactorAuthenticatedSessionController::class, 'store'])
            ->middleware('throttle:6,1')->name('management.two-factor.login');
    });

    Route::middleware('auth:management')->group(function (): void {
        Route::post('/management/logout', [AuthenticatedSessionController::class, 'destroy'])->name('logout');
        Route::get('/management/confirm-password', [ConfirmablePasswordController::class, 'show'])->name('password.confirm');
        Route::post('/management/confirm-password', [ConfirmablePasswordController::class, 'store'])
            ->middleware('throttle:6,1')->name('management.password.confirm');

        Route::middleware([RequireManagementMfa::class, AuthorizePortalUser::class])->group(function (): void {
            Route::get('/management', [ManagementDashboardController::class, 'show'])->name('sites.index');
            Route::get('/management/backups', [BackupController::class, 'index'])->name('backups.index');
            Route::get('/management/setup', [PortalSetupController::class, 'show'])->name('management.setup');
            Route::post('/management/setup/finish', [PortalSetupController::class, 'finish'])->name('management.setup.finish');
            Route::get('/management/sites', [SiteController::class, 'index'])->name('sites.local');
            Route::get('/management/sites/create', [SiteController::class, 'create'])->name('sites.create');
            Route::get('/management/sites/{site}', [SiteController::class, 'show'])->name('sites.show');
            Route::post('/management/sites', [SiteController::class, 'store'])->name('sites.store');
            Route::post('/management/sites/{site}/lifecycle', [SiteController::class, 'lifecycle'])->name('sites.lifecycle');
            Route::middleware('password.confirm')->group(function (): void {
                Route::delete('/management/backups/{backup}', [BackupController::class, 'destroy'])->name('backups.destroy');
                Route::delete('/management/sites/{site}/backups/{backup}', [BackupController::class, 'destroyForSite'])->name('sites.backups.destroy');
                Route::post('/management/sites/{site}/backups/{backup}/restore', [SiteRecoveryController::class, 'restore'])->name('sites.backups.restore');
                Route::post('/management/sites/{site}/clone', [SiteRecoveryController::class, 'clone'])->name('sites.clone');
                Route::post('/management/sites/{site}/migrate', [SiteRecoveryController::class, 'migrate'])->name('sites.migrate');
                Route::post('/management/sites/{site}/recoveries/{recovery}/routing', [SiteRecoveryController::class, 'confirmRouting'])->name('sites.recoveries.routing');
                Route::post('/management/sites/{site}/recoveries/{recovery}/resume', [SiteRecoveryController::class, 'resume'])->name('sites.recoveries.resume');
                Route::post('/management/sites/{site}/recoveries/{recovery}/pause', [SiteRecoveryController::class, 'pause'])->name('sites.recoveries.pause');
                Route::post('/management/sites/{site}/recoveries/{recovery}/release', [SiteRecoveryController::class, 'release'])->name('sites.recoveries.release');
                Route::prefix('/management/sites/{site}/environments')->name('sites.environments.')->group(function (): void {
                    Route::post('/{environment}/backup', [SiteEnvironmentController::class, 'backup'])->name('backup');
                    Route::get('/sync/tables/{environment}', [SiteEnvironmentController::class, 'syncTables'])->name('sync.tables');
                    Route::post('/sync/{run}/reconcile', [SiteEnvironmentController::class, 'reconcileSync'])->name('sync.reconcile');
                    Route::post('/sync/{run}/release', [SiteEnvironmentController::class, 'releaseSync'])->name('sync.release');
                    Route::delete('/sync/history', [SiteEnvironmentController::class, 'clearSyncHistory'])->name('sync.history.clear');
                    Route::get('/{environment}/theme', [SiteEnvironmentController::class, 'editTheme'])->name('theme.edit');
                    Route::get('/{environment}/theme/status', [SiteEnvironmentController::class, 'themeEditorStatus'])->name('theme.status');
                    Route::post('/{environment}/theme/browser', [SiteEnvironmentController::class, 'openThemeBrowser'])->name('theme.browser');
                    Route::post('/{environment}/theme/desktop', [SiteEnvironmentController::class, 'connectThemeDesktop'])->name('theme.desktop');
                    Route::get('/{environment}/theme/connection/{kind}', [SiteEnvironmentController::class, 'themeConnectionFile'])->name('theme.connection');
                    Route::delete('/{environment}/theme', [SiteEnvironmentController::class, 'stopThemeEditor'])->name('theme.stop');
                    Route::get('/create', [SiteEnvironmentController::class, 'create'])->name('create');
                    Route::post('/sync/run', [SiteEnvironmentController::class, 'syncRun'])->name('sync.run');
                    Route::get('/{environment}/wordpress-administrators/create', [SiteEnvironmentController::class, 'createWordPressAdministrator'])->name('wordpress-administrators.create');
                    Route::post('/{environment}/wordpress-administrators', [SiteEnvironmentController::class, 'storeWordPressAdministrator'])->middleware('throttle:10,1')->name('wordpress-administrators.store');
                    Route::post('/{environment}/ssh/rotate', [SiteEnvironmentController::class, 'rotateSsh'])->name('ssh.rotate');
                    Route::post('/{environment}/information', [SiteEnvironmentController::class, 'information'])->name('information');
                    Route::post('/{environment}/recover', [SiteEnvironmentController::class, 'recover'])->name('recover');
                    Route::get('/', [SiteEnvironmentController::class, 'index'])->name('index');
                    Route::post('/', [SiteEnvironmentController::class, 'store'])->name('store');
                    Route::put('/sync', [SiteEnvironmentController::class, 'sync'])->name('sync');
                    Route::post('/{environment}/refresh', [SiteEnvironmentController::class, 'refresh'])->name('refresh');
                    Route::post('/{environment}/lifecycle', [SiteEnvironmentController::class, 'lifecycle'])->name('lifecycle');
                    Route::delete('/{environment}', [SiteEnvironmentController::class, 'destroy'])->name('destroy');
                    Route::post('/{environment}/routes/reconcile', [SiteEnvironmentController::class, 'reconcileRoute'])->name('routes.reconcile');
                    Route::delete('/{environment}/routes', [SiteEnvironmentController::class, 'removeRoute'])->name('routes.remove');
                    Route::put('/{environment}/address', [SiteEnvironmentController::class, 'changeAddress'])->name('address');
                    Route::post('/{environment}/address', [SiteEnvironmentController::class, 'prepareAddress'])->name('address.prepare');
                    Route::post('/{environment}/address/reconcile', [SiteEnvironmentController::class, 'reconcileAddress'])->name('address.reconcile');
                });
                Route::get('/management/settings/integrations', [IntegrationController::class, 'index'])->name('settings.integrations');
                Route::get('/management/settings/integrations/cloudflare', [IntegrationController::class, 'cloudflare'])->name('settings.integrations.cloudflare');
                Route::prefix('/management/integrations')->name('integrations.')->group(function (): void {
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
                    Route::post('/cloudflare/tunnels', [CloudflareRoutingController::class, 'store'])->name('cloudflare.tunnels.store');
                    Route::post('/cloudflare/tunnels/{deployment}/connector', [CloudflareRoutingController::class, 'start'])->name('cloudflare.tunnels.connector');
                    Route::post('/cloudflare/tunnels/{deployment}/stop', [CloudflareRoutingController::class, 'stop'])->name('cloudflare.tunnels.stop');
                    Route::post('/cloudflare/tunnels/{deployment}/recover', [CloudflareRoutingController::class, 'recover'])->name('cloudflare.tunnels.recover');
                    Route::post('/cloudflare/tunnels/{deployment}/recover-connector', [CloudflareRoutingController::class, 'recoverConnector'])->name('cloudflare.tunnels.recover-connector');
                    Route::post('/cloudflare/tunnels/{deployment}/recover-deletion', [CloudflareRoutingController::class, 'recoverDeletion'])->name('cloudflare.tunnels.recover-deletion');
                    Route::delete('/cloudflare/tunnels/{deployment}', [CloudflareRoutingController::class, 'destroy'])->name('cloudflare.tunnels.destroy');
                    Route::post('/cloudflare/tunnels/{deployment}/routes', [CloudflareRoutingController::class, 'route'])->name('cloudflare.routes.store');
                    Route::post('/cloudflare/routes/{route}/retry', [CloudflareRoutingController::class, 'retry'])->name('cloudflare.routes.retry');
                    Route::delete('/cloudflare/routes/{route}', [CloudflareRoutingController::class, 'remove'])->name('cloudflare.routes.destroy');
                });
                Route::get('/management/portal-users', [PortalUserController::class, 'index'])->name('management.portal-users.index');
                Route::get('/management/portal-users/create', [PortalUserController::class, 'create'])->name('management.portal-users.create');
                Route::post('/management/portal-users', [PortalUserController::class, 'store'])
                    ->middleware('throttle:10,1')->name('management.portal-users.store');
                Route::get('/management/portal-users/{user}/edit', [PortalUserController::class, 'edit'])->name('management.portal-users.edit');
                Route::get('/management/portal-users/{user}/delete', [PortalUserController::class, 'confirmDelete'])->name('management.portal-users.delete');
                Route::delete('/management/portal-users/{user}', [PortalUserController::class, 'destroy'])->name('management.portal-users.destroy');
                Route::put('/management/portal-users/{user}', [PortalUserController::class, 'update'])->name('management.portal-users.update');
                Route::post('/management/portal-users/{user}/organizations', [PortalUserController::class, 'assign'])->name('management.portal-users.assign');
                Route::delete('/management/portal-users/{user}/organizations/{assignment}', [PortalUserController::class, 'unassign'])->name('management.portal-users.unassign');
                Route::middleware(RequireUsersEnabled::class)->group(function (): void {
                    Route::get('/management/users', [UserManagementController::class, 'index'])->name('management.users.index');
                    Route::get('/management/users/create', [UserManagementController::class, 'create'])->name('management.users.create');
                    Route::post('/management/users', [UserManagementController::class, 'store'])
                        ->middleware('throttle:10,1')->name('management.users.store');
                    Route::delete('/management/users/{user}', [UserManagementController::class, 'destroy'])->name('management.users.destroy');
                });
                Route::get('/management/cloudflare', [CloudflareStatusController::class, 'show'])->name('settings.cloudflare');
                Route::post('/management/cloudflare/check', [CloudflareStatusController::class, 'check'])
                    ->middleware('throttle:10,1')->name('settings.cloudflare.check');
                Route::middleware(RequireOrganizationsEnabled::class)->group(function (): void {
                    Route::delete('/management/organizations/{organization}/sites/{site}/backups/{backup}', [BackupController::class, 'destroyForSite'])->name('organizations.sites.backups.destroy');
                    Route::post('/management/organizations/{organization}/sites/{site}/backups/{backup}/restore', [SiteRecoveryController::class, 'restore'])->name('organizations.sites.backups.restore');
                    Route::post('/management/organizations/{organization}/sites/{site}/clone', [SiteRecoveryController::class, 'clone'])->name('organizations.sites.clone');
                    Route::post('/management/organizations/{organization}/sites/{site}/migrate', [SiteRecoveryController::class, 'migrate'])->name('organizations.sites.migrate');
                    Route::post('/management/organizations/{organization}/sites/{site}/recoveries/{recovery}/routing', [SiteRecoveryController::class, 'confirmRouting'])->name('organizations.sites.recoveries.routing');
                    Route::post('/management/organizations/{organization}/sites/{site}/recoveries/{recovery}/resume', [SiteRecoveryController::class, 'resume'])->name('organizations.sites.recoveries.resume');
                    Route::post('/management/organizations/{organization}/sites/{site}/recoveries/{recovery}/pause', [SiteRecoveryController::class, 'pause'])->name('organizations.sites.recoveries.pause');
                    Route::post('/management/organizations/{organization}/sites/{site}/recoveries/{recovery}/release', [SiteRecoveryController::class, 'release'])->name('organizations.sites.recoveries.release');
                    Route::prefix('/management/organizations/{organization}/sites/{site}/environments')->name('organizations.sites.environments.')->group(function (): void {
                        Route::post('/{environment}/backup', [SiteEnvironmentController::class, 'backup'])->name('backup');
                        Route::get('/sync/tables/{environment}', [SiteEnvironmentController::class, 'syncTables'])->name('sync.tables');
                        Route::post('/sync/{run}/reconcile', [SiteEnvironmentController::class, 'reconcileSync'])->name('sync.reconcile');
                        Route::post('/sync/{run}/release', [SiteEnvironmentController::class, 'releaseSync'])->name('sync.release');
                        Route::delete('/sync/history', [SiteEnvironmentController::class, 'clearSyncHistory'])->name('sync.history.clear');
                        Route::get('/{environment}/theme', [SiteEnvironmentController::class, 'editTheme'])->name('theme.edit');
                        Route::get('/{environment}/theme/status', [SiteEnvironmentController::class, 'themeEditorStatus'])->name('theme.status');
                        Route::post('/{environment}/theme/browser', [SiteEnvironmentController::class, 'openThemeBrowser'])->name('theme.browser');
                        Route::post('/{environment}/theme/desktop', [SiteEnvironmentController::class, 'connectThemeDesktop'])->name('theme.desktop');
                        Route::get('/{environment}/theme/connection/{kind}', [SiteEnvironmentController::class, 'themeConnectionFile'])->name('theme.connection');
                        Route::delete('/{environment}/theme', [SiteEnvironmentController::class, 'stopThemeEditor'])->name('theme.stop');
                        Route::get('/create', [SiteEnvironmentController::class, 'create'])->name('create');
                        Route::post('/sync/run', [SiteEnvironmentController::class, 'syncRun'])->name('sync.run');
                        Route::get('/{environment}/wordpress-administrators/create', [SiteEnvironmentController::class, 'createWordPressAdministrator'])->name('wordpress-administrators.create');
                        Route::post('/{environment}/wordpress-administrators', [SiteEnvironmentController::class, 'storeWordPressAdministrator'])->middleware('throttle:10,1')->name('wordpress-administrators.store');
                        Route::post('/{environment}/ssh/rotate', [SiteEnvironmentController::class, 'rotateSsh'])->name('ssh.rotate');
                        Route::post('/{environment}/information', [SiteEnvironmentController::class, 'information'])->name('information');
                        Route::post('/{environment}/recover', [SiteEnvironmentController::class, 'recover'])->name('recover');
                        Route::get('/', [SiteEnvironmentController::class, 'index'])->name('index');
                        Route::post('/', [SiteEnvironmentController::class, 'store'])->name('store');
                        Route::put('/sync', [SiteEnvironmentController::class, 'sync'])->name('sync');
                        Route::post('/{environment}/refresh', [SiteEnvironmentController::class, 'refresh'])->name('refresh');
                        Route::post('/{environment}/lifecycle', [SiteEnvironmentController::class, 'lifecycle'])->name('lifecycle');
                        Route::delete('/{environment}', [SiteEnvironmentController::class, 'destroy'])->name('destroy');
                        Route::post('/{environment}/routes/reconcile', [SiteEnvironmentController::class, 'reconcileRoute'])->name('routes.reconcile');
                        Route::delete('/{environment}/routes', [SiteEnvironmentController::class, 'removeRoute'])->name('routes.remove');
                        Route::put('/{environment}/address', [SiteEnvironmentController::class, 'changeAddress'])->name('address');
                        Route::post('/{environment}/address', [SiteEnvironmentController::class, 'prepareAddress'])->name('address.prepare');
                        Route::post('/{environment}/address/reconcile', [SiteEnvironmentController::class, 'reconcileAddress'])->name('address.reconcile');
                    });
                    Route::get('/management/organizations/create', [OrganizationDirectoryController::class, 'create'])->name('organizations.create');
                    Route::get('/management/organizations/{organization}', [OrganizationManagementController::class, 'show'])->name('organizations.show');
                    Route::get('/management/organizations/{organization}/people', [OrganizationManagementController::class, 'show'])->name('organizations.people');
                    Route::get('/management/organizations/{organization}/people/add', [OrganizationManagementController::class, 'show'])->name('organizations.people.add');
                    Route::get('/management/organizations/{organization}/settings', [OrganizationManagementController::class, 'show'])->name('organizations.settings');
                    Route::get('/management/organizations/{organization}/workers', [OrganizationManagementController::class, 'show'])->name('organizations.workers');
                    Route::get('/management/organizations/{organization}/domains', [UserDomainController::class, 'index'])->name('organizations.domains');
                    Route::post('/management/organizations/{organization}/domains', [UserDomainController::class, 'store'])->name('organizations.domains.store');
                    Route::post('/management/organizations/{organization}/domains/{domain}/verify', [UserDomainController::class, 'verify'])->middleware('throttle:10,1')->name('organizations.domains.verify');
                    Route::post('/management/organizations/{organization}/domains/{domain}/prepare', [UserDomainController::class, 'prepareCloudflare'])->middleware('throttle:10,1')->name('organizations.domains.prepare');
                    Route::post('/management/organizations/{organization}/domains/{domain}/validation', [UserDomainController::class, 'checkCloudflare'])->middleware('throttle:10,1')->name('organizations.domains.validation');
                    Route::get('/management/organizations/{organization}/sites/create', [UserSiteController::class, 'create'])->name('organizations.sites.create');
                    Route::post('/management/organizations/{organization}/sites/workers/{worker}/domains/check', [UserSiteController::class, 'checkDomainWorker'])->middleware('throttle:10,1')->name('organizations.sites.workers.check');
                    Route::post('/management/organizations/{organization}/sites', [UserSiteController::class, 'store'])->name('organizations.sites.store');
                    Route::post('/management/organizations/{organization}/sites/{site}/refresh', [UserSiteController::class, 'refresh'])->name('organizations.sites.refresh');
                    Route::post('/management/organizations/{organization}/sites/{site}/lifecycle', [UserSiteController::class, 'lifecycle'])->name('organizations.sites.lifecycle');
                    Route::delete('/management/organizations/{organization}/sites/{site}', [UserSiteController::class, 'destroy'])->name('organizations.sites.destroy');
                    Route::get('/management/organizations/{organization}/sites/{site}', [OrganizationManagementController::class, 'showSite'])->name('organizations.sites.show');
                    Route::put('/management/organizations/{organization}/details', [OrganizationManagementController::class, 'updateDetails'])->name('organizations.details.update');
                    Route::put('/management/organizations/{organization}/limits', [OrganizationManagementController::class, 'updateLimits'])->name('organizations.limits.update');
                    Route::post('/management/organizations/{organization}/onboarding/{onboarding}/review', [OrganizationManagementController::class, 'reviewOnboarding'])->name('organizations.onboarding.review');
                    Route::delete('/management/organizations/{organization}/domains/{domain}', [OrganizationManagementController::class, 'removeDomain'])->name('organizations.domains.destroy');
                    Route::post('/management/organizations/{organization}/sites/{site}/release-reservation', [UserSiteReservationController::class, 'destroy'])
                        ->name('organizations.sites.release-reservation');
                    Route::post('/management/organizations/{organization}/sites/{site}/release-action', [UserSiteReservationController::class, 'releaseAction'])
                        ->name('organizations.sites.release-action');
                    Route::post('/management/organizations/{organization}/workers', [OrganizationWorkerController::class, 'store'])->name('organizations.workers.store');
                    Route::delete('/management/organizations/{organization}/workers/{worker}', [OrganizationWorkerController::class, 'destroy'])->name('organizations.workers.destroy');
                    Route::delete('/management/organizations/{organization}', [OrganizationManagementController::class, 'destroy'])->name('organizations.destroy');
                    Route::post('/management/organizations/{organization}/domains/{domain}/cloudflare', [CloudflareHostnameController::class, 'store'])
                        ->middleware('throttle:10,1')->name('organizations.domains.cloudflare.store');
                    Route::post('/management/organizations/{organization}/domains/{domain}/cloudflare/check', [CloudflareHostnameController::class, 'check'])
                        ->middleware('throttle:10,1')->name('organizations.domains.cloudflare.check');
                    Route::delete('/management/organizations/{organization}/domains/{domain}/cloudflare', [CloudflareHostnameController::class, 'destroy'])
                        ->middleware('throttle:10,1')->name('organizations.domains.cloudflare.destroy');
                    Route::post('/management/organizations/{organization}/domains/{domain}/cloudflare/release', [CloudflareHostnameController::class, 'release'])
                        ->name('organizations.domains.cloudflare.release');
                    Route::middleware(RequireUsersEnabled::class)->group(function (): void {
                        Route::put('/management/organizations/{organization}', [OrganizationManagementController::class, 'update'])->name('organizations.update');
                        Route::post('/management/organizations/{organization}/members', [OrganizationManagementController::class, 'createUser'])
                            ->middleware('throttle:10,1')->name('organizations.members.create');
                        Route::post('/management/organizations/{organization}/existing-members', [OrganizationManagementController::class, 'addExistingUser'])
                            ->middleware('throttle:10,1')->name('organizations.members.attach');
                        Route::post('/management/organizations/{organization}/invitations', [OrganizationManagementController::class, 'invite'])
                            ->middleware('throttle:10,1')->name('organizations.invitations.send');
                        Route::delete('/management/organizations/{organization}/invitations/{invitation}', [OrganizationManagementController::class, 'revoke'])
                            ->name('organizations.invitations.revoke');
                        Route::put('/management/organizations/{organization}/members/{user}', [OrganizationManagementController::class, 'member'])
                            ->name('organizations.members.update');
                    });
                });
                Route::get('/management/sites/{site}/delete', [SiteController::class, 'confirmDelete'])->name('sites.delete');
                Route::delete('/management/sites/{site}', [SiteController::class, 'destroy'])->name('sites.destroy');
                Route::post('/management/sites/{site}/release-reservation', [SiteController::class, 'releaseReservation'])->name('sites.release-reservation');
            });
            Route::get('/management/settings', [PortalSettingsController::class, 'edit'])->name('settings.edit');
            Route::get('/management/settings/features', [PortalSettingsController::class, 'features'])->name('settings.features');
            Route::put('/management/settings', [PortalSettingsController::class, 'update'])->name('settings.update');
            Route::put('/management/settings/features', [PortalSettingsController::class, 'updateFeatures'])->name('settings.features.update');
            Route::get('/management/organizations', [OrganizationDirectoryController::class, 'index'])
                ->middleware(RequireOrganizationsEnabled::class)->name('organizations.index');

            Route::middleware('password.confirm')->group(function (): void {
                Route::get('/management/workers', [WorkerConnectionController::class, 'index'])->name('workers.index');
                Route::get('/management/workers/bundle', [WorkerBundleController::class, 'create'])
                    ->middleware(NoWorkerBundleCache::class)->name('workers.bundle.create');
                Route::post('/management/workers/bundle', [WorkerBundleController::class, 'store'])
                    ->middleware(['throttle:2,1', NoWorkerBundleCache::class])->name('workers.bundle.store');
                Route::get('/management/workers/bundle/{build}', [WorkerBundleController::class, 'show'])
                    ->middleware(NoWorkerBundleCache::class)->name('workers.bundle.show');
                Route::post('/management/workers/bundle/{build}/download', [WorkerBundleController::class, 'download'])
                    ->middleware(NoWorkerBundleCache::class)->name('workers.bundle.download');
                Route::get('/management/workers/create', [WorkerConnectionController::class, 'create'])->name('workers.create');
                Route::post('/management/workers', [WorkerConnectionController::class, 'store'])->name('workers.store');
                Route::get('/management/workers/{worker}/edit', [WorkerConnectionController::class, 'edit'])->name('workers.edit');
                Route::get('/management/workers/{worker}', [WorkerConnectionController::class, 'show'])->name('workers.show');
                Route::post('/management/workers/{worker}/updates', [WorkerConnectionController::class, 'remoteUpdate'])
                    ->middleware('throttle:3,1')->name('workers.updates.store');
                Route::put('/management/workers/{worker}', [WorkerConnectionController::class, 'update'])->name('workers.update');
                Route::post('/management/workers/{worker}/check', [WorkerConnectionController::class, 'check'])
                    ->middleware('throttle:10,1')->name('workers.check');
                Route::delete('/management/workers/{worker}', [WorkerConnectionController::class, 'destroy'])->name('workers.destroy');
                Route::post('/management/workers/{worker}/cloudflare-tunnel', [CloudflareTunnelController::class, 'store'])
                    ->middleware('throttle:10,1')->name('workers.cloudflare.store');
                Route::post('/management/workers/{worker}/cloudflare-tunnel/check', [CloudflareTunnelController::class, 'check'])
                    ->middleware('throttle:10,1')->name('workers.cloudflare.check');
                Route::delete('/management/workers/{worker}/cloudflare-tunnel', [CloudflareTunnelController::class, 'destroy'])
                    ->middleware('throttle:10,1')->name('workers.cloudflare.destroy');
                Route::post('/management/workers/{worker}/cloudflare-tunnel/release', [CloudflareTunnelController::class, 'release'])
                    ->name('workers.cloudflare.release');
                Route::get('/management/security', [ManagementSecurityController::class, 'show'])->name('management.security');
                Route::put('/management/security/profile', [ManagementSecurityController::class, 'updateProfile'])
                    ->middleware('throttle:6,1')->name('management.security.profile');
                Route::put('/management/security/password', [ManagementSecurityController::class, 'updatePassword'])
                    ->middleware('throttle:6,1')->name('management.security.password');
                Route::post('/management/security/two-factor', [ManagementSecurityController::class, 'enable'])->name('management.security.enable');
                Route::post('/management/security/two-factor/confirm', [ManagementSecurityController::class, 'confirm'])
                    ->middleware('throttle:6,1')->name('management.security.confirm');
                Route::delete('/management/security/two-factor', [ManagementSecurityController::class, 'disable'])->name('management.security.disable');
            });
        });
    });
});
