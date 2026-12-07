@extends('aeris::layouts.app')

@section('title', config('aeris.management_require_mfa') && ! $user->hasEnabledTwoFactorAuthentication() ? \MM\Aeris\Support\Copy::text('pages.auth.security.set-up-two-factor-authentication') : \MM\Aeris\Support\Copy::text('pages.auth.security.manage-portal-account'))

@section('content')
    @php($enrollmentRequired = config('aeris.management_require_mfa') && ! $user->hasEnabledTwoFactorAuthentication())
    <h1>{{ $enrollmentRequired ? \MM\Aeris\Support\Copy::text('pages.auth.security.set-up-two-factor-authentication') : \MM\Aeris\Support\Copy::text('pages.auth.security.manage-portal-account') }}</h1>
    @if ($enrollmentRequired)
        <p class="notice" role="status">@copy('pages.auth.security.two-factor-authentication-is-required-before-you')</p>
    @endif
    @unless ($enrollmentRequired)
        @include('aeris::auth.account-details', ['profileRoute' => route('management.security.profile'), 'userAccount' => false])
        @include('aeris::alerts.preferences', ['alertUser' => $user, 'alertAction' => route('management.security.alerts')])
        <form class="card" method="post" action="{{ route('management.security.password') }}">
            @csrf @method('PUT')
            <h2>@copy('pages.auth.security.change-password') @include('aeris::guides.trigger', ['guide' => 'auth.security.change-password', 'title' => \MM\Aeris\Support\Copy::text('pages.auth.security.change-password')])</h2>

            <label for="current-password">@copy('pages.auth.security.current-password')</label>
            <input id="current-password" name="current_password" type="password" autocomplete="current-password" required>
            <label for="new-password">@copy('pages.auth.security.new-password-12-characters-minimum-72-bytes')</label>
            <input id="new-password" name="password" type="password" minlength="12" maxlength="72" autocomplete="new-password" required>
            <label for="confirm-password">@copy('pages.auth.security.confirm-new-password')</label>
            <input id="confirm-password" name="password_confirmation" type="password" minlength="12" maxlength="72" autocomplete="new-password" required>
            <button class="button" type="submit">@copy('pages.auth.security.change-password')</button>
        </form>
    @endunless
    <div class="card">
        <h2>@copy('pages.auth.security.two-factor-authentication')</h2>
        @if ($user->hasEnabledTwoFactorAuthentication())
            <p>@copy('pages.auth.security.two-factor-authentication-is-enabled-keep-your')</p>
            <details>
                <summary>@copy('pages.auth.security.show-recovery-codes')</summary>
                <ul>@foreach ($user->recoveryCodes() as $code)<li><code>{{ $code }}</code></li>@endforeach</ul>
            </details>
            @unless (config('aeris.management_require_mfa'))
                <form method="post" action="{{ route('management.security.disable') }}">
                    @csrf
                    @method('DELETE')
                    <button class="button" type="submit">@copy('pages.auth.security.disable-two-factor-authentication')</button>
                </form>
            @endunless
        @elseif ($user->two_factor_secret)
            <p>@copy('pages.auth.security.scan-this-code-in-your-authenticator-then')</p>
            {!! $user->twoFactorQrCodeSvg() !!}
            <p>@copy('pages.auth.security.setup-key') <code>{{ decrypt($user->two_factor_secret) }}</code></p>
            <form method="post" action="{{ route('management.security.confirm') }}">
                @csrf
                <label for="code">@copy('pages.auth.security.authenticator-code')</label>
                <input id="code" name="code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required>
                <button class="button" type="submit">@copy('pages.auth.security.confirm-setup')</button>
            </form>
        @else
            <p>{{ config('aeris.management_require_mfa') ? \MM\Aeris\Support\Copy::text('pages.auth.security.two-factor-authentication-is-required-to-use') : \MM\Aeris\Support\Copy::text('pages.auth.security.add-two-factor-authentication-to-protect-your') }}</p>
            <form method="post" action="{{ route('management.security.enable') }}">
                @csrf
                <button class="button" type="submit">@copy('pages.auth.security.set-up-two-factor-authentication')</button>
            </form>
        @endif
    </div>
@endsection
