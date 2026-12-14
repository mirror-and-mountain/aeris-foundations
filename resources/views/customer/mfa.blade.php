@extends('aeris::layouts.customer')

@section('title', \MM\Aeris\Support\Copy::text('pages.customer-portals.mfa-title'))

@section('content')
    <h1>@copy('pages.customer-portals.mfa-title')</h1>
    <p>@copy('pages.customer-portals.mfa-description')</p>
    @if ($required)
        <p class="notice" role="status">@copy('pages.customer-portals.mfa-required')</p>
    @endif
    @if (! $unlocked)
        <form class="card" method="post" action="{{ route('customer.mfa.unlock') }}">
            @csrf
            <h2>@copy('pages.customer-portals.mfa-confirm-password')</h2>
            <p>@copy('pages.customer-portals.mfa-confirm-password-help')</p>
            <label for="current_password">@copy('pages.customer-portals.current-password')</label>
            <input id="current_password" name="current_password" type="password" maxlength="256" autocomplete="current-password" required>
            <button class="button" type="submit">@copy('pages.customer-portals.mfa-continue')</button>
        </form>
    @else
        <section class="card" aria-labelledby="two-factor-heading">
            <h2 id="two-factor-heading">@copy('pages.customer-portals.mfa-title')</h2>
            @if ($user->hasEnabledTwoFactorAuthentication())
                <p>@copy('pages.customer-portals.mfa-enabled')</p>
                <details>
                    <summary>@copy('pages.customer-portals.mfa-show-recovery')</summary>
                    <ul>@foreach ($user->recoveryCodes() as $code)<li><code>{{ $code }}</code></li>@endforeach</ul>
                </details>
                <form method="post" action="{{ route('customer.mfa.recovery') }}">
                    @csrf
                    <button class="button" type="submit">@copy('pages.customer-portals.mfa-regenerate-recovery')</button>
                </form>
                @unless ($required)
                    <form method="post" action="{{ route('customer.mfa.disable') }}">
                        @csrf @method('DELETE')
                        <button class="button" type="submit">@copy('pages.customer-portals.mfa-disable')</button>
                    </form>
                @endunless
            @elseif ($user->two_factor_secret)
                <p>@copy('pages.customer-portals.mfa-scan')</p>
                <details>
                    <summary>@copy('pages.customer-portals.mfa-show-setup')</summary>
                    {!! $user->twoFactorQrCodeSvg() !!}
                    <p>@copy('pages.customer-portals.mfa-setup-key'): <code>{{ decrypt($user->two_factor_secret) }}</code></p>
                </details>
                <form method="post" action="{{ route('customer.mfa.confirm') }}">
                    @csrf
                    <label for="code">@copy('pages.customer-portals.mfa-authenticator-code')</label>
                    <input id="code" name="code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required>
                    <button class="button" type="submit">@copy('pages.customer-portals.mfa-confirm-setup')</button>
                </form>
            @else
                <p>@copy('pages.customer-portals.mfa-setup-help')</p>
                <form method="post" action="{{ route('customer.mfa.enable') }}">
                    @csrf
                    <button class="button" type="submit">@copy('pages.customer-portals.mfa-setup')</button>
                </form>
            @endif
        </section>
    @endif
@endsection
