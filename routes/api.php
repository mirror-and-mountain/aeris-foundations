<?php

use Illuminate\Support\Facades\Route;
use MM\Aeris\Api\Controllers\OrganizationApiController;
use MM\Aeris\Api\Controllers\OrganizationUserApiController;
use MM\Aeris\Api\Middleware\RequireApiAbility;

Route::prefix('api/v1')->name('api.v1.')->whereUlid('organization')->whereNumber('user')->group(function (): void {
    Route::middleware(RequireApiAbility::class.':organizations:read')->group(function (): void {
        Route::get('/organizations', [OrganizationApiController::class, 'index'])->name('organizations.index');
        Route::get('/organizations/{organization}', [OrganizationApiController::class, 'show'])->name('organizations.show');
    });
    Route::middleware(RequireApiAbility::class.':organizations:write')->group(function (): void {
        Route::post('/organizations', [OrganizationApiController::class, 'store'])->name('organizations.store');
        Route::match(['put', 'patch'], '/organizations/{organization}', [OrganizationApiController::class, 'update'])->name('organizations.update');
    });
    Route::middleware(RequireApiAbility::class.':users:read')->group(function (): void {
        Route::get('/organizations/{organization}/users', [OrganizationUserApiController::class, 'index'])->name('organizations.users.index');
        Route::get('/organizations/{organization}/users/{user}', [OrganizationUserApiController::class, 'show'])->name('organizations.users.show');
    });
    Route::middleware(RequireApiAbility::class.':users:write')->group(function (): void {
        Route::post('/organizations/{organization}/users', [OrganizationUserApiController::class, 'store'])->name('organizations.users.store');
        Route::patch('/organizations/{organization}/users/{user}', [OrganizationUserApiController::class, 'update'])->name('organizations.users.update');
    });
});
