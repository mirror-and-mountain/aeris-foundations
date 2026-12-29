@php
    $jobs = collect();
    $completedActivity = null;
    $activeRecoveries = $siteRecoveries->whereIn('state', ['queued', 'running', 'unknown', 'failed']);
    $activeReservations = $siteRecoveries->whereIn('state', ['queued', 'running'])->toBase()
        ->map(fn ($recovery) => 'recovery:'.$recovery->id)
        ->concat($syncRuns->whereIn('state', ['queued', 'running'])->map(fn ($run) => 'sync:'.$run->id))
        ->concat($activeRuntimeRuns->map(fn ($run) => 'runtime:'.$run->id));
    foreach ($activeRuntimeRuns as $operation) {
        $jobs->push(['title' => \MM\Aeris\Support\Copy::text('pages.shared.jobs.runtime', ['version' => $operation->version]),
            'phase' => \MM\Aeris\Support\Problems\OperationProblems::quiet($operation) ? 'retrying' : $operation->phase,
            'attention' => ((bool) $operation->error && ! \MM\Aeris\Support\Problems\OperationProblems::quiet($operation)) || in_array($operation->state, ['unknown', 'failed', 'settled', 'cancelled'], true)]);
    }
    foreach ($activeRecoveries as $operation) {
        $jobs->push([
            'title' => \MM\Aeris\Support\Copy::text('pages.shared.jobs.'.match ($operation->kind) { 'migration' => 'migration', 'clone' => 'clone', 'fresh' => 'fresh', default => 'restore' }),
            'phase' => \MM\Aeris\Support\Problems\OperationProblems::quiet($operation) ? 'retrying' : ($operation->kind === 'fresh' && in_array($operation->phase, ['exporting', 'transferring', 'creating'], true) ? 'seed_'.$operation->phase : $operation->phase),
            'attention' => ((bool) $operation->error && ! \MM\Aeris\Support\Problems\OperationProblems::quiet($operation)) || in_array($operation->state, ['unknown', 'failed'], true),
        ]);
    }
    foreach ($syncRuns as $operation) {
        if (! in_array($operation->state, ['queued', 'running', 'unknown'], true)
            && ! ($operation->state === 'failed' && $site->environments->contains('worker_action_pending', 'sync:'.$operation->id))) continue;
        $jobs->push(['title' => \MM\Aeris\Support\Copy::text('pages.shared.jobs.sync'), 'phase' => \MM\Aeris\Support\Problems\OperationProblems::quiet($operation) ? 'retrying' : $operation->phase,
            'attention' => ((bool) $operation->error && ! \MM\Aeris\Support\Problems\OperationProblems::quiet($operation)) || in_array($operation->state, ['unknown', 'failed'], true)]);
    }
    $activeBackups = $siteBackups->filter(fn ($backup) => in_array($backup->state, ['queued', 'running', 'transferring', 'unknown'], true) || $backup->worker_cleanup_pending);
    foreach ($activeBackups as $operation) {
        if ($operation->provenance === 'runtime' && $activeRuntimeRuns->contains('id', $operation->id)) continue;
        if ($operation->site_recovery_id && $activeRecoveries->contains('id', $operation->site_recovery_id)) continue;
        $jobs->push([
            'title' => \MM\Aeris\Support\Copy::text('pages.shared.jobs.backup', ['environment' => \MM\Aeris\Support\Copy::text('pages.backups.filters.environments.'.$operation->environment)]),
            'phase' => \MM\Aeris\Support\Problems\OperationProblems::quiet($operation) ? 'retrying' : $operation->phase,
            'attention' => ((bool) $operation->error && ! \MM\Aeris\Support\Problems\OperationProblems::quiet($operation)) || $operation->state === 'unknown'
                || ($operation->worker_cleanup_pending && ! $activeReservations->contains($operation->reservation_action)),
        ]);
    }
    foreach ($site->environments as $instance) {
        if (str_starts_with($instance->worker_action_pending ?? '', 'recovery:') || str_starts_with($instance->worker_action_pending ?? '', 'sync:')
            || $activeRuntimeRuns->contains(fn ($run) => $instance->worker_action_pending === 'runtime:'.$run->id)) continue;
        if ($instance->worker_action_pending === 'backup' && $activeBackups->contains('site_environment_id', $instance->id)) continue;
        if (! $instance->worker_action_pending && ! $instance->worker_deletion_pending && $instance->worker_claim_confirmed && ! in_array($instance->status, ['provisioning', 'operating', 'purging'], true)) continue;
        if ($site->emergency_stop_requested_at || \MM\Aeris\Sites\Services\EnvironmentIssues::stuck($instance)) continue;
        $jobs->push([
            'title' => \MM\Aeris\Support\Copy::text('pages.shared.jobs.'.($instance->status === 'provisioning' ? 'creating' : 'environment'), ['environment' => \MM\Aeris\Support\Copy::text('pages.backups.filters.environments.'.$instance->name)]),
            'phase' => 'running',
            'attention' => (bool) ($instance->error || $instance->status_check_error || ! $instance->worker_claim_confirmed || ! in_array($instance->status, ['provisioning', 'operating', 'purging'], true)),
        ]);
    }
    $jobs = $jobs->reject(fn ($job) => $job['attention'])->values();
    if ($jobs->isEmpty()) {
        $latest = $siteBackups->filter(fn ($operation) => $operation->state === 'ready' && ! $operation->site_recovery_id)
            ->concat($siteRecoveries->where('state', 'ready'))
            ->concat($syncRuns->whereIn('state', ['ready', 'completed', 'succeeded']))
            ->concat($runtimeRuns->where('state', 'succeeded'))
            ->sortByDesc(fn ($operation) => $operation->finished_at ?? $operation->updated_at)->first();
        if ($latest) {
            $completedActivity = hash('sha256', get_class($latest).':'.$latest->getKey().':'.($latest->finished_at ?? $latest->updated_at)->format('Y-m-d H:i:s.u'));
            $type = match (true) {
                $latest instanceof \MM\Aeris\Backups\Models\SiteBackup => 'backup',
                $latest instanceof \MM\Aeris\Sites\Models\SiteSyncRun => 'sync',
                $latest instanceof \MM\Aeris\Sites\Models\RuntimeUpgradeRun => 'runtime',
                default => $latest->kind,
            };
            $jobs->push([
                'title' => \MM\Aeris\Support\Copy::text('pages.shared.jobs.'.$type.'-finished', $type === 'backup' ? ['environment' => \MM\Aeris\Support\Copy::text('pages.backups.filters.environments.'.$latest->environment)] : []),
                'phase' => 'complete', 'attention' => false, 'finished' => $latest->finished_at ?? $latest->updated_at,
            ]);
        }
    }
    $jobsRunning = $jobs->contains(fn ($job) => ! $job['attention'] && ! in_array($job['phase'], ['awaiting_routing', 'awaiting_credentials', 'complete'], true));
@endphp
<div data-site-jobs>
    @if ($jobs->isNotEmpty())
        <section class="card site-jobs" aria-labelledby="site-jobs-heading" @if ($jobsRunning) data-job-active @endif
            @if ($completedActivity)
                data-completed-activity="{{ $completedActivity }}"
                x-data="{
                    dismissed: false,
                    key: @js('aeris-site-activity:'.$site->id),
                    activity: @js($completedActivity),
                    init() {
                        try { this.dismissed = sessionStorage.getItem(this.key) === this.activity }
                        catch (error) { console.warn('Could not read the dismissed site activity.', error) }
                    },
                    dismiss() {
                        this.dismissed = true
                        try { sessionStorage.setItem(this.key, this.activity) }
                        catch (error) { console.warn('Could not save the dismissed site activity.', error) }
                    }
                }" x-show="!dismissed" x-cloak
            @endif>
            <div class="site-jobs-header">
                <h2 id="site-jobs-heading">@copy('pages.shared.jobs.heading')</h2>
                @if ($completedActivity)
                    <button type="button" class="dialog-close" aria-label="@copy('pages.shared.jobs.dismiss')" x-on:click="dismiss()">×</button>
                @endif
            </div>
            <ul aria-live="polite" aria-atomic="true">
                @foreach ($jobs as $job)
                    <li><strong>{{ $job['title'] }}</strong><span class="{{ $job['attention'] ? 'status status-failed' : 'muted' }}">{{ $job['attention'] ? \MM\Aeris\Support\Copy::text('pages.shared.jobs.attention') : config('aeris-copy.pages.shared.jobs.phases.'.$job['phase'], \MM\Aeris\Support\Copy::text('pages.shared.jobs.working')) }}@if (! empty($job['finished'])) <time datetime="{{ $job['finished']->toIso8601String() }}">{{ $job['finished']->format('Y-m-d H:i T') }}</time>@endif</span></li>
                @endforeach
            </ul>
            @if ($jobsRunning)<div class="progress-track" role="progressbar" aria-label="@copy('pages.shared.jobs.progress')"></div>@endif
        </section>
    @endif
</div>
