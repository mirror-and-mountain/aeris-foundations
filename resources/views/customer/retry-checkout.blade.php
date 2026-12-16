@extends('aeris::layouts.customer')
@section('title', \MM\Aeris\Support\Copy::text('pages.customer-portals.order-retry'))
@section('content')
    <nav class="breadcrumb" aria-label="@copy('pages.organizations.show.breadcrumb')">
        <a href="{{ route('customer.organizations.index') }}">@copy('pages.organizations.show.organizations')</a> /
        <a href="{{ route('customer.organizations.show', $organization->id) }}">{{ $organization->name }}</a> /
        <a href="{{ route('customer.billing.show', $organization->id) }}#orders">@copy('pages.customer-portals.back-orders')</a> /
        <span aria-current="page">@copy('pages.customer-portals.order-retry')</span>
    </nav>
    <h1>@copy('pages.customer-portals.order-retry')</h1>
    <p>@copy('pages.customer-portals.order-retry-help')</p>
    @include('aeris::customer.partials.request-form')
@endsection
