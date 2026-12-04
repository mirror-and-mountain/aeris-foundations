@php
    $userRecord = ! $localSite && $siteTableMode === 'user';
    $routePrefix = $localSite ? 'sites.environments' : ($userRecord ? 'user.organizations.sites.environments' : 'organizations.sites.environments');
    $routeParameters = $localSite ? ['site' => $site->id] : ['organization' => $organization->id, 'site' => $site->id];
    $canManageSites = $localSite || ($userRecord
        ? config('aeris.user_site_provisioning_enabled') && in_array($organization->pivot->role, [\MM\Aeris\Enums\OrganizationRole::Owner, \MM\Aeris\Enums\OrganizationRole::Admin], true)
        : in_array(auth('management')->user()->role, [\MM\Aeris\Enums\PortalRole::SuperAdmin, \MM\Aeris\Enums\PortalRole::OrganizationManager], true));
    $syncActive = $syncRuns->contains(fn ($run) => in_array($run->state, ['queued', 'running', 'unknown'], true)
        || ($run->selection !== null && $run->state === 'failed' && $site->environments->contains('worker_action_pending', 'sync:'.$run->id)));
    $recoveryActive = $siteRecoveries->contains(fn ($run) => in_array($run->state, ['queued', 'running', 'unknown', 'failed'], true));
    $siteRoutePrefix = str_replace('.environments', '', $routePrefix);
    $canRecover = $localSite || ($userRecord
        ? in_array($organization->pivot->role, [\MM\Aeris\Enums\OrganizationRole::Owner, \MM\Aeris\Enums\OrganizationRole::Admin], true)
        : in_array(auth('management')->user()->role, [\MM\Aeris\Enums\PortalRole::SuperAdmin, \MM\Aeris\Enums\PortalRole::OrganizationManager], true));
@endphp
<div data-environment-list x-data="{
    timer: null, checking: false, dirty: false, changed: false, unavailable: false,
    snapshot(root) {
        return JSON.stringify(Array.from(root.querySelectorAll('[data-environment-status]'), element => [element.id, element.dataset.environmentStatus]))
    },
    async check() {
        if (document.hidden || this.checking || (this.changed && !this.$el.querySelector('[data-job-active], [data-recovery-active], [data-sync-active]'))) return
        this.checking = true
        try {
            const response = await fetch(window.location.href, { headers: { 'Accept': 'text/html' }, cache: 'no-store' })
            if (!response.ok || response.redirected) throw new Error('Status page request failed: ' + response.status)
            const page = new DOMParser().parseFromString(await response.text(), 'text/html')
            const latest = page.querySelector('[data-environment-list]')
            if (!latest) throw new Error('Status page is unavailable')
            this.unavailable = false
            window.aerisNotify({source: 'site-refresh', type: 'clear'})
            window.aerisRefreshNotices(page)
            const jobs = this.$el.querySelector('[data-site-jobs]')
            const updatedJobs = latest.querySelector('[data-site-jobs]')
            if (jobs &amp;&amp; updatedJobs &amp;&amp; jobs.innerHTML !== updatedJobs.innerHTML) jobs.replaceWith(document.importNode(updatedJobs, true))
            const recoveryStatus = this.$el.querySelector('[data-recovery-status]')
            const updatedRecovery = latest.querySelector('[data-recovery-status]')
            if (recoveryStatus &amp;&amp; updatedRecovery &amp;&amp; !recoveryStatus.querySelector('dialog[open]') &amp;&amp; !recoveryStatus.contains(document.activeElement)) recoveryStatus.replaceWith(document.importNode(updatedRecovery, true))
            const syncStatus = this.$el.querySelector('[data-sync-status]')
            const updatedSync = latest.querySelector('[data-sync-status]')
            if (syncStatus &amp;&amp; updatedSync &amp;&amp; !syncStatus.querySelector('dialog[open]') &amp;&amp; !syncStatus.contains(document.activeElement)) syncStatus.replaceWith(document.importNode(updatedSync, true))
            if (this.snapshot(this.$el) !== this.snapshot(latest)) {
                if (this.dirty || this.$el.querySelector('details[open], dialog[open]') || this.$el.contains(document.activeElement) && document.activeElement.matches('input, select, textarea, button')) {
                    this.changed = true
                    window.aerisNotify({source: 'site-changed', type: 'warning', message: @js(\MM\Aeris\Support\Copy::text('common.notices.refresh-ready')), reload: true})
                } else {
                    window.location.reload()
                }
            }
        } catch (error) {
            console.error('Automatic environment status refresh failed.', error)
            this.unavailable = true
            window.aerisNotify({source: 'site-refresh', type: 'error', message: @js(\MM\Aeris\Support\Copy::text('common.notices.refresh-unavailable'))})
        } finally {
            this.checking = false
        }
    },
    init() { this.timer = setInterval(() => this.check(), 10000) },
    destroy() { clearInterval(this.timer) }
}" x-on:input="dirty = true" x-on:change="dirty = true" x-on:submit="dirty = true">
<nav aria-label="@copy('sites.record-content.breadcrumb')"><a href="{{ $backUrl }}">{{ $localSite ? \MM\Aeris\Support\Copy::text('sites.record-content.sites') : $organization->name }}</a> / <span aria-current="page">{{ $site->title }}</span></nav>
@include('aeris::sites.operation-notices')
<div class="site-record-header">
    <div><h1>{{ $site->title }}</h1></div>
</div>
@include('aeris::sites.jobs')
@include('aeris::sites.recovery-status')
<div class="environments-heading environment-list-heading">
    <h2>@copy('sites.record-content.environments') @include('aeris::guides.trigger', ['guide' => 'sites.record-content.environments', 'title' => \MM\Aeris\Support\Copy::text('sites.record-content.guide.environments.heading')])</h2>
    @if ($canManageSites && ! $syncActive && ! $recoveryActive && $site->environments->count() < 3)
        <a class="button" href="{{ route($routePrefix.'.create', $routeParameters) }}">@copy('sites.record-content.create-an-environment')</a>
    @endif
</div>

@forelse ($site->environments as $environment)
    @include('aeris::sites.environment-card')
@empty
    <p>@copy('sites.record-content.no-environments-yet')</p>
@endforelse
@include('aeris::sites.environment-sync')
<section class="card" id="backups">
    <h2>@copy('sites.record-content.backups')</h2>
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
        <h2>@copy('sites.record-content.hosting-details') @include('aeris::guides.trigger', ['guide' => 'sites.record-content.hosting', 'title' => \MM\Aeris\Support\Copy::text('sites.record-content.guide.hosting.heading')])</h2>

        @foreach ($site->environments as $environment)
            @php($parameters = $routeParameters + ['environment' => $environment->id])
            <section>
                <h3>{{ config('aeris-copy.sites.record-content.environment-names.'.$environment->name, ucfirst($environment->name)) }}</h3>
                <dl class="site-record-details">
                    <dt>@copy('sites.record-content.worker')</dt><dd>{{ $environment->worker_connection_id ? ($environment->workerConnection?->name ?? \MM\Aeris\Support\Copy::text('sites.record-content.missing-connection')) : \MM\Aeris\Support\Copy::text('sites.record-content.no-worker-assigned') }}</dd>
                    <dt>@copy('sites.record-content.worker-id')</dt><dd><code>{{ $environment->worker_site_slug }}</code></dd>
                    @if ($environment->port)<dt>@copy('sites.record-content.worker-port')</dt><dd>{{ $environment->port }}</dd>@endif
                </dl>
                @if ($canManageSites)

                    <form method="post" action="{{ route($routePrefix.'.ssh.rotate', $parameters) }}">
                        @csrf
                        <button @disabled($syncActive || ! $environment->worker_claim_confirmed || $environment->worker_action_pending || $environment->worker_deletion_pending)>@copy('sites.record-content.rotate-automation-key')</button>
                    </form>
                @endif
            </section>
        @endforeach
    </section>
@endif
</div>
