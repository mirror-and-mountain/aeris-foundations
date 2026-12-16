@extends('aeris::layouts.customer')
@section('title', \MM\Aeris\Support\Copy::text('pages.customer-portals.purchase-site'))
@section('content')
    <nav class="breadcrumb" aria-label="@copy('pages.organizations.show.breadcrumb')">
        <a href="{{ route('customer.organizations.index') }}">@copy('pages.organizations.show.organizations')</a> /
        <a href="{{ route('customer.organizations.show', $organization->id) }}">{{ $organization->name }}</a> /
        <a href="{{ route('customer.billing.show', $organization->id) }}#orders">@copy('pages.customer-portals.back-orders')</a> /
        <span aria-current="page">@copy('pages.customer-portals.purchase-site')</span>
    </nav>
    <h1>{{ $organization->name }}</h1>
    @include('aeris::customer.organization.navigation')
    @include('aeris::customer.partials.request-form')
@endsection
