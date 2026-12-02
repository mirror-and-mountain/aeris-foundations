@extends('aeris::sites.layout')

@section('title', 'Management dashboard')

@section('content')
    <h1>Management dashboard</h1>
    <p class="muted">An overview of your portal and local development.</p>
    @if ($showSetup) @include('aeris::management.setup-introduction') @endif
    <div class="dashboard-grid">
    <section class="card">
        <h2>Organizations</h2>
        <p>{{ $organizationCount }} organizations &middot; {{ $organizationSiteCount }} organization-owned sites</p>
        <a class="button button-secondary" href="{{ route('organizations.index') }}" wire:navigate>Manage organizations</a>
    </section>
    @if ($userCount !== null)
        <section class="card">
            <h2>Users</h2>
            <p>User accounts: {{ $userCount }}</p>
            <a class="button button-secondary" href="{{ route('management.users.index') }}">Manage users</a>
            @if ($unattachedUserCount)
                <p>{{ $unattachedUserCount }} users have no organization yet.</p>
            @endif
        </section>
    @endif
    @if (\MM\Aeris\Models\PortalSetting::current()->localSitesVisible())
    <section class="card">
        <h2>Local development</h2>
        <p>Local sites are separate from organization-owned sites.</p>
        <a class="button button-secondary" href="{{ route('sites.local') }}" wire:navigate>Manage local sites</a>
    </section>
    @endif
    </div>
@endsection
