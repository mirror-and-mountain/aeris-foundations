@php
    $userRecord = ! $localSite && $siteTableMode === 'user';
    $routePrefix = $localSite ? 'sites.environments' : ($userRecord ? 'user.organizations.sites.environments' : 'organizations.sites.environments');
    $routeParameters = $localSite ? ['site' => $site->id] : ['organization' => $organization->id, 'site' => $site->id];
    $canManageSites = $localSite || ($userRecord
        ? config('aeris.user_site_provisioning_enabled') && in_array($organization->pivot->role, [\MM\Aeris\Enums\OrganizationRole::Owner, \MM\Aeris\Enums\OrganizationRole::Admin], true)
        : in_array(auth('management')->user()->role, [\MM\Aeris\Enums\PortalRole::SuperAdmin, \MM\Aeris\Enums\PortalRole::OrganizationManager], true));
    $syncActive = $syncRuns->contains(fn ($run) => in_array($run->state, ['queued', 'running', 'unknown'], true));
    $recoveryActive = $siteRecoveries->contains(fn ($run) => in_array($run->state, ['queued', 'running', 'unknown', 'failed'], true));
    $siteRoutePrefix = str_replace('.environments', '', $routePrefix);
    $canRecover = $localSite || ($userRecord
        ? in_array($organization->pivot->role, [\MM\Aeris\Enums\OrganizationRole::Owner, \MM\Aeris\Enums\OrganizationRole::Admin], true)
        : in_array(auth('management')->user()->role, [\MM\Aeris\Enums\PortalRole::SuperAdmin, \MM\Aeris\Enums\PortalRole::OrganizationManager], true));
@endphp
<div data-environment-list x-data="{
    timer: null, checking: false, dirty: false, changed: false, unavailable: false, dismissedIssues: [],
    snapshot(root) {
        return JSON.stringify(Array.from(root.querySelectorAll('[data-environment-status]'), element => [element.id, element.dataset.environmentStatus]))
    },
    async check() {
        if (document.hidden || this.checking || (this.changed && !this.$el.querySelector('[data-backup-active], [data-recovery-active]'))) return
        this.checking = true
        try {
            const response = await fetch(window.location.href, { headers: { 'Accept': 'text/html' }, cache: 'no-store' })
            if (!response.ok || response.redirected) throw new Error('Status page request failed: ' + response.status)
            const page = new DOMParser().parseFromString(await response.text(), 'text/html')
            const latest = page.querySelector('[data-environment-list]')
            if (!latest) throw new Error('Status page is unavailable')
            this.unavailable = false
            const notices = this.$el.querySelector('[data-operation-notices]')
            const updatedNotices = latest.querySelector('[data-operation-notices]')
            if (notices &amp;&amp; updatedNotices) notices.replaceWith(document.importNode(updatedNotices, true))
            for (const status of this.$el.querySelectorAll('[data-backup-status]')) {
                const updated = latest.querySelector(`[data-backup-status='${status.dataset.backupStatus}']`)
                if (updated) status.replaceWith(document.importNode(updated, true))
            }
            const recoveryStatus = this.$el.querySelector('[data-recovery-status]')
            const updatedRecovery = latest.querySelector('[data-recovery-status]')
            if (recoveryStatus &amp;&amp; updatedRecovery &amp;&amp; !recoveryStatus.querySelector('dialog[open]') &amp;&amp; !recoveryStatus.contains(document.activeElement)) recoveryStatus.replaceWith(document.importNode(updatedRecovery, true))
            if (this.snapshot(this.$el) !== this.snapshot(latest)) {
                if (this.dirty || this.$el.querySelector('details[open], dialog[open]') || this.$el.contains(document.activeElement) && document.activeElement.matches('input, select, textarea, button')) {
                    this.changed = true
                } else {
                    window.location.reload()
                }
            }
        } catch (error) {
            console.error('Automatic environment status refresh failed.', error)
            this.unavailable = true
        } finally {
            this.checking = false
        }
    },
    init() { this.timer = setInterval(() => this.check(), 10000) },
    destroy() { clearInterval(this.timer) }
}" x-on:input="dirty = true" x-on:change="dirty = true" x-on:submit="dirty = true">
<nav aria-label="Breadcrumb"><a href="{{ $backUrl }}">{{ $localSite ? 'Sites' : $organization->name }}</a> / <span aria-current="page">{{ $site->title }}</span></nav>
@if (! empty($notice)) <p class="notice" role="status">{{ $notice }}</p> @endif
@include('aeris::sites.operation-notices')
<p class="notice" x-cloak x-show="changed" role="status">Environment status changed. <a href="{{ url()->current() }}">Reload this page</a> when you are ready; unsaved changes will be lost.</p>
<p class="notice error" x-cloak x-show="unavailable" role="status">Automatic status refresh is unavailable. Reload the page to try again.</p>
<div class="site-record-header">
    <div><h1>{{ $site->title }}</h1><p class="muted">Manage this site's environments. Actions apply only to the environment selected below.</p></div>
</div>
@include('aeris::sites.recovery-status')
<div class="environments-heading">
    <h2>Environments</h2>
    @if ($canManageSites && ! $syncActive && ! $recoveryActive && $site->environments->count() < 3)
        <a class="button" href="{{ route($routePrefix.'.create', $routeParameters) }}">Create an environment</a>
    @endif
</div>
<p class="muted">{{ $userRecord ? 'Status shows the last recorded state of each environment.' : "Status is the last recorded worker status. All environments stay on the site's assigned worker." }}</p>
@forelse ($site->environments as $environment)
    @include('aeris::sites.environment-card')
@empty
    <p>No environments yet.</p>
@endforelse
<section class="card" id="backups">
    <h2>Backups</h2>
    @include('aeris::backups.table', [
        'backups' => $siteBackups, 'tableId' => 'site-'.$site->id, 'localFilters' => true, 'userArea' => $userRecord,
        'canDeleteBackups' => ! $recoveryActive && ($localSite || ($userRecord
            ? in_array($organization->pivot->role, [\MM\Aeris\Enums\OrganizationRole::Owner, \MM\Aeris\Enums\OrganizationRole::Admin], true)
            : in_array(auth('management')->user()->role, [\MM\Aeris\Enums\PortalRole::SuperAdmin, \MM\Aeris\Enums\PortalRole::OrganizationManager], true))),
        'deleteRoute' => str_replace('.environments', '', $routePrefix).'.backups.destroy',
        'deleteParameters' => $routeParameters,
        'restoreRoute' => $siteRoutePrefix.'.backups.restore',
        'restoreEnvironments' => $site->environments->filter(fn ($target) => $target->status === 'ready' && $target->worker_claim_confirmed && ! $target->worker_action_pending && ! $target->worker_deletion_pending),
    ])
</section>
@if (! $userRecord && $site->environments->isNotEmpty())
    <section class="card">
        <h2>Hosting details</h2>
        <p class="muted">Worker and managed routing information for each environment.</p>
        @foreach ($site->environments as $environment)
            @php($parameters = $routeParameters + ['environment' => $environment->id])
            <section>
                <h3>{{ ucfirst($environment->name) }}</h3>
                <dl class="site-record-details">
                    <dt>Worker</dt><dd>{{ $environment->worker_connection_id ? ($environment->workerConnection?->name ?? 'Missing connection') : 'No worker assigned' }}</dd>
                    <dt>Worker ID</dt><dd><code>{{ $environment->worker_site_slug }}</code></dd>
                    @if ($environment->port)<dt>Worker port</dt><dd>{{ $environment->port }}</dd>@endif
                </dl>
                @if ($canManageSites)
                    <p>The portal manages an automation key for synchronization. Rotation preserves the current SSH access state and does not change personal keys.</p>
                    <form method="post" action="{{ route($routePrefix.'.ssh.rotate', $parameters) }}">
                        @csrf
                        <button @disabled($syncActive || ! $environment->worker_claim_confirmed || $environment->worker_action_pending || $environment->worker_deletion_pending)>Rotate automation key</button>
                    </form>
                @endif
                @forelse ($managedRoutes->get($environment->id, collect()) as $managedRoute)
                    <details>
                        <summary>Managed vanity route: {{ $managedRoute->hostname }} ({{ $managedRoute->state }})</summary>
                        @if ($managedRoute->error)<p class="notice error">{{ $managedRoute->error }}</p>@endif
                        @if ($canManageSites)
                            <p>Repair restores the managed tunnel route and its DNS record if missing. It does not check public reachability or change the WordPress address.</p>
                            <form method="post" action="{{ route($routePrefix.'.routes.reconcile', $parameters) }}">@csrf<button>Repair site routing</button></form>
                            <form method="post" action="{{ route($routePrefix.'.routes.remove', $parameters) }}">
                                @csrf @method('DELETE')
                                <p>Removing this route stops this hostname serving the site. Switch to another address first. A prepared custom domain must be removed before its vanity origin can be removed.</p>
                                <label>Type {{ $managedRoute->hostname }} to remove owned DNS and ingress<input name="confirmation" required></label>
                                <button class="button button-danger">Remove vanity route</button>
                            </form>
                        @endif
                    </details>
                @empty
                    <p class="muted">No managed vanity route.</p>
                @endforelse
            </section>
        @endforeach
    </section>
@endif
@include('aeris::sites.sync-policy')
</div>
