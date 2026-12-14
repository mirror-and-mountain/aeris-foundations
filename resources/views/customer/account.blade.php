@extends('aeris::layouts.customer')
@section('title', 'Account')
@section('content')
    <h1>@copy('pages.customer-portals.account')</h1>
    <p><a href="{{ route('customer.mfa.show') }}">@copy('pages.customer-portals.organization-mfa-setup')</a></p>
    <form class="card" method="post" action="{{ route('customer.account.update') }}">
        @csrf @method('PUT')
        <label for="name">@copy('pages.customer-portals.name')</label><input id="name" name="name" maxlength="80" value="{{ old('name', $customer->name) }}" required>
        <p>@copy('pages.customer-portals.email'): {{ $customer->email }}</p>
        <button type="submit">@copy('pages.customer-portals.save-account')</button>
    </form>
    <form class="card" method="post" action="{{ route('customer.account.password') }}">
        @csrf @method('PUT')
        <h2>@copy('pages.customer-portals.change-password')</h2>
        <label for="current_password">@copy('pages.customer-portals.current-password')</label><input id="current_password" name="current_password" type="password" maxlength="256" autocomplete="current-password" required>
        <label for="password">@copy('pages.customer-portals.new-password')</label><input id="password" name="password" type="password" minlength="12" maxlength="256" autocomplete="new-password" required>
        <label for="password_confirmation">@copy('pages.customer-portals.confirm-password')</label><input id="password_confirmation" name="password_confirmation" type="password" minlength="12" maxlength="256" autocomplete="new-password" required>
        <button type="submit">@copy('pages.customer-portals.change-password')</button>
    </form>
@endsection
