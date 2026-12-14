@extends('aeris::layouts.auth')

@section('title', \MM\Aeris\Support\Copy::text('pages.customer-portals.mfa-title'))
@section('auth-brand-url', route('customer.organizations.index'))

@section('content')
    <h1>@copy('pages.customer-portals.mfa-title')</h1>
    <p class="muted">@copy('pages.customer-portals.mfa-challenge-help')</p>
    <form class="card" method="post" action="{{ route('customer.mfa.verify') }}">
        @csrf
        <h2>@copy('pages.customer-portals.mfa-verify-identity')</h2>
        <label for="code">@copy('pages.customer-portals.mfa-authenticator-code')</label>
        <input id="code" name="code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code">
        <p>@copy('pages.customer-portals.mfa-or-recovery')</p>
        <label for="recovery_code">@copy('pages.customer-portals.mfa-recovery-code')</label>
        <input id="recovery_code" name="recovery_code" autocomplete="off" maxlength="100">
        <button class="button" type="submit">@copy('pages.customer-portals.mfa-continue')</button>
    </form>
    <a href="{{ route('customer.login') }}">@copy('pages.customer-portals.mfa-back-to-login')</a>
@endsection
