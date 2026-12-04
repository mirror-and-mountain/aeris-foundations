@extends('aeris::sites.layout')

@section('title', \MM\Aeris\Support\Copy::text('auth.user-challenge.user-two-factor-challenge'))

@section('content')
    <h1>@copy('auth.user-challenge.two-factor-authentication')</h1>
    <p class="muted">@copy('auth.user-challenge.enter-a-code-from-your-authenticator-or')</p>
    <form class="card" method="post" action="{{ route('user.two-factor.submit') }}">
        @csrf
        <label for="code">@copy('auth.user-challenge.authenticator-code')</label>
        <input id="code" name="code" inputmode="numeric" autocomplete="one-time-code">
        <label for="recovery_code">@copy('auth.user-challenge.or-recovery-code')</label>
        <input id="recovery_code" name="recovery_code" autocomplete="off">
        <button class="button" type="submit">@copy('auth.user-challenge.continue')</button>
    </form>
@endsection
