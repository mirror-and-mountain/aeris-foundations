@extends('aeris::layouts.auth')
@section('title', 'Customer account')
@section('auth-brand-url', route('customer.organizations.index'))
@section('content')
    @if ($form === 'login')
        <h1>@copy('pages.auth.login.heading')</h1>
        <form class="card" method="post" action="{{ route('customer.authenticate') }}">
            @csrf
            <label for="email">@copy('pages.customer-portals.email')</label><input id="email" name="email" type="email" maxlength="254" value="{{ old('email') }}" autocomplete="username" required>
            <label for="password">@copy('pages.customer-portals.password')</label><input id="password" name="password" type="password" autocomplete="current-password" required>
            <button class="button" type="submit">@copy('pages.customer-portals.sign-in')</button>
            <div class="form-actions">
                <a href="{{ route('customer.password.request') }}">@copy('pages.customer-portals.forgot-password')</a>
                @if ($registration)<a href="{{ route('customer.register') }}">@copy('pages.customer-portals.create-account')</a>@endif
            </div>
        </form>
    @elseif ($form === 'register')
        <h1>@copy('pages.customer-portals.create-customer-account')</h1>
        <form class="card" method="post" action="{{ route('customer.register.store') }}">
            @csrf
            <label for="name">@copy('pages.customer-portals.name')</label><input id="name" name="name" maxlength="80" value="{{ old('name') }}" required>
            <label for="email">@copy('pages.customer-portals.email')</label><input id="email" name="email" type="email" maxlength="254" value="{{ old('email') }}" required>
            <label for="password">@copy('pages.customer-portals.password')</label><input id="password" name="password" type="password" minlength="12" maxlength="256" autocomplete="new-password" required>
            <label for="password_confirmation">@copy('pages.customer-portals.confirm-password')</label><input id="password_confirmation" name="password_confirmation" type="password" minlength="12" maxlength="256" autocomplete="new-password" required>
            <button type="submit">@copy('pages.customer-portals.create-account')</button>
            <div class="form-actions">
                <span>@copy('pages.customer-portals.already-have-account')</span>
                <a href="{{ route('customer.login') }}">@copy('pages.customer-portals.sign-in')</a>
            </div>
        </form>
    @elseif ($form === 'verify')
        <h1>@copy('pages.customer-portals.verify-email')</h1>
        <p>@copy('pages.customer-portals.verification-help')</p>
        <form method="post" action="{{ route('customer.verification.send') }}">@csrf<button type="submit">@copy('pages.customer-portals.resend-verification')</button></form>
    @elseif ($form === 'forgot')
        <h1>@copy('pages.customer-portals.reset-password')</h1>
        <form class="card" method="post" action="{{ route('customer.password.email') }}">
            @csrf
            <label for="email">@copy('pages.customer-portals.email')</label><input id="email" name="email" type="email" maxlength="254" required>
            <button type="submit">@copy('pages.customer-portals.send-reset-link')</button>
        </form>
    @elseif ($form === 'reset')
        <h1>@copy('pages.customer-portals.choose-password')</h1>
        <form class="card" method="post" action="{{ route('customer.password.update') }}">
            @csrf
            <input type="hidden" name="token" value="{{ $token }}">
            <label for="email">@copy('pages.customer-portals.email')</label><input id="email" name="email" type="email" value="{{ $email }}" required>
            <label for="password">@copy('pages.customer-portals.password')</label><input id="password" name="password" type="password" minlength="12" maxlength="256" autocomplete="new-password" required>
            <label for="password_confirmation">@copy('pages.customer-portals.confirm-password')</label><input id="password_confirmation" name="password_confirmation" type="password" minlength="12" maxlength="256" autocomplete="new-password" required>
            <button type="submit">@copy('pages.customer-portals.reset-password')</button>
        </form>
    @endif
@endsection
