@extends('aeris::layouts.app')
@section('title', \MM\Aeris\Support\Copy::text('pages.alerts.title'))
@section('content')
    <nav aria-label="@copy('pages.organizations.show.breadcrumb')"><a href="{{ route('organizations.index') }}">@copy('pages.organizations.show.organizations')</a> / <span aria-current="page">{{ $organization->name }}</span></nav>
    <h1>{{ $organization->name }}</h1>
    @include('aeris::organizations.navigation')
    @include('aeris::alerts.preferences', [
        'alertUser' => auth('web')->user(), 'alertOrganizationId' => $organization->id,
        'alertAction' => route('organizations.alerts.update', $organization),
    ])
    <p class="muted">@copy('pages.alerts.overlap') <a href="{{ route('management.security') }}">@copy('pages.alerts.account-preferences')</a></p>
@endsection
