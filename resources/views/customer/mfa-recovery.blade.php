@extends('aeris::layouts.auth')

@section('title', \MM\Aeris\Support\Copy::text('pages.customer-portals.mfa-recovery-title'))
@section('auth-brand-url', route('customer.organizations.index'))

@section('content')
    <h1>@copy('pages.customer-portals.mfa-recovery-title')</h1>
    <p class="muted">@copy('pages.customer-portals.mfa-recovery-help')</p>
    <form class="card" method="post" action="{{ route('customer.mfa.verify') }}">
        @csrf
        <label for="recovery_code">@copy('pages.customer-portals.mfa-recovery-code')</label>
        <input id="recovery_code" name="recovery_code" autocomplete="off" autocapitalize="none" spellcheck="false" maxlength="100" required autofocus>
        <button class="button" type="submit">@copy('pages.customer-portals.mfa-continue')</button>
    </form>
    <div class="form-actions">
        <a href="{{ route('customer.mfa.challenge') }}">@copy('pages.customer-portals.mfa-use-authenticator')</a>
        <a href="{{ route('customer.login') }}">@copy('pages.customer-portals.mfa-back-to-login')</a>
    </div>
@endsection
