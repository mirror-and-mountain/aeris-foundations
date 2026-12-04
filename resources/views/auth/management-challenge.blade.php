@extends('aeris::sites.layout')

@section('title', \MM\Aeris\Support\Copy::text('auth.management-challenge.two-factor-challenge'))

@section('content')
    <h1>@copy('auth.management-challenge.two-factor-authentication')</h1>
    <p class="muted">@copy('auth.management-challenge.enter-a-code-from-your-authenticator-or')</p>
    <form class="card" method="post" action="{{ route('management.two-factor.login') }}">
        @csrf
        <label for="code">@copy('auth.management-challenge.authenticator-code')</label>
        <input id="code" name="code" inputmode="numeric" autocomplete="one-time-code">
        <label for="recovery_code">@copy('auth.management-challenge.or-recovery-code')</label>
        <input id="recovery_code" name="recovery_code" autocomplete="off">
        <button class="button" type="submit">@copy('auth.management-challenge.continue')</button>
    </form>
@endsection
