<?php

use Illuminate\Support\Facades\Route;
use MM\Aeris\CustomerPortal\Controllers\CustomerAccountController;
use MM\Aeris\CustomerPortal\Controllers\CustomerAuthController;
use MM\Aeris\CustomerPortal\Controllers\CustomerBillingController;
use MM\Aeris\CustomerPortal\Controllers\CustomerCheckoutController;
use MM\Aeris\CustomerPortal\Controllers\CustomerInvitationController;
use MM\Aeris\CustomerPortal\Controllers\CustomerOrganizationController;
use MM\Aeris\CustomerPortal\Controllers\CustomerRequestController;
use MM\Aeris\CustomerPortal\Controllers\CustomerSshController;
use MM\Aeris\CustomerPortal\Middleware\CustomerAuthenticated;
use MM\Aeris\CustomerPortal\Middleware\CustomerPortalEnabled;

Route::middleware(CustomerPortalEnabled::class)->prefix('customer')->name('customer.')->group(function (): void {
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

    Route::middleware(CustomerAuthenticated::class)->group(function (): void {
        Route::get('/', [CustomerOrganizationController::class, 'index'])->name('organizations.index');
        Route::get('/account', [CustomerAccountController::class, 'show'])->name('account.show');
        Route::put('/account', [CustomerAccountController::class, 'update'])->name('account.update');
        Route::put('/account/password', [CustomerAccountController::class, 'password'])->middleware('throttle:6,1')->name('account.password');
        Route::post('/organizations', [CustomerOrganizationController::class, 'store'])->middleware('throttle:10,1')->name('organizations.store');
        Route::get('/organizations/{organization}', [CustomerOrganizationController::class, 'show'])->name('organizations.show');
        Route::get('/organizations/{organization}/billing', [CustomerBillingController::class, 'show'])->name('billing.show');
        Route::post('/organizations/{organization}/billing/portal', [CustomerBillingController::class, 'portal'])->middleware('throttle:10,1')->name('billing.portal');
        Route::post('/organizations/{organization}/invitations', [CustomerInvitationController::class, 'store'])->middleware('throttle:10,1')->name('invitations.store');
        Route::patch('/organizations/{organization}/members/{membership}', [CustomerOrganizationController::class, 'updateMember'])->name('members.update');
        Route::delete('/organizations/{organization}/members/{membership}', [CustomerOrganizationController::class, 'removeMember'])->name('members.destroy');
        Route::get('/organizations/{organization}/sites/{site}', [CustomerOrganizationController::class, 'site'])->name('sites.show');
        Route::put('/organizations/{organization}/sites/{site}/ssh', [CustomerSshController::class, 'update'])->middleware('throttle:10,1')->name('sites.ssh');
        Route::post('/organizations/{organization}/requests', [CustomerRequestController::class, 'store'])->middleware('throttle:10,1')->name('requests.store');
        Route::post('/organizations/{organization}/checkout', [CustomerCheckoutController::class, 'store'])->middleware('throttle:5,1')->name('checkout.store');
        Route::get('/organizations/{organization}/checkout/{purchase}', [CustomerCheckoutController::class, 'show'])->name('checkout.show');
        Route::post('/organizations/{organization}/checkout/{purchase}/cancel', [CustomerCheckoutController::class, 'cancel'])->middleware('throttle:10,1')->name('checkout.cancel');
    });
});
