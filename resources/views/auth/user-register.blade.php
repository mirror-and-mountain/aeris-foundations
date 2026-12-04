@extends('aeris::sites.layout')
@section('title', \MM\Aeris\Support\Copy::text('auth.user-register.create-an-account'))
@section('content')
    <h1>@copy('auth.user-register.create-an-account') @include('aeris::guides.trigger', ['guide' => 'auth.user-register.create-an-account', 'title' => \MM\Aeris\Support\Copy::text('auth.user-register.create-an-account')])</h1>

    <form class="card" method="post" action="{{ route('user.register.submit') }}">
        @csrf
        <label for="name">@copy('auth.user-register.name')</label>
        <input id="name" name="name" maxlength="255" value="{{ old('name') }}" required>
        <label for="email">@copy('auth.user-register.email')</label>
        <input id="email" name="email" type="email" maxlength="255" value="{{ old('email') }}" required>
        <label for="password">@copy('auth.user-register.password')</label>
        <input id="password" name="password" type="password" minlength="12" maxlength="72" autocomplete="new-password" required aria-describedby="password-help">
        <small id="password-help">@copy('auth.user-register.use-at-least-12-characters-and-no')</small>
        <label for="password-confirmation">@copy('auth.user-register.confirm-password')</label>
        <input id="password-confirmation" name="password_confirmation" type="password" minlength="12" maxlength="72" autocomplete="new-password" required>
        @include('aeris::forms.fields', ['form' => 'user', 'operation' => 'create', 'record' => null])
        <button class="button" type="submit">@copy('auth.user-register.create-account')</button>
    </form>
    <p>@copy('auth.user-register.already-have-an-account') <a href="{{ route('user.login') }}">@copy('auth.user-register.sign-in')</a></p>
@endsection
