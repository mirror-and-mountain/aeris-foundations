@extends('aeris::layouts.auth')

@section('title', \MM\Aeris\Support\Copy::text('pages.auth.confirm-password.confirm-password'))

@section('content')
    <h1>@copy('pages.auth.confirm-password.confirm-your-password')</h1>
    <p class="muted">@copy('pages.auth.confirm-password.confirm-your-password-to-continue-with-this')</p>
    <form class="card" method="post" action="{{ route('management.password.confirm') }}">
        @csrf
        <label for="password">@copy('pages.auth.confirm-password.password')</label>
        <input id="password" name="password" type="password" autocomplete="current-password" required>
        <button class="button" type="submit">@copy('pages.auth.confirm-password.confirm')</button>
    </form>
@endsection
