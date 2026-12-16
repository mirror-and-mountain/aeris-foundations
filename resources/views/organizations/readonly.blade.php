@extends('aeris::layouts.app')
@section('title', $organization->name)
@section('content')
    <nav class="breadcrumb" aria-label="@copy('pages.organizations.show.breadcrumb')"><a href="{{ route('organizations.index') }}">@copy('pages.organizations.show.organizations')</a> / <span aria-current="page">{{ $organization->name }}</span></nav>
    <h1>{{ $organization->name }}</h1>
    @include('aeris::organizations.navigation')
    <p>@copy('pages.organizations.readonly.read-only-access')</p>
    <h2>@copy('pages.organizations.readonly.sites-and-environments')</h2>
    @include('aeris::sites.partials.organization-table', ['siteTableMode' => 'readonly', 'canManageInfrastructure' => false])
    <h2>@copy('pages.organizations.readonly.domains')</h2>
    <div class="card">
        @forelse ($domains as $domain)
            <p>{{ $domain->hostname }} — {{ $domain->verified_at ? \MM\Aeris\Support\Copy::text('pages.organizations.readonly.verified') : \MM\Aeris\Support\Copy::text('pages.organizations.readonly.unverified') }}</p>
        @empty
            <p>@copy('pages.organizations.readonly.no-domains-yet')</p>
        @endforelse
    </div>
@endsection
