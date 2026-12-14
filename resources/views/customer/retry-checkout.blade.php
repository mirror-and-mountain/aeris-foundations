@extends('aeris::layouts.customer')
@section('title', \MM\Aeris\Support\Copy::text('pages.customer-portals.order-retry'))
@section('content')
    <nav aria-label="@copy('pages.customer-portals.order-retry')">
        <a href="{{ route('customer.organizations.orders', $organization->id) }}">@copy('pages.customer-portals.back-orders')</a>
    </nav>
    <h1>@copy('pages.customer-portals.order-retry')</h1>
    <p>@copy('pages.customer-portals.order-retry-help')</p>
    @include('aeris::customer.partials.request-form')
@endsection
