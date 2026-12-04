@extends('aeris::sites.layout')

@section('title', \MM\Aeris\Support\Copy::text('management.dashboard.management-dashboard'))

@section('content')
    <h1>@copy('management.dashboard.management-dashboard') @include('aeris::guides.trigger', ['guide' => 'management.dashboard.management-dashboard', 'title' => \MM\Aeris\Support\Copy::text('management.dashboard.management-dashboard')])</h1>

    @if ($showSetup) @include('aeris::management.setup-introduction') @endif
    <div class="dashboard-grid">
    @include('aeris::management.workers-card')
    <section class="card">
        <h2>@copy('management.dashboard.organizations')</h2>
        <p>{{ $organizationCount }} @copy('management.dashboard.organizations-2') {{ $organizationSiteCount }} @copy('management.dashboard.organization-owned-sites')</p>
        <a class="button button-secondary" href="{{ route('organizations.index') }}" wire:navigate>@copy('management.dashboard.manage-organizations')</a>
    </section>
    @if ($userCount !== null)
        <section class="card">
            <h2>@copy('management.dashboard.users')</h2>
            <p>@copy('management.dashboard.user-accounts') {{ $userCount }}</p>
            <a class="button button-secondary" href="{{ route('management.users.index') }}">@copy('management.dashboard.manage-users')</a>
            @if ($unattachedUserCount)
                <p>{{ $unattachedUserCount }} @copy('management.dashboard.users-have-no-organization-yet')</p>
            @endif
        </section>
    @endif
    @if (\MM\Aeris\Models\PortalSetting::current()->localSitesVisible())
    <section class="card">
        <h2>@copy('management.dashboard.local-development') @include('aeris::guides.trigger', ['guide' => 'management.dashboard.local-development', 'title' => \MM\Aeris\Support\Copy::text('management.dashboard.local-development')])</h2>

        <a class="button button-secondary" href="{{ route('sites.local') }}" wire:navigate>@copy('management.dashboard.manage-local-sites')</a>
    </section>
    @endif
    </div>
@endsection
