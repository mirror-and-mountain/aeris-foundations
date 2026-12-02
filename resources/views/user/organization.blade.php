@extends('aeris::sites.layout')
@section('title', $organization->name)
@section('content')
    <nav aria-label="Breadcrumb"><a href="{{ route('user.home') }}">Your organizations</a> / <span aria-current="page">{{ $organization->name }}</span></nav>
    <h1>{{ $organization->name }}</h1>
    @if ($errors->any()) <div class="notice error" role="alert"><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div> @endif
    @if (in_array($organization->pivot->role, [\MM\Aeris\Enums\OrganizationRole::Owner, \MM\Aeris\Enums\OrganizationRole::Admin], true))
        <nav class="section-nav" aria-label="Organization sections">
            <a href="{{ route('user.organizations.members', $organization->id) }}">People and security</a>
            <a href="{{ route('user.organizations.domains', $organization->id) }}">Domains</a>
            @if ($organization->pivot->role === \MM\Aeris\Enums\OrganizationRole::Owner)
                <a href="{{ route('user.organizations.settings', $organization->id) }}">Settings</a>
            @endif
        </nav>
    @endif
    @if (in_array($organization->pivot->role, [\MM\Aeris\Enums\OrganizationRole::Owner, \MM\Aeris\Enums\OrganizationRole::Admin], true))
        <div class="dashboard-grid">
            <section class="card dashboard-stat"><div><h2>Sites</h2><p>{{ $sites->count() }} {{ $sites->count() === 1 ? 'site' : 'sites' }}</p></div><svg class="nav-icon" aria-hidden="true"><use href="#icon-sites"></use></svg></section>
            <section class="card dashboard-stat"><div><h2>People</h2><p>{{ $organization->users_count }} {{ $organization->users_count === 1 ? 'member' : 'members' }}</p><a href="{{ route('user.organizations.members', $organization->id) }}">Manage people</a></div><svg class="nav-icon" aria-hidden="true"><use href="#icon-users"></use></svg></section>
            <section class="card dashboard-stat"><div><h2>Domains</h2><p>{{ $organization->domains_count }} {{ $organization->domains_count === 1 ? 'domain' : 'domains' }}</p><a href="{{ route('user.organizations.domains', $organization->id) }}">Manage domains</a></div><svg class="nav-icon" aria-hidden="true"><use href="#icon-open-site"></use></svg></section>
        </div>
    @endif
    <h2>Sites and environments</h2>
    @if (config('aeris.user_site_provisioning_enabled'))
        <p class="muted">A running status does not confirm that a site's public address is reachable.</p>
    @endif
    @if (config('aeris.user_site_provisioning_enabled') && in_array($organization->pivot->role, [\MM\Aeris\Enums\OrganizationRole::Owner, \MM\Aeris\Enums\OrganizationRole::Admin], true))
        <p><a class="button" href="{{ route('user.organizations.sites.create', $organization->id) }}">Create a site</a></p>
    @endif
    @include('aeris::sites.organization-table', ['siteTableMode' => 'user', 'canManageInfrastructure' => false])
@endsection
