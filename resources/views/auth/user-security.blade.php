@extends('aeris::sites.layout')

@section('title', 'Manage account')

@section('content')
    <h1>Manage account</h1>
    @if ($errors->any() || $errors->hasBag('confirmTwoFactorAuthentication'))
        <div class="notice error" role="alert">
            <ul>
                @foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach
                @foreach ($errors->getBag('confirmTwoFactorAuthentication')->all() as $error)<li>{{ $error }}</li>@endforeach
            </ul>
        </div>
    @endif
    @include('aeris::auth.account-details', ['profileRoute' => route('user.security.profile'), 'userAccount' => true])
    <form class="card" method="post" action="{{ route('user.security.password') }}">
        @csrf @method('PUT')
        <h2>Change password</h2>
        <p>Changing your password does not sign out other existing sessions.</p>
        <label for="current-password">Current password</label>
        <input id="current-password" name="current_password" type="password" autocomplete="current-password" required>
        <label for="new-password">New password (12 characters minimum, 72 bytes maximum)</label>
        <input id="new-password" name="password" type="password" minlength="12" maxlength="72" autocomplete="new-password" required>
        <label for="confirm-password">Confirm new password</label>
        <input id="confirm-password" name="password_confirmation" type="password" minlength="12" maxlength="72" autocomplete="new-password" required>
        <button class="button" type="submit">Change password</button>
    </form>
    <div class="card">
        <h2>Two-factor authentication</h2>
        @if ($user->hasEnabledTwoFactorAuthentication())
            <p>Two-factor authentication is enabled. Keep your recovery codes somewhere safe.</p>
            <details><summary>Show recovery codes</summary><ul>@foreach ($user->recoveryCodes() as $code)<li><code>{{ $code }}</code></li>@endforeach</ul></details>
            <form method="post" action="{{ route('user.security.disable') }}">
                @csrf
                @method('DELETE')
                <button class="button" type="submit">Disable two-factor authentication</button>
            </form>
        @elseif ($user->two_factor_secret)
            <p>Scan this code in your authenticator, then enter the six-digit code to finish setup.</p>
            {!! $user->twoFactorQrCodeSvg() !!}
            <p>Setup key: <code>{{ decrypt($user->two_factor_secret) }}</code></p>
            <form method="post" action="{{ route('user.security.confirm') }}">
                @csrf
                <label for="code">Authenticator code</label>
                <input id="code" name="code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required>
                <button class="button" type="submit">Confirm setup</button>
            </form>
        @else
            <p>Add two-factor authentication to protect your account.</p>
            <form method="post" action="{{ route('user.security.enable') }}">
                @csrf
                <button class="button" type="submit">Set up two-factor authentication</button>
            </form>
        @endif
    </div>
    @if (config('aeris.social_login_enabled') || count($linkedProviders))
        <div class="card">
            <h2>Social identities</h2>
            <p>Link an identity only after signing in with your password and MFA. Social sign-in still requires your enrolled MFA.</p>
            @foreach (['google' => 'Google', 'microsoft' => 'Microsoft', 'github' => 'GitHub'] as $provider => $label)
                @if (in_array($provider, $linkedProviders, true))
                    <form method="post" action="{{ route('user.social.unlink', $provider) }}">
                        @csrf @method('DELETE')
                        <button class="button" type="submit">Unlink {{ $label }}</button>
                    </form>
                @elseif (config('aeris.social_login_enabled') && config('aeris.social_providers.'.$provider))
                    <form method="post" action="{{ route('user.social.link', $provider) }}">
                        @csrf
                        <button class="button" type="submit">Link {{ $label }}</button>
                    </form>
                @endif
            @endforeach
        </div>
    @endif
@endsection
