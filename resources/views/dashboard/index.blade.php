@extends('aeris::layouts.app')

@section('title', \MM\Aeris\Support\Copy::text('pages.dashboard.management-dashboard'))

@section('content')
    <h1>@copy('pages.dashboard.management-dashboard') @include('aeris::guides.trigger', ['guide' => 'dashboard.index.management-dashboard', 'title' => \MM\Aeris\Support\Copy::text('pages.dashboard.management-dashboard')])</h1>

    @if ($showSetup) @include('aeris::setup.introduction') @endif
    <div class="card-grid">
    @include('aeris::dashboard.workers-card')
    <section class="card">
        <h2>@copy('pages.dashboard.organizations')</h2>
        <p>{{ $organizationCount }} @copy('pages.dashboard.organizations-2') {{ $organizationSiteCount }} @copy('pages.dashboard.organization-owned-sites')</p>
        <a class="button button-secondary" href="{{ route('organizations.index') }}" wire:navigate>@copy('pages.dashboard.manage-organizations')</a>
    </section>

    @if (\MM\Aeris\Portal\Models\PortalSetting::current()->localSitesVisible())
    <section class="card">
        <h2>@copy('pages.dashboard.local-development') @include('aeris::guides.trigger', ['guide' => 'dashboard.index.local-development', 'title' => \MM\Aeris\Support\Copy::text('pages.dashboard.local-development')])</h2>

        <a class="button button-secondary" href="{{ route('sites.local') }}" wire:navigate>@copy('pages.dashboard.manage-local-sites')</a>
    </section>
    @endif
    </div>
    <x-aeris::cards name="dashboard" />
@endsection
