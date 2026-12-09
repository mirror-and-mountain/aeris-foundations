@php
    $routePrefix = $localSite ? 'sites.environments' : 'organizations.sites.environments';
    $routeParameters = $localSite ? ['site' => $site->id] : ['organization' => $organization->id, 'site' => $site->id];
    $canManageSites = $localSite || in_array(auth('web')->user()->role, [\MM\Aeris\Enums\PortalRole::SuperAdmin, \MM\Aeris\Enums\PortalRole::OrganizationManager], true);
    $syncActive = $syncRuns->contains(fn ($run) => in_array($run->state, ['queued', 'running', 'unknown'], true)
        || ($run->selection !== null && $run->state === 'failed' && $site->environments->contains('worker_action_pending', 'sync:'.$run->id)));
    $recoveryActive = $siteRecoveries->contains(fn ($run) => in_array($run->state, ['queued', 'running', 'unknown', 'failed'], true));
    $siteRoutePrefix = str_replace('.environments', '', $routePrefix);
    $canRecover = $canManageSites;
    $activeRuntimeRuns = $runtimeRuns->filter(fn ($run) => $site->environments->contains('worker_action_pending', 'runtime:'.$run->id));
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
            const review = this.$el.querySelector('[data-operation-review]')
            const updatedReview = latest.querySelector('[data-operation-review]')
            if (review &amp;&amp; updatedReview &amp;&amp; !review.querySelector('dialog[open]') &amp;&amp; !review.contains(document.activeElement) &amp;&amp; review.innerHTML !== updatedReview.innerHTML) {
                const replacement = document.importNode(updatedReview, true)
                const previousDetails = review.querySelector('.operation-review-details')
                const nextDetails = replacement.querySelector('.operation-review-details')
                if (previousDetails &amp;&amp; nextDetails &amp;&amp; previousDetails.dataset.needsReview === nextDetails.dataset.needsReview) nextDetails.open = previousDetails.open
                review.replaceWith(replacement)
            }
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
                if (this.dirty || this.$el.querySelector('details[open]:not(.operation-review-details), dialog[open]') || this.$el.contains(document.activeElement) && document.activeElement.matches('input, select, textarea, button')) {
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
@include('aeris::sites.partials.queue-health')
<div class="site-record-header">
    <div><h1>{{ $site->title }}</h1></div>
</div>
@include('aeris::sites.partials.jobs')
@include('aeris::sites.partials.operation-review')
@include('aeris::sites.partials.runtime-status')
@include('aeris::sites.partials.recovery-status')
<div class="environments-heading">
    <h2>@copy('pages.sites.show.content.environments') @include('aeris::guides.trigger', ['guide' => 'sites.partials.record-content.environments', 'title' => \MM\Aeris\Support\Copy::text('guides.site-environments.overview.environments.heading')])</h2>
    @if ($canManageSites && ! $syncActive && ! $recoveryActive && $site->environments->count() < 3)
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
    <h2>@copy('pages.sites.show.content.backups')</h2>
    @include('aeris::backups.table', [
        'backups' => $siteBackups, 'tableId' => 'site-'.$site->id, 'localFilters' => true,
        'canDeleteBackups' => ! $recoveryActive && $canManageSites,
        'deleteRoute' => str_replace('.environments', '', $routePrefix).'.backups.destroy',
        'deleteParameters' => $routeParameters,
        'restoreRoute' => $siteRoutePrefix.'.backups.restore',
        'restoreEnvironments' => $site->environments->filter(fn ($target) => $target->status === 'ready' && $target->worker_claim_confirmed && ! $target->worker_action_pending && ! $target->worker_deletion_pending),
    ])
</section>
@if ($site->environments->isNotEmpty())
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
                        @if ($canManageSites)<th scope="col">@copy('pages.sites.show.content.actions')</th>@endif
                    </tr>
                </thead>
                <tbody>
                    @foreach ($site->environments as $environment)
                        @php
                            $parameters = $routeParameters + ['environment' => $environment->id];
                            $environmentLabel = config('aeris-copy.pages.sites.show.content.environment-names.'.$environment->name, ucfirst($environment->name));
                        @endphp
                        <tr>
                            <th scope="row">{{ $environmentLabel }}</th>
                            <td>{{ $environment->worker_connection_id ? ($environment->workerConnection?->name ?? \MM\Aeris\Support\Copy::text('pages.sites.show.content.missing-connection')) : \MM\Aeris\Support\Copy::text('pages.sites.show.content.no-worker-assigned') }}</td>
                            <td><code>{{ $environment->worker_site_slug ?? '—' }}</code></td>
                            <td>{{ $environment->port ?? '—' }}</td>
                            @if ($canManageSites)
                                <td>
                                    <div class="action-bar">
                                        <form method="post" action="{{ route($routePrefix.'.ssh.rotate', $parameters) }}">
                                            @csrf
                                            <button type="submit" class="button-secondary" aria-label="@copy('pages.sites.show.content.rotate-automation-key-label', ['environment' => $environmentLabel])" @disabled($syncActive || ! $environment->worker_claim_confirmed || $environment->worker_action_pending || $environment->worker_deletion_pending)>@copy('pages.sites.show.content.rotate-automation-key')</button>
                                        </form>
                                    </div>
                                </td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>
@endif
</div>
