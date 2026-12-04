@extends('aeris::sites.layout')

@section('title', \MM\Aeris\Support\Copy::text('auth.user-confirm-password.confirm-password'))

@section('content')
    <h1>@copy('auth.user-confirm-password.confirm-your-password')</h1>
    <p class="muted">@copy('auth.user-confirm-password.confirm-your-password-to-continue')</p>
    <form class="card" method="post" action="{{ route('user.password.confirm.submit') }}">
        @csrf
        <label for="password">@copy('auth.user-confirm-password.password')</label>
        <input id="password" name="password" type="password" autocomplete="current-password" required>
        <button class="button" type="submit">@copy('auth.user-confirm-password.confirm')</button>
    </form>
@endsection
