@extends('aeris::layouts.customer')
@section('title', \MM\Aeris\Support\Copy::text('pages.customer-portals.purchase-site'))
@section('content')
    <nav class="mb-4" aria-label="@copy('pages.customer-portals.orders')">
        <a href="{{ route('customer.organizations.orders', $organization->id) }}">@copy('pages.customer-portals.back-orders')</a>
    </nav>
    <h1>{{ $organization->name }}</h1>
    @include('aeris::customer.organization.navigation')
    @include('aeris::customer.partials.request-form')
@endsection
