@extends('aeris::layouts.auth')

@section('title', \MM\Aeris\Support\Copy::text('pages.auth.two-factor-challenge.two-factor-challenge'))

@section('content')
    <h1>@copy('pages.auth.two-factor-challenge.two-factor-authentication')</h1>
    <p class="muted">@copy('pages.auth.two-factor-challenge.enter-the-code-from-your-authenticator')</p>
    <form class="card" method="post" action="{{ route('management.two-factor.login') }}">
        @csrf
        <label for="code">@copy('pages.auth.two-factor-challenge.authenticator-code')</label>
        <input id="code" name="code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required autofocus>
        <button class="button" type="submit">@copy('pages.auth.two-factor-challenge.continue')</button>
    </form>
    <a href="{{ route('two-factor.recovery') }}">@copy('pages.auth.two-factor-challenge.use-a-recovery-code-instead')</a>
@endsection
