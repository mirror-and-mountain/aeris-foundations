<?php

namespace MM\Aeris\Providers;

use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Laravel\Fortify\Contracts\FailedTwoFactorLoginResponse;
use Laravel\Fortify\Contracts\LoginResponse;
use Laravel\Fortify\Contracts\TwoFactorLoginResponse;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;
use Laravel\Fortify\Fortify;
use Livewire\Livewire;
use MM\Aeris\Auth\Middleware\RequireManagementMfa;
use MM\Aeris\Auth\Responses\ManagementFailedTwoFactorLoginResponse;
use MM\Aeris\Auth\Responses\ManagementLoginResponse;
use MM\Aeris\Auth\Responses\ManagementTwoFactorLoginResponse;
use MM\Aeris\Portal\Middleware\AuthorizePortalUser;
use MM\Aeris\Portal\Middleware\PortalAccess;
use MM\Aeris\Portal\Middleware\SetPortalLocale;
use MM\Aeris\Portal\Middleware\TrustPortalProxies;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Portal\Services\PortalMail;
use Symfony\Component\Mime\Address;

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
        $this->app->bind(TwoFactorLoginResponse::class, ManagementTwoFactorLoginResponse::class);
        $this->app->bind(FailedTwoFactorLoginResponse::class, ManagementFailedTwoFactorLoginResponse::class);
        $this->app->bind(LoginResponse::class, ManagementLoginResponse::class);
    }

    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot(): void
    {
        Mail::extend('aeris-sender', fn (array $config) => app(PortalMail::class)->transport((string) ($config['sender'] ?? ''),
            is_string($config['from_name'] ?? null) ? $config['from_name'] : null));
        Event::listen(MessageSending::class, function (MessageSending $event): void {
            $name = PortalSetting::current()->portal_name;
            $event->message->from(...array_map(
                fn (Address $address) => new Address($address->getAddress(), $name),
                $event->message->getFrom(),
            ));
        });
        Event::listen(TwoFactorAuthenticationChallenged::class, function (TwoFactorAuthenticationChallenged $event): void {
            session()->forget(['auth.password_confirmed_at', 'management_mfa_proof']);
            session()->put('aeris_operator_challenge_id', $event->user->getAuthIdentifier());
        });
        Livewire::addPersistentMiddleware([PortalAccess::class, RequireManagementMfa::class]);
        Livewire::setUpdateRoute(fn ($handle) => Route::post('/livewire/update', $handle)
            ->middleware(['web', TrustPortalProxies::class, PortalAccess::class, SetPortalLocale::class, 'auth:web', RequireManagementMfa::class, AuthorizePortalUser::class]));
        Fortify::loginView(fn () => view('aeris::auth.login'));
        Fortify::twoFactorChallengeView(fn () => view('aeris::auth.challenge'));
        Fortify::confirmPasswordView(fn () => view('aeris::auth.confirm-password'));
        View::composer(['aeris::layouts.app', 'aeris::layouts.auth', 'aeris::layouts.customer'], function ($view): void {
            $view->with('branding', PortalSetting::current());
        });
    }
}
