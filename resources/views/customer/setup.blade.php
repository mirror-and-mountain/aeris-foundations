@extends('aeris::layouts.customer')
@section('title', \MM\Aeris\Support\Copy::text('pages.customer-portals.order-setup'))
@section('content')
    <nav><a href="{{ route('customer.organizations.orders', $organization->id) }}">@copy('pages.customer-portals.back-orders')</a></nav>
    <h1>@copy('pages.customer-portals.order-setup')</h1>
    <h2>{{ $purchase->siteRequest->title }}</h2>
    @if ($purchase->siteRequest->paysByInvoice())
        <p>@copy('pages.customer-portals.order-setup-invoice-help')</p>
        @if (! $purchase->checkout_expires_at?->isFuture() || ! $purchase->hold_expires_at?->isFuture())
            <p class="notice warning">@copy('pages.customer-portals.order-setup-invoice-expired')</p>
        @endif
    @else
        <p>@copy('pages.customer-portals.order-setup-help')</p>
        @if (! $purchase->hold_expires_at?->isFuture())
            <p class="notice warning">@copy('pages.customer-portals.order-setup-expired')</p>
        @endif
    @endif
    <form class="card" method="post" action="{{ route('customer.checkout.setup.store', [$organization->id, $purchase->id]) }}">
        @csrf
        <label for="admin_user">@copy('pages.customer-portals.request-admin-user')</label>
        <input id="admin_user" name="admin_user" maxlength="60" value="{{ old('admin_user') }}" autocomplete="username" required>
        <label for="admin_email">@copy('pages.customer-portals.request-admin-email')</label>
        <input id="admin_email" name="admin_email" type="email" maxlength="254" value="{{ old('admin_email') }}" autocomplete="email" required>
        <label for="password">@copy('pages.customer-portals.request-password')</label>
        <input id="password" name="password" type="password" minlength="12" maxlength="256" autocomplete="new-password" required>
        <label for="password_confirmation">@copy('pages.customer-portals.request-password-confirmation')</label>
        <input id="password_confirmation" name="password_confirmation" type="password" minlength="12" maxlength="256" autocomplete="new-password" required>
        <button type="submit">@copy('pages.customer-portals.order-setup')</button>
    </form>
@endsection
