@extends('aeris::layouts.customer')
@section('title', \MM\Aeris\Support\Copy::text('pages.customer-portals.create-organization'))
@section('content')
    <nav class="breadcrumb" aria-label="@copy('pages.organizations.show.breadcrumb')">
        <a href="{{ route('customer.organizations.index') }}" wire:navigate>@copy('pages.customer-portals.organizations')</a> /
        <span aria-current="page">@copy('pages.customer-portals.create-organization')</span>
    </nav>
    <h1>@copy('pages.customer-portals.create-organization')</h1>
    <form class="card" method="post" action="{{ route('customer.organizations.store') }}">
        @csrf
        <label for="name">@copy('pages.customer-portals.name')</label><input id="name" name="name" maxlength="100" value="{{ old('name') }}" required>
        <fieldset>
            <legend>@copy('pages.customer-portals.billing-contact')</legend>
            <p class="muted">@copy('pages.customer-portals.create-organization-billing-help')</p>
            <label for="billing_name">@copy('pages.customer-portals.billing-name')</label>
            <input id="billing_name" name="billing_name" maxlength="100" autocomplete="name" value="{{ old('billing_name', auth('customer')->user()->name) }}" required>
            <label for="billing_email">@copy('pages.customer-portals.billing-email')</label>
            <input id="billing_email" name="billing_email" type="email" maxlength="254" autocomplete="email" value="{{ old('billing_email', auth('customer')->user()->email) }}" required>
        </fieldset>
        <button type="submit">@copy('pages.customer-portals.create-organization')</button>
    </form>
@endsection
