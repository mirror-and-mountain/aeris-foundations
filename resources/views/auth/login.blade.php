@extends('aeris::layouts.auth')

@section('title', \MM\Aeris\Support\Copy::text('pages.auth.login.portal-user-sign-in'))

@section('content')
    <h1>@copy('pages.auth.login.portal-user-sign-in')</h1>
    <p class="muted">@copy('pages.auth.login.sign-in-with-a-portal-management-account')</p>
    <form class="card" method="post" action="{{ route('management.login') }}">
        @csrf
        <label for="email">@copy('pages.auth.login.email')</label>
        <input id="email" name="email" type="email" value="{{ old('email') }}" autocomplete="username" required>
        <label for="password">@copy('pages.auth.login.password')</label>
        <input id="password" name="password" type="password" autocomplete="current-password" required>
        <button class="button" type="submit">@copy('pages.auth.login.sign-in')</button>
    </form>
@endsection
