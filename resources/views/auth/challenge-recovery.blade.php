@extends('aeris::layouts.auth')

@section('title', \MM\Aeris\Support\Copy::text('pages.auth.two-factor-challenge.recovery-title'))

@section('content')
    <h1>@copy('pages.auth.two-factor-challenge.recovery-title')</h1>
    <p class="muted">@copy('pages.auth.two-factor-challenge.recovery-help')</p>
    <form class="card" method="post" action="{{ route('management.two-factor.login') }}">
        @csrf
        <label for="recovery_code">@copy('pages.auth.two-factor-challenge.recovery-code')</label>
        <input id="recovery_code" name="recovery_code" autocomplete="off" autocapitalize="none" spellcheck="false" required autofocus>
        <button class="button" type="submit">@copy('pages.auth.two-factor-challenge.continue')</button>
    </form>
    <a href="{{ route('two-factor.login') }}">@copy('pages.auth.two-factor-challenge.use-your-authenticator-instead')</a>
@endsection
