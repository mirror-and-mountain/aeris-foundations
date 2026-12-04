@extends('aeris::sites.layout')

@section('title', \MM\Aeris\Support\Copy::text('auth.management-login.portal-user-sign-in'))

@section('content')
    <h1>@copy('auth.management-login.portal-user-sign-in')</h1>
    <p class="muted">@copy('auth.management-login.sign-in-with-a-portal-management-account')</p>
    <form class="card" method="post" action="{{ route('management.login') }}">
        @csrf
        <label for="email">@copy('auth.management-login.email')</label>
        <input id="email" name="email" type="email" value="{{ old('email') }}" autocomplete="username" required>
        <label for="password">@copy('auth.management-login.password')</label>
        <input id="password" name="password" type="password" autocomplete="current-password" required>
        <button class="button" type="submit">@copy('auth.management-login.sign-in')</button>
    </form>
@endsection
