@extends('aeris::sites.layout')

@section('title', \MM\Aeris\Support\Copy::text('auth.user-security.manage-account'))

@section('content')
    <h1>@copy('auth.user-security.manage-account')</h1>
    @include('aeris::auth.account-details', ['profileRoute' => route('user.security.profile'), 'userAccount' => true])
    <form class="card" method="post" action="{{ route('user.security.password') }}">
        @csrf @method('PUT')
        <h2>@copy('auth.user-security.change-password') @include('aeris::guides.trigger', ['guide' => 'auth.user-security.change-password', 'title' => \MM\Aeris\Support\Copy::text('auth.user-security.change-password')])</h2>

        <label for="current-password">@copy('auth.user-security.current-password')</label>
        <input id="current-password" name="current_password" type="password" autocomplete="current-password" required>
        <label for="new-password">@copy('auth.user-security.new-password-12-characters-minimum-72-bytes')</label>
        <input id="new-password" name="password" type="password" minlength="12" maxlength="72" autocomplete="new-password" required>
        <label for="confirm-password">@copy('auth.user-security.confirm-new-password')</label>
        <input id="confirm-password" name="password_confirmation" type="password" minlength="12" maxlength="72" autocomplete="new-password" required>
        <button class="button" type="submit">@copy('auth.user-security.change-password')</button>
    </form>
    <div class="card">
        <h2>@copy('auth.user-security.two-factor-authentication')</h2>
        @if ($user->hasEnabledTwoFactorAuthentication())
            <p>@copy('auth.user-security.two-factor-authentication-is-enabled-keep-your')</p>
            <details><summary>@copy('auth.user-security.show-recovery-codes')</summary><ul>@foreach ($user->recoveryCodes() as $code)<li><code>{{ $code }}</code></li>@endforeach</ul></details>
            <form method="post" action="{{ route('user.security.disable') }}">
                @csrf
                @method('DELETE')
                <button class="button" type="submit">@copy('auth.user-security.disable-two-factor-authentication')</button>
            </form>
        @elseif ($user->two_factor_secret)
            <p>@copy('auth.user-security.scan-this-code-in-your-authenticator-then')</p>
            {!! $user->twoFactorQrCodeSvg() !!}
            <p>@copy('auth.user-security.setup-key') <code>{{ decrypt($user->two_factor_secret) }}</code></p>
            <form method="post" action="{{ route('user.security.confirm') }}">
                @csrf
                <label for="code">@copy('auth.user-security.authenticator-code')</label>
                <input id="code" name="code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required>
                <button class="button" type="submit">@copy('auth.user-security.confirm-setup')</button>
            </form>
        @else
            <p>@copy('auth.user-security.add-two-factor-authentication-to-protect-your')</p>
            <form method="post" action="{{ route('user.security.enable') }}">
                @csrf
                <button class="button" type="submit">@copy('auth.user-security.set-up-two-factor-authentication')</button>
            </form>
        @endif
    </div>
    @if (config('aeris.social_login_enabled') || count($linkedProviders))
        <div class="card">
            <h2>@copy('auth.user-security.social-identities') @include('aeris::guides.trigger', ['guide' => 'auth.user-security.social-identities', 'title' => \MM\Aeris\Support\Copy::text('auth.user-security.social-identities')])</h2>

            @foreach (['google' => \MM\Aeris\Support\Copy::text('auth.user-security.providers.google'), 'microsoft' => \MM\Aeris\Support\Copy::text('auth.user-security.providers.microsoft'), 'github' => \MM\Aeris\Support\Copy::text('auth.user-security.providers.github')] as $provider => $label)
                @if (in_array($provider, $linkedProviders, true))
                    <form method="post" action="{{ route('user.social.unlink', $provider) }}">
                        @csrf @method('DELETE')
                        <button class="button" type="submit">@copy('auth.user-security.unlink', ['provider' => $label])</button>
                    </form>
                @elseif (config('aeris.social_login_enabled') && config('aeris.social_providers.'.$provider))
                    <form method="post" action="{{ route('user.social.link', $provider) }}">
                        @csrf
                        <button class="button" type="submit">@copy('auth.user-security.link', ['provider' => $label])</button>
                    </form>
                @endif
            @endforeach
        </div>
    @endif
@endsection
