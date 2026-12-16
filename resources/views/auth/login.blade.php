@extends('aeris::layouts.auth')

@section('content')
    <h1>@copy('pages.auth.login.heading')</h1>
    <form class="card" method="post" action="{{ route('management.login') }}">
        @csrf
        <label for="email">@copy('pages.auth.login.email')</label>
        <input id="email" name="email" type="email" value="{{ old('email') }}" autocomplete="username" required>
        <label for="password">@copy('pages.auth.login.password')</label>
        <input id="password" name="password" type="password" autocomplete="current-password" required>
        <button class="button" type="submit">@copy('pages.auth.login.sign-in')</button>
    </form>
@endsection
