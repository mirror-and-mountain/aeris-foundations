<?php

use Illuminate\Support\Facades\Route;
use MM\Aeris\Analytics\Controllers\AnalyticsController;
use MM\Aeris\Backups\Controllers\BackupController;
use MM\Aeris\CustomerPortal\Controllers\CustomerAccountController;
use MM\Aeris\CustomerPortal\Controllers\CustomerAlertController;
use MM\Aeris\CustomerPortal\Controllers\CustomerAuthController;
use MM\Aeris\CustomerPortal\Controllers\CustomerBillingController;
use MM\Aeris\CustomerPortal\Controllers\CustomerCheckoutController;
use MM\Aeris\CustomerPortal\Controllers\CustomerDomainController;
use MM\Aeris\CustomerPortal\Controllers\CustomerEnvironmentDomainController;
use MM\Aeris\CustomerPortal\Controllers\CustomerInvitationController;
use MM\Aeris\CustomerPortal\Controllers\CustomerMfaChallengeController;
use MM\Aeris\CustomerPortal\Controllers\CustomerMfaController;
use MM\Aeris\CustomerPortal\Controllers\CustomerMfaPolicyController;
use MM\Aeris\CustomerPortal\Controllers\CustomerOfferController;
use MM\Aeris\CustomerPortal\Controllers\CustomerOrganizationController;
use MM\Aeris\CustomerPortal\Controllers\PlanChangeController;
use MM\Aeris\CustomerPortal\Middleware\CustomerAuthenticated;
use MM\Aeris\CustomerPortal\Middleware\CustomerPortalEnabled;
use MM\Aeris\Sites\Controllers\SiteEnvironmentController;
use MM\Aeris\Sites\Controllers\SiteRecoveryController;

foreach (['customer' => 'customer.legacy.', 'c' => 'customer.'] as $prefix => $name) {
    Route::middleware(CustomerPortalEnabled::class)->prefix($prefix)->name($name)->group(function (): void {
        Route::get('/login', [CustomerAuthController::class, 'login'])->name('login');
        Route::post('/login', [CustomerAuthController::class, 'authenticate'])->middleware('throttle:6,1')->name('authenticate');
        Route::post('/logout', [CustomerAuthController::class, 'logout'])->name('logout');
        Route::get('/register', [CustomerAuthController::class, 'register'])->name('register');
        Route::post('/register', [CustomerAuthController::class, 'store'])->middleware('throttle:6,1')->name('register.store');
        Route::get('/forgot-password', [CustomerAuthController::class, 'forgot'])->name('password.request');
        Route::post('/forgot-password', [CustomerAuthController::class, 'sendReset'])->middleware('throttle:6,1')->name('password.email');
        Route::get('/reset-password/{token}', [CustomerAuthController::class, 'resetForm'])->name('password.reset');
        Route::post('/reset-password', [CustomerAuthController::class, 'reset'])->middleware('throttle:6,1')->name('password.update');
        Route::get('/verify-email', [CustomerAuthController::class, 'verificationNotice'])->name('verification.notice');
        Route::post('/verify-email', [CustomerAuthController::class, 'resendVerification'])->middleware('throttle:6,1')->name('verification.send');
        Route::get('/verify-email/{user}/{hash}', [CustomerAuthController::class, 'verify'])->middleware(['signed', 'throttle:6,1'])->name('verification.verify');
        Route::get('/invitations/{token}', [CustomerInvitationController::class, 'show'])->middleware('throttle:20,1')->name('invitations.show');
        Route::post('/invitations/{token}', [CustomerInvitationController::class, 'accept'])->middleware('throttle:6,1')->name('invitations.accept');
        Route::get('/two-factor-challenge', [CustomerMfaChallengeController::class, 'show'])->name('mfa.challenge');
        Route::get('/two-factor-challenge/recovery', [CustomerMfaChallengeController::class, 'recovery'])->name('mfa.recovery-challenge');
        Route::post('/two-factor-challenge', [CustomerMfaChallengeController::class, 'verify'])->middleware('throttle:6,1')->name('mfa.verify');

        Route::middleware(CustomerAuthenticated::class)->group(function (): void {
            Route::get('/', [CustomerOrganizationController::class, 'index'])->name('organizations.index');
            Route::get('/account', [CustomerAccountController::class, 'show'])->name('account.show');
            Route::get('/invoices', [CustomerBillingController::class, 'index'])->name('invoices.index');
            Route::get('/security/two-factor', [CustomerMfaController::class, 'show'])->name('mfa.show');
            Route::post('/security/two-factor/unlock', [CustomerMfaController::class, 'unlock'])->middleware('throttle:6,1')->name('mfa.unlock');
            Route::post('/security/two-factor', [CustomerMfaController::class, 'enable'])->name('mfa.enable');
            Route::post('/security/two-factor/confirm', [CustomerMfaController::class, 'confirm'])->middleware('throttle:6,1')->name('mfa.confirm');
            Route::delete('/security/two-factor', [CustomerMfaController::class, 'disable'])->name('mfa.disable');
            Route::post('/security/two-factor/recovery', [CustomerMfaController::class, 'regenerate'])->name('mfa.recovery');
            Route::put('/account', [CustomerAccountController::class, 'update'])->name('account.update');
            Route::put('/account/password', [CustomerAccountController::class, 'password'])->middleware('throttle:6,1')->name('account.password');
            Route::get('/organizations/create', [CustomerOrganizationController::class, 'create'])->name('organizations.create');
            Route::post('/organizations', [CustomerOrganizationController::class, 'store'])->middleware('throttle:10,1')->name('organizations.store');
            Route::get('/organizations/{organization}', [CustomerOrganizationController::class, 'show'])->name('organizations.show');
            Route::get('/organizations/{organization}/orders', [CustomerOrganizationController::class, 'show'])->name('organizations.orders');
            Route::get('/organizations/{organization}/orders/create', [CustomerCheckoutController::class, 'create'])->name('checkout.create');
            Route::get('/organizations/{organization}/offers/{offer}', [CustomerOfferController::class, 'show'])->whereNumber('offer')->name('offers.show');
            Route::post('/organizations/{organization}/offers/{offer}/accept', [CustomerOfferController::class, 'accept'])->whereNumber('offer')->middleware('throttle:5,1')->name('offers.accept');
            Route::get('/organizations/{organization}/users', [CustomerOrganizationController::class, 'show'])->name('organizations.users');
            Route::get('/organizations/{organization}/members/{membership}', [CustomerOrganizationController::class, 'showMember'])
                ->whereNumber('membership')->name('members.show');
            Route::get('/organizations/{organization}/settings', [CustomerOrganizationController::class, 'show'])->name('organizations.settings');
            Route::put('/organizations/{organization}/ssh', [CustomerOrganizationController::class, 'updateCustomerSsh'])->name('organizations.ssh.update');
            Route::put('/organizations/{organization}/vscode', [CustomerOrganizationController::class, 'updateCustomerVscode'])->name('organizations.vscode.update');
            Route::patch('/organizations/{organization}/mfa', [CustomerMfaPolicyController::class, 'update'])->name('organizations.mfa.update');
            Route::get('/organizations/{organization}/alerts', [CustomerAlertController::class, 'show'])->name('alerts.show');
            Route::put('/organizations/{organization}/alerts', [CustomerAlertController::class, 'update'])->name('alerts.update');
            Route::get('/organizations/{organization}/billing', [CustomerBillingController::class, 'show'])->name('billing.show');
            Route::put('/organizations/{organization}/billing/contact', [CustomerOrganizationController::class, 'updateBillingContact'])
                ->middleware('throttle:10,1')->name('billing.contact.update');
            Route::get('/organizations/{organization}/domains', [CustomerDomainController::class, 'index'])->name('domains.index');
            Route::post('/organizations/{organization}/domains', [CustomerDomainController::class, 'store'])->middleware('throttle:10,1')->name('domains.store');
            Route::post('/organizations/{organization}/domains/{domain}/verify', [CustomerDomainController::class, 'verify'])->middleware('throttle:10,1')->name('domains.verify');
            Route::delete('/organizations/{organization}/domains/{domain}', [CustomerDomainController::class, 'destroy'])->middleware('throttle:10,1')->name('domains.destroy');
            Route::post('/organizations/{organization}/billing/portal', [CustomerBillingController::class, 'portal'])->middleware('throttle:10,1')->name('billing.portal');
            Route::post('/organizations/{organization}/billing/{siteRequest}/cancel', [CustomerBillingController::class, 'cancel'])
                ->middleware('throttle:10,1')->name('billing.cancel');
            Route::get('/organizations/{organization}/billing/{siteRequest}/plan', [PlanChangeController::class, 'customerShow'])
                ->whereNumber('siteRequest')->name('billing.plan');
            Route::post('/organizations/{organization}/billing/{siteRequest}/plan', [PlanChangeController::class, 'customerStore'])
                ->whereNumber('siteRequest')->middleware('throttle:10,1')->name('billing.plan.store');
            Route::post('/organizations/{organization}/invitations', [CustomerInvitationController::class, 'store'])->middleware('throttle:10,1')->name('invitations.store');
            Route::patch('/organizations/{organization}/members/{membership}', [CustomerOrganizationController::class, 'updateMember'])->name('members.update');
            Route::delete('/organizations/{organization}/members/{membership}', [CustomerOrganizationController::class, 'removeMember'])->name('members.destroy');
            Route::get('/organizations/{organization}/sites/{site}', [CustomerOrganizationController::class, 'site'])->name('sites.show');
            Route::put('/organizations/{organization}/sites/{site}/alerts', [CustomerAlertController::class, 'updateSite'])->name('sites.alerts.update');
            Route::get('/organizations/{organization}/sites/{site}/environments/create', [SiteEnvironmentController::class, 'create'])->name('sites.environments.create');
            Route::get('/organizations/{organization}/sites/{site}/environments/create/capacity', [SiteEnvironmentController::class, 'creationCapacity'])
                ->middleware('throttle:30,1')->name('sites.environments.create.capacity');
            Route::post('/organizations/{organization}/sites/{site}/environments', [SiteEnvironmentController::class, 'store'])
                ->middleware('throttle:10,1')->name('sites.environments.store');
            Route::prefix('/organizations/{organization}/sites/{site}/environments/{environment}/domain')->name('environment-domain.')->group(function (): void {
                Route::get('/', [CustomerEnvironmentDomainController::class, 'show'])->name('show');
                Route::post('/prepare', [SiteEnvironmentController::class, 'prepareAddress'])->middleware('throttle:10,1')->name('prepare');
                Route::put('/', [SiteEnvironmentController::class, 'changeAddress'])->middleware('throttle:10,1')->name('update');
                Route::post('/reconcile', [SiteEnvironmentController::class, 'reconcileAddress'])->middleware('throttle:10,1')->name('reconcile');
                Route::delete('/{domain}', [CustomerEnvironmentDomainController::class, 'destroy'])->middleware('throttle:10,1')->name('destroy');
            });
            Route::post('/organizations/{organization}/sites/{site}/environments/{environment}/check', [CustomerOrganizationController::class, 'checkEnvironment'])->middleware('throttle:10,1')->name('sites.environments.check');
            Route::post('/organizations/{organization}/sites/{site}/environments/{environment}/retry', [SiteEnvironmentController::class, 'retryIssue'])->middleware('throttle:10,1')->name('sites.environments.retry');
            Route::delete('/organizations/{organization}/sites/{site}/backups/{backup}', [BackupController::class, 'destroyForSite'])->middleware('throttle:10,1')->name('sites.backups.destroy');
            Route::post('/organizations/{organization}/sites/{site}/backups/{backup}/restore', [SiteRecoveryController::class, 'restore'])->middleware('throttle:10,1')->name('sites.backups.restore');
            Route::post('/organizations/{organization}/sites/{site}/clone', [SiteRecoveryController::class, 'clone'])->middleware('throttle:10,1')->name('sites.clone');
            Route::prefix('/organizations/{organization}/sites/{site}/environments')->name('sites.environments.')->group(function (): void {
                Route::post('/{environment}/analytics', [AnalyticsController::class, 'customer'])->whereNumber('environment')->middleware('throttle:10,1')->name('analytics');
                Route::post('/{environment}/lifecycle', [SiteEnvironmentController::class, 'lifecycle'])->middleware('throttle:30,1')->name('lifecycle');
                Route::post('/{environment}/refresh', [SiteEnvironmentController::class, 'refresh'])->middleware('throttle:30,1')->name('refresh');
                Route::post('/{environment}/information', [SiteEnvironmentController::class, 'information'])->middleware('throttle:10,1')->name('information');
                Route::post('/{environment}/backup', [SiteEnvironmentController::class, 'backup'])->middleware('throttle:10,1')->name('backup');
                Route::post('/sync/run', [SiteEnvironmentController::class, 'syncRun'])->middleware('throttle:10,1')->name('sync.run');
                Route::get('/sync/tables/{environment}', [SiteEnvironmentController::class, 'syncTables'])->middleware('throttle:30,1')->name('sync.tables');
                Route::post('/sync/{run}/reconcile', [SiteEnvironmentController::class, 'reconcileSync'])->middleware('throttle:10,1')->name('sync.reconcile');
                Route::delete('/sync/history', [SiteEnvironmentController::class, 'clearSyncHistory'])->middleware('throttle:10,1')->name('sync.history.clear');
                Route::get('/{environment}/theme', [SiteEnvironmentController::class, 'editTheme'])->name('theme.edit');
                Route::get('/{environment}/theme/status', [SiteEnvironmentController::class, 'themeEditorStatus'])->middleware('throttle:60,1')->name('theme.status');
                Route::post('/{environment}/theme/browser', [SiteEnvironmentController::class, 'openThemeBrowser'])->middleware('throttle:10,1')->name('theme.browser');
                Route::delete('/{environment}/theme', [SiteEnvironmentController::class, 'stopThemeEditor'])->middleware('throttle:10,1')->name('theme.stop');
                Route::get('/{environment}/ssh', [SiteEnvironmentController::class, 'showSSH'])->name('ssh.show');
                Route::get('/{environment}/ssh/status', [SiteEnvironmentController::class, 'sshStatus'])->middleware('throttle:60,1')->name('ssh.status');
                Route::put('/{environment}/ssh', [SiteEnvironmentController::class, 'updateSSH'])->middleware('throttle:10,1')->name('ssh.update');
                Route::delete('/{environment}/ssh', [SiteEnvironmentController::class, 'disableSSH'])->middleware('throttle:10,1')->name('ssh.disable');
                Route::get('/{environment}/ssh/connection/{kind}', [SiteEnvironmentController::class, 'sshConnectionFile'])->middleware('throttle:30,1')->name('ssh.connection');
                Route::get('/{environment}/wordpress-administrators/create', [SiteEnvironmentController::class, 'createWordPressAdministrator'])->name('wordpress-administrators.create');
                Route::post('/{environment}/wordpress-administrators', [SiteEnvironmentController::class, 'storeWordPressAdministrator'])->middleware('throttle:10,1')->name('wordpress-administrators.store');
            });
            Route::post('/organizations/{organization}/checkout', [CustomerCheckoutController::class, 'store'])->middleware('throttle:5,1')->name('checkout.store');
            Route::get('/organizations/{organization}/checkout/{purchase}', [CustomerCheckoutController::class, 'show'])->name('checkout.show');
            Route::get('/organizations/{organization}/checkout/{purchase}/retry', [CustomerCheckoutController::class, 'retry'])->name('checkout.retry');
            Route::get('/organizations/{organization}/checkout/{purchase}/setup', [CustomerCheckoutController::class, 'setup'])->name('checkout.setup');
            Route::post('/organizations/{organization}/checkout/{purchase}/setup', [CustomerCheckoutController::class, 'completeSetup'])->middleware('throttle:5,1,customer-setup')->name('checkout.setup.store');
            Route::post('/organizations/{organization}/checkout/{purchase}/cancel', [CustomerCheckoutController::class, 'cancel'])->middleware('throttle:10,1')->name('checkout.cancel');
        });
    });
}
