@php
    $reviewRecoveries = $siteRecoveries->whereIn('state', ['queued', 'running', 'unknown', 'failed']);
    $reviewSyncs = $syncRuns->filter(fn ($run) => in_array($run->state, ['queued', 'running', 'unknown'], true)
        || ($run->state === 'failed' && $site->environments->contains('worker_action_pending', 'sync:'.$run->id)));
    $reviewBackups = $siteBackups->filter(fn ($backup) => in_array($backup->state, ['queued', 'running', 'transferring', 'unknown'], true)
        || $backup->worker_cleanup_pending
        || ($backup->state === 'failed' && $site->environments->contains(fn ($environment) => $environment->id === $backup->site_environment_id && $environment->worker_action_pending)));
    $reviewEnvironments = $site->environments->filter(fn ($environment) => $environment->worker_action_pending
        || $environment->worker_deletion_pending || ! $environment->worker_claim_confirmed);
    $activeReservations = $siteRecoveries->whereIn('state', ['queued', 'running'])->toBase()
        ->map(fn ($recovery) => 'recovery:'.$recovery->id)
        ->concat($syncRuns->whereIn('state', ['queued', 'running'])->map(fn ($run) => 'sync:'.$run->id))
        ->concat($activeRuntimeRuns->map(fn ($run) => 'runtime:'.$run->id));
    $needsReview = $site->emergency_stop_requested_at
        || $reviewRecoveries->contains(fn ($recovery) => $recovery->error || in_array($recovery->state, ['unknown', 'failed'], true))
        || $reviewSyncs->contains(fn ($run) => $run->error || in_array($run->state, ['unknown', 'failed'], true))
        || $activeRuntimeRuns->contains(fn ($run) => $run->error || in_array($run->state, ['unknown', 'failed', 'settled', 'cancelled'], true))
        || $reviewBackups->contains(fn ($backup) => $backup->error || $backup->transfer_cancel_requested_at
            || in_array($backup->state, ['unknown', 'failed'], true)
            || ($backup->worker_cleanup_pending && ! $activeReservations->contains($backup->reservation_action)))
        || $reviewEnvironments->contains(function ($environment) use ($activeReservations, $reviewBackups) {
            if ($environment->error || $environment->status_check_error) return true;
            if ($environment->worker_deletion_pending && $environment->status !== 'purging') return true;
            if ($activeReservations->contains($environment->worker_action_pending)) return false;
            if ($environment->worker_action_pending === 'backup' && $reviewBackups->contains(fn ($backup) =>
                $backup->site_environment_id === $environment->id && in_array($backup->state, ['queued', 'running', 'transferring'], true))) return false;
            if (str_starts_with($environment->worker_action_pending ?? '', 'recovery:')
                || str_starts_with($environment->worker_action_pending ?? '', 'sync:')) return true;
            return ! in_array($environment->status, ['provisioning', 'operating', 'purging'], true);
        });
    $transferCancellationAvailable = \Illuminate\Support\Facades\Schema::hasColumn('site_backups', 'transfer_cancel_requested_at')
        && \Illuminate\Support\Facades\Schema::hasColumn('site_recoveries', 'operation_generation');
    $hardStopAvailable = $transferCancellationAvailable
        && \Illuminate\Support\Facades\Schema::hasColumn('sites', 'emergency_stop_requested_at')
        && \Illuminate\Support\Facades\Schema::hasColumn('sites', 'emergency_stop_results')
        && \Illuminate\Support\Facades\Schema::hasColumn('site_sync_runs', 'operation_generation');
@endphp
<div id="operation-review" data-operation-review>
@if ($site->emergency_stop_requested_at || $reviewRecoveries->isNotEmpty() || $reviewSyncs->isNotEmpty() || $reviewBackups->isNotEmpty() || $reviewEnvironments->isNotEmpty())
    <section class="card" aria-labelledby="operation-review-heading">
        <details class="operation-review-details" data-needs-review="{{ $needsReview ? 'true' : 'false' }}" @if ($needsReview) open @endif>
        <summary><h2 id="operation-review-heading">@copy($needsReview ? 'pages.sites.show.operation-review.heading' : 'pages.sites.show.operation-review.active-heading')</h2></summary>
        <p>@copy($needsReview ? 'pages.sites.show.operation-review.warning' : 'pages.sites.show.operation-review.active-description')</p>
        @if ($site->emergency_stop_requested_at)
            <p><strong>Emergency stop requested.</strong> Aeris transfers and interrupted data still require inspection. The site remains blocked.</p>
            <ul class="emergency-placement-list">
                @forelse ($site->emergency_stop_results ?? [] as $result)
                    <li>
                        <div>Worker {{ $result['worker_id'] }}, <code>{{ $result['slug'] }}</code>: {{ ucfirst($result['state']) }} — {{ $result['message'] }}</div>
                        @if (! empty($result['observation']))
                            <p class="emergency-placement-detail">{{ $result['observation'] }}</p>
                        @endif
                        @if (! empty($result['checked_at']))
                            <p class="emergency-placement-detail">Checked <time datetime="{{ $result['checked_at'] }}" title="{{ $result['checked_at'] }}">{{ \Illuminate\Support\Carbon::parse($result['checked_at'])->timezone(config('app.timezone'))->format('M j, Y, g:i A T') }}</time></p>
                        @endif
                        @if (auth('web')->user()?->role === \MM\Aeris\Enums\PortalRole::SuperAdmin && $result['worker_id'] > 0 && \MM\Aeris\Workers\Models\WorkerConnection::whereKey($result['worker_id'])->exists())
                            <p class="emergency-placement-detail"><a href="{{ route('workers.show', ['worker' => $result['worker_id']]) }}">Inspect or update this worker</a></p>
                        @endif
                    </li>
                @empty
                    <li>No worker placement could be confirmed. Inspect this site manually.</li>
                @endforelse
            </ul>
        @endif
        <x-aeris::table aria-labelledby="operation-review-heading">
            <x-slot:head>
                <tr><th scope="col">@copy('pages.sites.show.operation-review.operation')</th><th scope="col">@copy('pages.sites.show.operation-review.details')</th></tr>
            </x-slot:head>
            @foreach ($reviewRecoveries as $recovery)
                <tr><td><a href="#site-recovery-status">@copy('pages.sites.show.operation-review.recovery')</a></td><td>
                    {{ ucfirst($recovery->state) }} — {{ str_replace('_', ' ', $recovery->phase ?? '') }}
                    <code>{{ $recovery->id }}</code>
                    @if ($recovery->updated_at)<time datetime="{{ $recovery->updated_at->toIso8601String() }}">{{ $recovery->updated_at->format('Y-m-d H:i T') }}</time>@endif
                </td></tr>
            @endforeach
            @foreach ($reviewSyncs as $run)
                <tr><td><a href="#environment-sync">@copy('pages.sites.show.operation-review.sync')</a></td><td>
                    {{ ucfirst($run->state) }} — {{ str_replace('_', ' ', $run->phase ?? '') }}</td></tr>
            @endforeach
            @foreach ($reviewBackups as $backup)
                <tr><td><a href="#backups">@copy('pages.sites.show.operation-review.backup')</a></td><td>
                    {{ ucfirst($backup->environment) }} — {{ ucfirst($backup->state) }} — {{ str_replace('_', ' ', $backup->phase ?? '') }}
                    <span class="site-meta"><code>{{ $backup->id }}</code></span>
                    <span class="site-meta">@copy('pages.sites.show.operation-review.backup-source', ['worker' => $backup->worker_connection_id, 'slug' => $backup->worker_site_slug])</span>
                    @if ($backup->updated_at)<span class="site-meta"><time datetime="{{ $backup->updated_at->toIso8601String() }}">{{ $backup->updated_at->format('Y-m-d H:i T') }}</time></span>@endif
                    @if ($needsReview && $backup->state === 'transferring')<p>@copy('pages.sites.show.operation-review.transfer-detail')</p>@endif
                    @if ($backup->transfer_cancel_requested_at)
                        <p>@copy('pages.sites.show.operation-review.cancellation-requested')</p>
                    @elseif (auth('web')->user()?->role === \MM\Aeris\Enums\PortalRole::SuperAdmin && in_array($backup->state, ['queued', 'running', 'transferring', 'unknown'], true) && ! $transferCancellationAvailable)
                        <p>Transfer cancellation is unavailable until Aeris has finished updating its database.</p>
                    @elseif (auth('web')->user()?->role === \MM\Aeris\Enums\PortalRole::SuperAdmin && in_array($backup->state, ['queued', 'running', 'transferring', 'unknown'], true))
                        <div class="operation-review-item-actions" x-data="{busy:false}">
                            <button type="button" class="button-secondary" x-on:click="$refs.cancelTransfer.showModal()">@copy('pages.sites.show.operation-review.cancel-transfer')</button>
                            <x-aeris::modal class="dialog-sm" x-ref="cancelTransfer" aria-labelledby="cancel-transfer-{{ $backup->id }}" x-on:keydown.escape.capture.stop.prevent="if (!busy) $refs.cancelTransfer.close()">
                                <div class="dialog-header"><h3 id="cancel-transfer-{{ $backup->id }}">@copy('pages.sites.show.operation-review.cancel-transfer-heading')</h3></div>
                                <p>@copy('pages.sites.show.operation-review.cancel-transfer-warning')</p>
                                <form method="post" action="{{ route($siteRoutePrefix.'.backups.cancel-transfer', $routeParameters + ['backup' => $backup->id]) }}" x-on:submit="if (busy) $event.preventDefault(); else busy = true">
                                    @csrf
                                    <label>@copy('pages.sites.show.operation-review.cancel-transfer-confirm', ['slug' => $site->slug])<input name="confirmation" required autocomplete="off"></label>
                                    <div class="dialog-actions"><button type="button" class="button-secondary" x-on:click="$refs.cancelTransfer.close()" :disabled="busy">@copy('pages.sites.show.recovery-status.cancel')</button><button type="submit" :disabled="busy">@copy('pages.sites.show.operation-review.cancel-transfer')</button></div>
                                </form>
                            </x-aeris::modal>
                        </div>
                    @endif
                </td></tr>
            @endforeach
            @foreach ($reviewEnvironments as $environment)
                <tr><td><a href="#environment-{{ $environment->id }}">@copy('pages.sites.show.operation-review.environment')</a></td><td>
                    {{ ucfirst($environment->name) }}</td></tr>
            @endforeach
        </x-aeris::table>
        @if ($site->emergency_stop_requested_at)
            @if (auth('web')->user()?->role === \MM\Aeris\Enums\PortalRole::SuperAdmin)
                <div class="dialog-actions" x-data="{busy:false}">
                    <form method="post" action="{{ route($siteRoutePrefix.'.emergency-stop.check', $routeParameters) }}">@csrf<button type="submit" class="button-secondary">Check stop status</button></form>
                    <button type="button" class="button-secondary" x-on:click="$refs.retryStop.showModal()">Retry stop</button>
                    <button type="button" class="button-secondary" x-on:click="$refs.releaseStop.showModal()">Inspect and release</button>
                    <x-aeris::modal class="dialog-sm" x-ref="retryStop" aria-labelledby="retry-stop-heading">
                        <div class="dialog-header"><h3 id="retry-stop-heading">Retry stop</h3></div>
                        <p>This sends the hard-stop request again to unconfirmed placements. It may cause downtime and interrupted data; inspect and clean up manually.</p>
                        <form method="post" action="{{ route($siteRoutePrefix.'.emergency-stop.retry', $routeParameters) }}" x-on:submit="if (busy) $event.preventDefault(); else busy = true">
                            @csrf
                            <label>Type {{ $site->slug }} to confirm<input name="confirmation" required autocomplete="off"></label>
                            <div class="dialog-actions"><button type="button" class="button-secondary" x-on:click="$refs.retryStop.close()" :disabled="busy">Go back</button><button type="submit" :disabled="busy">Retry stop</button></div>
                        </form>
                    </x-aeris::modal>
                    <x-aeris::modal class="dialog-sm" x-ref="releaseStop" aria-labelledby="release-stop-heading">
                        <div class="dialog-header"><h3 id="release-stop-heading">Inspect and release</h3></div>
                        <p>Inspect all workers, original Aeris queue processes and affected data, and complete any manual cleanup first. Release checks that worker operations and owned containers have stopped. It does not repair or undo interrupted work. Work Aeris cannot confirm, or an unsupported worker, will keep the block in place. Other operation review blocks remain.</p>
                        <form method="post" action="{{ route($siteRoutePrefix.'.emergency-stop.release', $routeParameters) }}">
                            @csrf
                            <label><input type="checkbox" name="inspected" value="1" required> I inspected the workers, original requests and data and completed any needed manual cleanup.</label>
                            <label>Type {{ $site->slug }} to confirm<input name="confirmation" required autocomplete="off"></label>
                            <div class="dialog-actions"><button type="button" class="button-secondary" x-on:click="$refs.releaseStop.close()">Go back</button><button type="submit">Inspect and release</button></div>
                        </form>
                    </x-aeris::modal>
                </div>
            @endif
        @elseif (auth('web')->user()?->role === \MM\Aeris\Enums\PortalRole::SuperAdmin)
            @if ($hardStopAvailable)
                <div class="form-actions" x-data="{busy:false}">
                    <button type="button" class="button-secondary" x-on:click="$refs.hardStop.showModal()">Cancel site operations</button>
                    <x-aeris::modal class="dialog-sm" x-ref="hardStop" aria-labelledby="hard-stop-heading" x-on:keydown.escape.capture.stop.prevent="if (!busy) $refs.hardStop.close()">
                        <div class="dialog-header"><h3 id="hard-stop-heading">Cancel site operations</h3></div>
                        <p>This is a hard stop. It may take every environment offline and interrupt data writes. Data may be inconsistent and manual cleanup may be required. Older workers and requests already running in Aeris may not stop; each placement will be reported as confirmed or unconfirmed.</p>
                        <p>The site remains blocked until you inspect the interrupted work and release it. Work Aeris cannot confirm, or unsupported workers, may prevent release.</p>
                        <form method="post" action="{{ route($siteRoutePrefix.'.emergency-stop', $routeParameters) }}" x-on:submit="if (busy) $event.preventDefault(); else busy = true">
                            @csrf
                            <label>Type {{ $site->slug }} to confirm<input name="confirmation" required autocomplete="off"></label>
                            <div class="dialog-actions"><button type="button" class="button-secondary" x-on:click="$refs.hardStop.close()" :disabled="busy">Go back</button><button type="submit" :disabled="busy">Cancel site operations</button></div>
                        </form>
                    </x-aeris::modal>
                </div>
            @else
                <p>Emergency stop is unavailable until Aeris has finished updating its database.</p>
            @endif
        @endif
        </details>
    </section>
@endif
</div>
