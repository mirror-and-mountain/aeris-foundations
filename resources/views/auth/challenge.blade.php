@extends('aeris::layouts.auth')

@section('title', \MM\Aeris\Support\Copy::text('pages.auth.two-factor-challenge.two-factor-challenge'))

@section('content')
    <h1>@copy('pages.auth.two-factor-challenge.two-factor-authentication')</h1>
    <p class="muted">@copy('pages.auth.two-factor-challenge.enter-a-code-from-your-authenticator-or')</p>
    <form class="card" method="post" action="{{ route('management.two-factor.login') }}">
        @csrf
        <label for="code">@copy('pages.auth.two-factor-challenge.authenticator-code')</label>
        <input id="code" name="code" inputmode="numeric" autocomplete="one-time-code">
        <label for="recovery_code">@copy('pages.auth.two-factor-challenge.or-recovery-code')</label>
        <input id="recovery_code" name="recovery_code" autocomplete="off">
        <button class="button" type="submit">@copy('pages.auth.two-factor-challenge.continue')</button>
    </form>
@endsection
