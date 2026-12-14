@extends('aeris::layouts.customer')
@section('title', \MM\Aeris\Support\Copy::text('pages.alerts.title'))
@section('content')
    <nav class="mb-4" aria-label="@copy('pages.customer-portals.organizations')">
        <a href="{{ route('customer.organizations.show', $organization->id) }}">@copy('pages.alerts.customer-back')</a>
    </nav>
    <h1>{{ $organization->name }} — @copy('pages.alerts.title')</h1>
    @include('aeris::customer.organization.navigation')
    @include('aeris::customer.partials.alert-preferences')
@endsection
