@extends('aeris::sites.layout')
@section('title', $organization->name)
@section('content')
    <nav aria-label="@copy('user.organization.breadcrumb')"><a href="{{ route('user.home') }}">@copy('user.organization.your-organizations')</a> / <span aria-current="page">{{ $organization->name }}</span></nav>
    <h1>{{ $organization->name }}</h1>
    @if (in_array($organization->pivot->role, [\MM\Aeris\Enums\OrganizationRole::Owner, \MM\Aeris\Enums\OrganizationRole::Admin], true))
        <nav class="section-nav" aria-label="@copy('user.organization.organization-sections')">
            <a href="{{ route('user.organizations.members', $organization->id) }}">@copy('user.organization.people-and-security')</a>
            <a href="{{ route('user.organizations.domains', $organization->id) }}">@copy('user.organization.domains')</a>
            @if ($organization->pivot->role === \MM\Aeris\Enums\OrganizationRole::Owner)
                <a href="{{ route('user.organizations.settings', $organization->id) }}">@copy('user.organization.settings')</a>
            @endif
        </nav>
    @endif
    @if (in_array($organization->pivot->role, [\MM\Aeris\Enums\OrganizationRole::Owner, \MM\Aeris\Enums\OrganizationRole::Admin], true))
        <div class="dashboard-grid">
            <section class="card dashboard-stat"><div><h2>@copy('user.organization.sites')</h2><p>{{ $sites->count() }} {{ $sites->count() === 1 ? \MM\Aeris\Support\Copy::text('user.organization.site') : \MM\Aeris\Support\Copy::text('user.organization.sites-2') }}</p></div><svg class="nav-icon" aria-hidden="true"><use href="#icon-sites"></use></svg></section>
            <section class="card dashboard-stat"><div><h2>@copy('user.organization.people')</h2><p>{{ $organization->users_count }} {{ $organization->users_count === 1 ? \MM\Aeris\Support\Copy::text('user.organization.member') : \MM\Aeris\Support\Copy::text('user.organization.members') }}</p><a href="{{ route('user.organizations.members', $organization->id) }}">@copy('user.organization.manage-people')</a></div><svg class="nav-icon" aria-hidden="true"><use href="#icon-users"></use></svg></section>
            <section class="card dashboard-stat"><div><h2>@copy('user.organization.domains')</h2><p>{{ $organization->domains_count }} {{ $organization->domains_count === 1 ? \MM\Aeris\Support\Copy::text('user.organization.domain') : \MM\Aeris\Support\Copy::text('user.organization.domains-2') }}</p><a href="{{ route('user.organizations.domains', $organization->id) }}">@copy('user.organization.manage-domains')</a></div><svg class="nav-icon" aria-hidden="true"><use href="#icon-open-site"></use></svg></section>
        </div>
    @endif
    <h2>@copy('user.organization.sites-and-environments') @include('aeris::guides.trigger', ['guide' => 'user.organization.sites-and-environments', 'title' => \MM\Aeris\Support\Copy::text('user.organization.sites-and-environments')])</h2>
    @if (config('aeris.user_site_provisioning_enabled'))

    @endif
    @if (config('aeris.user_site_provisioning_enabled') && in_array($organization->pivot->role, [\MM\Aeris\Enums\OrganizationRole::Owner, \MM\Aeris\Enums\OrganizationRole::Admin], true))
        <p><a class="button" href="{{ route('user.organizations.sites.create', $organization->id) }}">@copy('user.organization.create-a-site')</a></p>
    @endif
    @include('aeris::sites.organization-table', ['siteTableMode' => 'user', 'canManageInfrastructure' => false])
@endsection
