@php
    $userRecord = ! $localSite && $siteTableMode === 'user';
    $routePrefix = $localSite ? 'sites.environments' : ($userRecord ? 'user.organizations.sites.environments' : 'organizations.sites.environments');
    $routeParameters = $localSite ? ['site' => $site->id] : ['organization' => $organization->id, 'site' => $site->id];
    $canManageSites = $localSite || ($userRecord
        ? config('aeris.user_site_provisioning_enabled') && in_array($organization->pivot->role, [\MM\Aeris\Enums\OrganizationRole::Owner, \MM\Aeris\Enums\OrganizationRole::Admin], true)
        : in_array(auth('management')->user()->role, [\MM\Aeris\Enums\PortalRole::SuperAdmin, \MM\Aeris\Enums\PortalRole::OrganizationManager], true));
    $syncActive = $syncRuns->contains(fn ($run) => in_array($run->state, ['queued', 'running', 'unknown'], true));
@endphp
<nav aria-label="Breadcrumb"><a href="{{ $backUrl }}">{{ $localSite ? 'Sites' : $organization->name }}</a> / <span aria-current="page">{{ $site->title }}</span></nav>
@if (! empty($notice)) <p class="notice" role="status">{{ $notice }}</p> @endif
@if ($errors->any()) <div class="notice error" role="alert"><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div> @endif
<div class="site-record-header">
    <div><h1>{{ $site->title }}</h1><p class="muted">Manage this site's environments. Actions apply only to the environment selected below.</p></div>
</div>
<div class="environments-heading">
    <h2>Environments</h2>
    @if ($canManageSites && ! $syncActive && $site->environments->count() < 3)
        <a class="button" href="{{ route($routePrefix.'.create', $routeParameters) }}">Create an environment</a>
    @endif
</div>
<p class="muted">Status is the last recorded worker status. All environments stay on the site's assigned worker.</p>
@forelse ($site->environments as $environment)
    @include('aeris::sites.environment-card')
@empty
    <p>No environments yet.</p>
@endforelse
@include('aeris::sites.sync-policy')
