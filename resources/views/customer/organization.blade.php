@extends('aeris::layouts.customer')
@section('title', $organization->name)
@section('content')
    <nav class="breadcrumb" aria-label="@copy('pages.organizations.show.breadcrumb')">
        <a href="{{ route('customer.organizations.index') }}">@copy('pages.organizations.show.organizations')</a> /
        @if (request()->routeIs('customer.organizations.users', 'customer.legacy.organizations.users', 'customer.organizations.settings', 'customer.legacy.organizations.settings'))
            <a href="{{ route('customer.organizations.show', $organization->id) }}">{{ $organization->name }}</a> /
            <span aria-current="page">
                @if (request()->routeIs('customer.organizations.users', 'customer.legacy.organizations.users'))
                    @copy('pages.customer-portals.operator-users-tab')
                @else
                    @copy('pages.organizations.show.settings')
                @endif
            </span>
        @else
            <span aria-current="page">{{ $organization->name }}</span>
        @endif
    </nav>
    <h1>{{ $organization->name }}</h1>
    @include('aeris::customer.organization.navigation')
    @if (request()->routeIs('customer.organizations.users', 'customer.legacy.organizations.users'))
        @include('aeris::customer.organization.users')
    @elseif (request()->routeIs('customer.organizations.settings', 'customer.legacy.organizations.settings'))
        @include('aeris::customer.organization.settings')
    @else
        @include('aeris::customer.organization.overview')
    @endif
@endsection
