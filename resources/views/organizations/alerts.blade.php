@extends('aeris::layouts.app')
@section('title', \MM\Aeris\Support\Copy::text('pages.organizations.show.mail'))
@section('content')
    <nav class="breadcrumb" aria-label="@copy('pages.organizations.show.breadcrumb')"><a href="{{ route('organizations.index') }}">@copy('pages.organizations.show.organizations')</a> / <span aria-current="page">{{ $organization->name }}</span></nav>
    <h1>{{ $organization->name }}</h1>
    @include('aeris::organizations.navigation')
    @if (auth('web')->user()->role !== \MM\Aeris\Enums\PortalRole::ViewOnly)
        @include('aeris::alerts.preferences', [
            'alertOrganizationId' => $organization->id,
            'alertAction' => route('organizations.alerts.update', $organization),
        ])
    @else
        <p class="notice">@copy('pages.alerts.operator-management-only')</p>
    @endif
@endsection
