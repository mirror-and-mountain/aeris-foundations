<?php

use Illuminate\Support\Facades\Route;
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
use MM\Aeris\CustomerPortal\Controllers\CustomerOrganizationController;
use MM\Aeris\CustomerPortal\Controllers\CustomerRequestController;
use MM\Aeris\CustomerPortal\Controllers\CustomerSshController;
use MM\Aeris\CustomerPortal\Middleware\CustomerAuthenticated;
use MM\Aeris\CustomerPortal\Middleware\CustomerPortalEnabled;
use MM\Aeris\Sites\Controllers\SiteEnvironmentController;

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
        Route::post('/two-factor-challenge', [CustomerMfaChallengeController::class, 'verify'])->middleware('throttle:6,1')->name('mfa.verify');

        Route::middleware(CustomerAuthenticated::class)->group(function (): void {
            Route::get('/', [CustomerOrganizationController::class, 'index'])->name('organizations.index');
            Route::get('/account', [CustomerAccountController::class, 'show'])->name('account.show');
            Route::get('/requests', [CustomerRequestController::class, 'index'])->name('requests.index');
            Route::get('/invoices', [CustomerBillingController::class, 'index'])->name('invoices.index');
            Route::get('/security/two-factor', [CustomerMfaController::class, 'show'])->name('mfa.show');
            Route::post('/security/two-factor/unlock', [CustomerMfaController::class, 'unlock'])->middleware('throttle:6,1')->name('mfa.unlock');
            Route::post('/security/two-factor', [CustomerMfaController::class, 'enable'])->name('mfa.enable');
            Route::post('/security/two-factor/confirm', [CustomerMfaController::class, 'confirm'])->middleware('throttle:6,1')->name('mfa.confirm');
            Route::delete('/security/two-factor', [CustomerMfaController::class, 'disable'])->name('mfa.disable');
            Route::post('/security/two-factor/recovery', [CustomerMfaController::class, 'regenerate'])->name('mfa.recovery');
            Route::put('/account', [CustomerAccountController::class, 'update'])->name('account.update');
            Route::put('/account/password', [CustomerAccountController::class, 'password'])->middleware('throttle:6,1')->name('account.password');
            Route::post('/organizations', [CustomerOrganizationController::class, 'store'])->middleware('throttle:10,1')->name('organizations.store');
            Route::get('/organizations/{organization}', [CustomerOrganizationController::class, 'show'])->name('organizations.show');
            Route::get('/organizations/{organization}/requests', [CustomerOrganizationController::class, 'show'])->name('organizations.requests');
            Route::get('/organizations/{organization}/requests/create', [CustomerRequestController::class, 'create'])->name('requests.create');
            Route::get('/organizations/{organization}/orders', [CustomerOrganizationController::class, 'show'])->name('organizations.orders');
            Route::get('/organizations/{organization}/orders/create', [CustomerCheckoutController::class, 'create'])->name('checkout.create');
            Route::get('/organizations/{organization}/users', [CustomerOrganizationController::class, 'show'])->name('organizations.users');
            Route::get('/organizations/{organization}/settings', [CustomerOrganizationController::class, 'show'])->name('organizations.settings');
            Route::put('/organizations/{organization}/ssh', [CustomerOrganizationController::class, 'updateCustomerSsh'])->name('organizations.ssh.update');
            Route::patch('/organizations/{organization}/mfa', [CustomerMfaPolicyController::class, 'update'])->name('organizations.mfa.update');
            Route::get('/organizations/{organization}/alerts', [CustomerAlertController::class, 'show'])->name('alerts.show');
            Route::put('/organizations/{organization}/alerts', [CustomerAlertController::class, 'update'])->name('alerts.update');
            Route::get('/organizations/{organization}/billing', [CustomerBillingController::class, 'show'])->name('billing.show');
            Route::get('/organizations/{organization}/domains', [CustomerDomainController::class, 'index'])->name('domains.index');
            Route::post('/organizations/{organization}/domains', [CustomerDomainController::class, 'store'])->middleware('throttle:10,1')->name('domains.store');
            Route::post('/organizations/{organization}/domains/{domain}/verify', [CustomerDomainController::class, 'verify'])->middleware('throttle:10,1')->name('domains.verify');
            Route::delete('/organizations/{organization}/domains/{domain}', [CustomerDomainController::class, 'destroy'])->middleware('throttle:10,1')->name('domains.destroy');
            Route::post('/organizations/{organization}/billing/portal', [CustomerBillingController::class, 'portal'])->middleware('throttle:10,1')->name('billing.portal');
            Route::post('/organizations/{organization}/billing/{siteRequest}/cancel', [CustomerBillingController::class, 'cancel'])
                ->middleware('throttle:10,1')->name('billing.cancel');
            Route::post('/organizations/{organization}/invitations', [CustomerInvitationController::class, 'store'])->middleware('throttle:10,1')->name('invitations.store');
            Route::patch('/organizations/{organization}/members/{membership}', [CustomerOrganizationController::class, 'updateMember'])->name('members.update');
            Route::delete('/organizations/{organization}/members/{membership}', [CustomerOrganizationController::class, 'removeMember'])->name('members.destroy');
            Route::get('/organizations/{organization}/sites/{site}', [CustomerOrganizationController::class, 'site'])->name('sites.show');
            Route::prefix('/organizations/{organization}/sites/{site}/environments/{environment}/domain')->name('environment-domain.')->group(function (): void {
                Route::get('/', [CustomerEnvironmentDomainController::class, 'show'])->name('show');
                Route::post('/prepare', [SiteEnvironmentController::class, 'prepareAddress'])->middleware('throttle:10,1')->name('prepare');
                Route::put('/', [SiteEnvironmentController::class, 'changeAddress'])->middleware('throttle:10,1')->name('update');
                Route::post('/reconcile', [SiteEnvironmentController::class, 'reconcileAddress'])->middleware('throttle:10,1')->name('reconcile');
                Route::delete('/{domain}', [CustomerEnvironmentDomainController::class, 'destroy'])->middleware('throttle:10,1')->name('destroy');
            });
            Route::post('/organizations/{organization}/sites/{site}/environments/{environment}/check', [CustomerOrganizationController::class, 'checkEnvironment'])->middleware('throttle:10,1')->name('sites.environments.check');
            Route::post('/organizations/{organization}/sites/{site}/environments/{environment}/retry', [SiteEnvironmentController::class, 'retryIssue'])->middleware('throttle:10,1')->name('sites.environments.retry');
            Route::put('/organizations/{organization}/sites/{site}/ssh', [CustomerSshController::class, 'update'])->middleware('throttle:10,1')->name('sites.ssh');
            Route::post('/organizations/{organization}/requests', [CustomerRequestController::class, 'store'])->middleware('throttle:10,1')->name('requests.store');
            Route::post('/organizations/{organization}/requests/{siteRequest}/accept-terms', [CustomerRequestController::class, 'acceptTerms'])->name('requests.accept-terms');
            Route::delete('/organizations/{organization}/requests/{siteRequest}', [CustomerRequestController::class, 'cancel'])->name('requests.cancel');
            Route::post('/organizations/{organization}/checkout', [CustomerCheckoutController::class, 'store'])->middleware('throttle:5,1')->name('checkout.store');
            Route::get('/organizations/{organization}/checkout/{purchase}', [CustomerCheckoutController::class, 'show'])->name('checkout.show');
            Route::get('/organizations/{organization}/checkout/{purchase}/retry', [CustomerCheckoutController::class, 'retry'])->name('checkout.retry');
            Route::get('/organizations/{organization}/checkout/{purchase}/setup', [CustomerCheckoutController::class, 'setup'])->name('checkout.setup');
            Route::post('/organizations/{organization}/checkout/{purchase}/setup', [CustomerCheckoutController::class, 'completeSetup'])->middleware('throttle:5,1,customer-setup')->name('checkout.setup.store');
            Route::post('/organizations/{organization}/checkout/{purchase}/cancel', [CustomerCheckoutController::class, 'cancel'])->middleware('throttle:10,1')->name('checkout.cancel');
        });
    });
}
