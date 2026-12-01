<?php

namespace MM\Aeris\Providers;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Laravel\Fortify\Contracts\FailedTwoFactorLoginResponse;
use Laravel\Fortify\Contracts\LoginResponse;
use Laravel\Fortify\Contracts\TwoFactorLoginResponse;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Responses\FailedTwoFactorLoginResponse as FortifyFailedTwoFactorLoginResponse;
use Livewire\Livewire;
use MM\Aeris\Http\Middleware\AuthorizePortalUser;
use MM\Aeris\Http\Middleware\PortalAccess;
use MM\Aeris\Http\Middleware\RequireManagementMfa;
use MM\Aeris\Http\Middleware\RequireOrganizationsEnabled;
use MM\Aeris\Http\Middleware\TrustPortalProxies;
use MM\Aeris\Http\Responses\ManagementLoginResponse;
use MM\Aeris\Http\Responses\ManagementTwoFactorLoginResponse;
use MM\Aeris\Http\Responses\UserFailedTwoFactorLoginResponse;
use MM\Aeris\Http\Responses\UserLoginResponse;
use MM\Aeris\Http\Responses\UserTwoFactorLoginResponse;
use MM\Aeris\Models\PortalSetting;
use SocialiteProviders\Manager\SocialiteWasCalled;
use SocialiteProviders\Microsoft\MicrosoftExtendSocialite;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     *
     * @return void
     */
    public function register(): void
    {
        Fortify::ignoreRoutes();
        $this->app->bind(TwoFactorLoginResponse::class, fn ($app) => request()->routeIs('user.two-factor.submit')
            ? $app->make(UserTwoFactorLoginResponse::class)
            : $app->make(ManagementTwoFactorLoginResponse::class));
        $this->app->bind(FailedTwoFactorLoginResponse::class, fn ($app) => request()->routeIs('user.two-factor.*')
            ? $app->make(UserFailedTwoFactorLoginResponse::class)
            : $app->make(FortifyFailedTwoFactorLoginResponse::class));
        $this->app->bind(LoginResponse::class, fn ($app) => request()->routeIs('user.login.submit')
            ? $app->make(UserLoginResponse::class)
            : $app->make(ManagementLoginResponse::class));
    }

    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot(): void
    {
        Event::listen(SocialiteWasCalled::class, [MicrosoftExtendSocialite::class, 'handle']);
        Livewire::addPersistentMiddleware([PortalAccess::class, RequireManagementMfa::class, RequireOrganizationsEnabled::class]);
        Livewire::setUpdateRoute(fn ($handle) => Route::post('/management/livewire/update', $handle)
            ->middleware(['web', TrustPortalProxies::class, PortalAccess::class, 'auth:management', RequireManagementMfa::class, AuthorizePortalUser::class]));
        Fortify::loginView(fn () => view('aeris::auth.management-login'));
        Fortify::twoFactorChallengeView(fn () => view('aeris::auth.management-challenge'));
        Fortify::confirmPasswordView(fn () => view('aeris::auth.management-confirm-password'));
        View::composer('aeris::sites.layout', function ($view): void {
            $view->with('branding', PortalSetting::current());
        });
    }
}
