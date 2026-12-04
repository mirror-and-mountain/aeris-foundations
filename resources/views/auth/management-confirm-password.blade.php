@extends('aeris::sites.layout')

@section('title', \MM\Aeris\Support\Copy::text('auth.management-confirm-password.confirm-password'))

@section('content')
    <h1>@copy('auth.management-confirm-password.confirm-your-password')</h1>
    <p class="muted">@copy('auth.management-confirm-password.confirm-your-password-to-continue-with-this')</p>
    <form class="card" method="post" action="{{ route('management.password.confirm') }}">
        @csrf
        <label for="password">@copy('auth.management-confirm-password.password')</label>
        <input id="password" name="password" type="password" autocomplete="current-password" required>
        <button class="button" type="submit">@copy('auth.management-confirm-password.confirm')</button>
    </form>
@endsection
