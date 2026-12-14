@extends('aeris::layouts.customer')
@section('title', \MM\Aeris\Support\Copy::text('pages.customer-portals.request-site'))
@section('content')
    <nav class="mb-4" aria-label="@copy('pages.customer-portals.site-requests')">
        <a href="{{ route('customer.organizations.requests', $organization->id) }}">@copy('pages.customer-portals.back-requests')</a>
    </nav>
    <h1>{{ $organization->name }}</h1>
    @include('aeris::customer.organization.navigation')
    @include('aeris::customer.partials.request-form')
@endsection
