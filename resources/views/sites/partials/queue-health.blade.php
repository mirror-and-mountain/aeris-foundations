@php
    $queuedOperations = $siteBackups->whereIn('state', ['queued', 'running', 'transferring'])
        ->concat($siteRecoveries->whereIn('state', ['queued', 'running']))
        ->concat($syncRuns->whereIn('state', ['queued', 'running']))
        ->concat($site->environments->whereIn('status', ['queued', 'provisioning']));
    $waiting = $queuedOperations->contains(fn ($operation) => $operation->created_at?->lt(now()->subMinute()));
    $queueHealth = $waiting ? app(\MM\Aeris\Portal\Services\QueueWorkerHealth::class)->status() : null;
@endphp
<div data-queue-health>
    @if ($queueHealth && $queueHealth['state'] !== 'healthy')
        <section class="notice" role="status" aria-labelledby="queue-health-heading">
            <strong id="queue-health-heading">@copy('pages.sites.show.queue-health.heading')</strong>
            <p>{{ \MM\Aeris\Support\Copy::text('pages.sites.show.queue-health.'.$queueHealth['state']) }}</p>
            <p>{{ \MM\Aeris\Support\Copy::text('pages.sites.show.queue-health.'.($queueHealth['state'] === 'busy' ? 'busy-action' : 'action')) }}</p>
            <p class="muted">@copy('pages.sites.show.queue-health.queue', ['connection' => $queueHealth['connection'], 'queue' => $queueHealth['queue']])</p>
            @if (auth('web')->user()?->role === \MM\Aeris\Enums\PortalRole::SuperAdmin)
                <a href="{{ route('logs.index') }}">@copy('pages.sites.show.queue-health.logs')</a>
            @endif
        </section>
    @endif
</div>
