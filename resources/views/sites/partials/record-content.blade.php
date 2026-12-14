@php
    $customerView ??= false;
    $routePrefix = $customerView ? 'customer.sites.environments' : ($localSite ? 'sites.environments' : 'organizations.sites.environments');
    $routeParameters = $localSite ? ['site' => $site->id] : ['organization' => $organization->id, 'site' => $site->id];
    $canManageSites = $customerView ? ($canManageSites ?? false)
        : $localSite || in_array(auth('web')->user()->role, [\MM\Aeris\Enums\PortalRole::SuperAdmin, \MM\Aeris\Enums\PortalRole::OrganizationManager], true);
    $syncActive = $syncRuns->contains(fn ($run) => in_array($run->state, ['queued', 'running', 'unknown'], true)
        || ($run->selection !== null && $run->state === 'failed' && $site->environments->contains('worker_action_pending', 'sync:'.$run->id)));
    $recoveryActive = $siteRecoveries->contains(fn ($run) => in_array($run->state, ['queued', 'running', 'unknown', 'failed'], true));
    $siteRoutePrefix = str_replace('.environments', '', $routePrefix);
    $canRecover = $canManageSites && ! $customerView;
    $activeRuntimeRuns = $runtimeRuns->filter(fn ($run) => $site->environments->contains('worker_action_pending', 'runtime:'.$run->id));
    $siteIssues = app(\MM\Aeris\Sites\Services\EnvironmentIssues::class)->forSite($site, [
        'recoveries' => $siteRecoveries, 'syncRuns' => $syncRuns, 'backups' => $siteBackups,
        'runtimeRuns' => $activeRuntimeRuns, 'routes' => $managedRoutes->flatten(1),
    ], $customerView);
@endphp
<div data-environment-list x-data="{
    timer: null, checking: false, dirty: false, changed: false, unavailable: false,
    snapshot(root) {
        return JSON.stringify(Array.from(root.querySelectorAll('[data-environment-status]'), element => [element.id, element.dataset.environmentStatus]))
    },
    async check() {
        if (document.hidden || this.checking || (this.changed && !this.$el.querySelector('[data-job-active], [data-recovery-active], [data-sync-active], [data-runtime-active]'))) return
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
            const queueHealth = this.$el.querySelector('[data-queue-health]')
            const updatedQueueHealth = latest.querySelector('[data-queue-health]')
            if (queueHealth &amp;&amp; updatedQueueHealth &amp;&amp; queueHealth.innerHTML !== updatedQueueHealth.innerHTML) queueHealth.replaceWith(document.importNode(updatedQueueHealth, true))
            const jobs = this.$el.querySelector('[data-site-jobs]')
            const updatedJobs = latest.querySelector('[data-site-jobs]')
            if (jobs &amp;&amp; updatedJobs &amp;&amp; jobs.innerHTML !== updatedJobs.innerHTML) jobs.replaceWith(document.importNode(updatedJobs, true))
            const issues = this.$el.querySelector('[data-site-issues]')
            const updatedIssues = latest.querySelector('[data-site-issues]')
            if (issues &amp;&amp; updatedIssues &amp;&amp; !issues.querySelector('dialog[open], details[open]') &amp;&amp; !issues.contains(document.activeElement) &amp;&amp; issues.innerHTML !== updatedIssues.innerHTML) issues.replaceWith(document.importNode(updatedIssues, true))
            const recoveryStatus = this.$el.querySelector('[data-recovery-status]')
            const updatedRecovery = latest.querySelector('[data-recovery-status]')
            if (recoveryStatus &amp;&amp; updatedRecovery &amp;&amp; !recoveryStatus.querySelector('dialog[open]') &amp;&amp; !recoveryStatus.contains(document.activeElement) &amp;&amp; !(this.dirty &amp;&amp; recoveryStatus.querySelector('[data-seed-credentials]'))) recoveryStatus.replaceWith(document.importNode(updatedRecovery, true))
            const syncStatus = this.$el.querySelector('[data-sync-status]')
            const updatedSync = latest.querySelector('[data-sync-status]')
            if (syncStatus &amp;&amp; updatedSync &amp;&amp; !syncStatus.querySelector('dialog[open]') &amp;&amp; !syncStatus.contains(document.activeElement)) syncStatus.replaceWith(document.importNode(updatedSync, true))
            const runtimeStatus = this.$el.querySelector('[data-runtime-status]')
            const updatedRuntimeStatus = latest.querySelector('[data-runtime-status]')
            if (runtimeStatus &amp;&amp; updatedRuntimeStatus &amp;&amp; !runtimeStatus.contains(document.activeElement) &amp;&amp; !(this.dirty &amp;&amp; runtimeStatus.querySelector('input'))) runtimeStatus.replaceWith(document.importNode(updatedRuntimeStatus, true))
            if (this.snapshot(this.$el) !== this.snapshot(latest)) {
                if (this.dirty || this.$el.querySelector('details[open]:not(.site-issue-detail), dialog[open]') || this.$el.contains(document.activeElement) && document.activeElement.matches('input, select, textarea, button')) {
                    this.changed = true
                    window.aerisNotify({source: 'site-changed', type: 'warning', message: @js(\MM\Aeris\Support\Copy::text('pages.shared.notices.refresh-ready')), reload: true})
                } else {
                    window.location.reload()
                }
            }
        } catch (error) {
            console.error('Automatic environment status refresh failed.', error)
            this.unavailable = true
            window.aerisNotify({source: 'site-refresh', type: 'error', message: @js(\MM\Aeris\Support\Copy::text('pages.shared.notices.refresh-unavailable'))})
        } finally {
            this.checking = false
        }
    },
    init() { this.timer = setInterval(() => this.check(), 10000) },
    destroy() { clearInterval(this.timer) }
}" x-on:input="dirty = true" x-on:change="dirty = true" x-on:submit="dirty = true">
<nav class="breadcrumb" aria-label="@copy('pages.sites.show.content.breadcrumb')"><a href="{{ $backUrl }}">{{ $localSite ? \MM\Aeris\Support\Copy::text('pages.sites.show.content.sites') : $organization->name }}</a> / <span aria-current="page">{{ $site->title }}</span></nav>
@include('aeris::sites.partials.operation-notices')
@unless ($customerView)
    @include('aeris::sites.partials.queue-health')
@endunless
<div class="site-record-header">
    <div><h1>{{ $site->title }}</h1></div>
</div>
@include($customerView ? 'aeris::customer.partials.site-issues' : 'aeris::sites.partials.issues')
@include('aeris::sites.partials.jobs')
@unless ($customerView)
    @include('aeris::sites.partials.runtime-status')
@endunless
@include('aeris::sites.partials.recovery-status')
<div class="environments-heading">
    <h2>@copy('pages.sites.show.content.environments') @include('aeris::guides.trigger', ['guide' => 'sites.partials.record-content.environments', 'title' => \MM\Aeris\Support\Copy::text('guides.site-environments.overview.environments.heading')])</h2>
    @if ($canManageSites && ! $customerView && ! $syncActive && ! $recoveryActive && collect($site->entitledEnvironments())->diff($site->environments->pluck('name'))->isNotEmpty())
        <a class="button" href="{{ route($routePrefix.'.create', $routeParameters) }}">@copy('pages.sites.show.content.create-an-environment')</a>
    @endif
</div>

@forelse ($site->environments as $environment)
    @include('aeris::environments.card')
@empty
    <p>@copy('pages.sites.show.content.no-environments-yet')</p>
@endforelse
@include('aeris::environments.sync')
<section class="card" id="backups">
    <div class="card-header">
        <h2>@copy('pages.sites.show.content.backups')</h2>
        @if ($canManageSites && ! $customerView)
            <div x-data="{ busy: false }" x-init="@if ($errors->has('backup_location')) $nextTick(() => $refs.backupLocation.showModal()) @endif">
                <button type="button" class="button-secondary" x-on:click="$refs.backupLocation.showModal()">@copy('forms.sites.backup-location.open')</button>
                <x-aeris::modal class="dialog-sm" x-ref="backupLocation" aria-labelledby="backup-location-heading" x-on:keydown.escape.capture.stop.prevent="if (!busy) $refs.backupLocation.close()">
                    <div class="dialog-header"><h3 id="backup-location-heading">@copy('forms.sites.backup-location.label')</h3></div>
                    <form method="post" action="{{ route($siteRoutePrefix.'.backup-location.update', $routeParameters) }}" x-on:submit="if (busy) $event.preventDefault(); else busy = true">
                        @csrf
                        @method('PUT')
                        @include('aeris::sites.partials.backup-location-select', ['selectedBackupLocation' => $site->backup_location])
                        @error('backup_location')<p class="field-error">{{ $message }}</p>@enderror
                        <div class="dialog-actions"><button type="button" class="button-secondary" x-on:click="$refs.backupLocation.close()" :disabled="busy">@copy('forms.sites.backup-location.cancel')</button><button type="submit" :disabled="busy">@copy('forms.sites.backup-location.save')</button></div>
                    </form>
                </x-aeris::modal>
            </div>
        @endif
    </div>
    @include('aeris::backups.table', [
        'backups' => $siteBackups, 'tableId' => 'site-'.$site->id, 'localFilters' => true,
        'canDeleteBackups' => ! $recoveryActive && $canManageSites,
        'deleteRoute' => str_replace('.environments', '', $routePrefix).'.backups.destroy',
        'deleteParameters' => $routeParameters,
        'restoreRoute' => $siteRoutePrefix.'.backups.restore',
        'customerTable' => $customerView,
        'cancelTransferRoute' => ! $customerView && auth('web')->user()?->role === \MM\Aeris\Enums\PortalRole::SuperAdmin
            && \MM\Aeris\Sites\Services\EnvironmentIssues::transferCancellationAvailable() ? $siteRoutePrefix.'.backups.cancel-transfer' : null,
        'restoreEnvironments' => $site->environments->filter(fn ($target) => $target->status === 'ready' && $target->worker_claim_confirmed && ! $target->worker_action_pending && ! $target->worker_deletion_pending),
    ])
</section>
@include('aeris::sites.partials.plan-details')
@if ($site->environments->isNotEmpty() && ! $customerView)
    <section class="card">
        <h2 id="hosting-details-heading">@copy('pages.sites.show.content.hosting-details') @include('aeris::guides.trigger', ['guide' => 'sites.partials.record-content.hosting', 'title' => \MM\Aeris\Support\Copy::text('guides.site-environments.overview.hosting.heading')])</h2>
        <div class="table-scroll">
            <table class="data-table" aria-labelledby="hosting-details-heading">
                <thead>
                    <tr>
                        <th scope="col">@copy('pages.sites.show.content.environment-type')</th>
                        <th scope="col">@copy('pages.sites.show.content.worker')</th>
                        <th scope="col">@copy('pages.sites.show.content.worker-id')</th>
                        <th scope="col">@copy('pages.sites.show.content.worker-port')</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($site->environments as $environment)
                        <tr>
                            <th scope="row">{{ config('aeris-copy.pages.sites.show.content.environment-names.'.$environment->name, ucfirst($environment->name)) }}</th>
                            <td>{{ $environment->worker_connection_id ? ($environment->workerConnection?->name ?? \MM\Aeris\Support\Copy::text('pages.sites.show.content.missing-connection')) : \MM\Aeris\Support\Copy::text('pages.sites.show.content.no-worker-assigned') }}</td>
                            <td><code>{{ $environment->worker_site_slug ?? '—' }}</code></td>
                            <td>{{ $environment->port ?? '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>
@endif
</div>
