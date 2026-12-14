@extends('aeris::layouts.customer')
@section('title', $organization->name)
@section('content')
    <nav aria-label="@copy('pages.organizations.show.breadcrumb')"><a href="{{ route('customer.organizations.index') }}">@copy('pages.organizations.show.organizations')</a> / <span aria-current="page">{{ $organization->name }}</span></nav>
    <h1>{{ $organization->name }}</h1>
    @include('aeris::customer.organization.navigation')
    @if (request()->routeIs('customer.organizations.users', 'customer.legacy.organizations.users'))
        @include('aeris::customer.organization.users')
    @elseif (request()->routeIs('customer.organizations.requests', 'customer.legacy.organizations.requests'))
        @include('aeris::customer.organization.purchasing')
    @elseif (request()->routeIs('customer.organizations.orders', 'customer.legacy.organizations.orders'))
        @include('aeris::customer.organization.orders')
    @elseif (request()->routeIs('customer.organizations.settings', 'customer.legacy.organizations.settings'))
        @include('aeris::customer.organization.settings')
    @else
        @include('aeris::customer.organization.overview')
    @endif
@endsection
