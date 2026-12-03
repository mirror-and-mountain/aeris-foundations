<div data-recovery-status>
    @foreach ($siteRecoveries as $recovery)
        @if (in_array($recovery->state, ['queued', 'running', 'unknown', 'failed'], true))
            <section class="card" @if (in_array($recovery->state, ['queued', 'running'], true)) data-recovery-active @endif>
                <h2>{{ match ($recovery->kind) { 'migration' => 'Moving site', 'clone' => 'Cloning environment', default => 'Restoring backup' } }}</h2>
                <p role="status">{{ $recovery->error || ! in_array($recovery->state, ['queued', 'running'], true) ? 'Needs attention. Check the message above.' : match ($recovery->phase) {
                    'queued' => 'Waiting to start.', 'backing_up' => 'Creating backups.', 'uploading' => 'Sending backup.',
                    'restoring' => 'Restoring files and database.', 'routing' => 'Connecting site addresses.',
                    'awaiting_routing' => 'The destination is ready. Update your manually managed routing to finish.',
                    default => 'Needs attention. Contact a portal administrator.',
                } }}</p>
                @if (! $recovery->error && in_array($recovery->state, ['queued', 'running'], true) && $recovery->phase !== 'awaiting_routing')
                    <div class="progress-track" role="progressbar" aria-label="Site recovery in progress"></div>
                @endif
                @if ($recovery->error && ! $userRecord)<p class="notice error" role="alert">{{ $recovery->error }}</p>@endif
                @if (! $userRecord && $canRecover && in_array($recovery->state, ['unknown', 'failed'], true))
                    <div x-data="{ busy: false }">
                        <button type="button" class="button-secondary" x-cloak x-on:click="$refs.confirmRelease.showModal()">Release after inspection</button>
                        <dialog class="policy-dialog confirmation-dialog" x-ref="confirmRelease" aria-labelledby="release-heading-{{ $recovery->id }}" x-on:keydown.escape.capture.stop.prevent="$refs.confirmRelease.close()">
                            <div class="policy-dialog-header"><h3 id="release-heading-{{ $recovery->id }}">Release this operation?</h3><button type="button" class="policy-close" aria-label="Close" x-on:click="$refs.confirmRelease.close()">×</button></div>
                            <p>Stop related requests and jobs first. Inspect site data and restore the original routing where needed. Releasing unlocks the source site; it does not undo changes, delete worker data or repeat a restore.</p>
                            <form method="post" action="{{ route($siteRoutePrefix.'.recoveries.release', $routeParameters + ['recovery' => $recovery->id]) }}" x-on:submit="if (busy) $event.preventDefault(); else busy = true">
                                @csrf<input type="hidden" name="confirmation" value="release">
                                <label class="checkbox-label"><input type="checkbox" name="inspected" value="1" required>I stopped related work and checked site data and routing.</label>
                                <div class="policy-dialog-actions"><button type="button" class="button-secondary" x-on:click="$refs.confirmRelease.close()" autofocus :disabled="busy">Cancel</button><button type="submit" :disabled="busy">Release operation</button></div>
                            </form>
                        </dialog>
                    </div>
                @endif
                @if (! $userRecord && $canRecover && ($recovery->phase === 'awaiting_routing' || $recovery->state === 'unknown'))
                    <div x-data="{ busy: false }">
                        <button type="button" x-cloak x-on:click="$refs.confirmRecovery.showModal()">{{ $recovery->phase === 'awaiting_routing' ? 'Confirm routing' : 'Resume after inspection' }}</button>
                        <dialog class="policy-dialog confirmation-dialog" x-ref="confirmRecovery" aria-labelledby="recovery-heading-{{ $recovery->id }}" x-on:keydown.escape.capture.stop.prevent="$refs.confirmRecovery.close()">
                            <div class="policy-dialog-header"><h3 id="recovery-heading-{{ $recovery->id }}">{{ $recovery->phase === 'awaiting_routing' ? 'Finish moving this site?' : 'Resume this operation?' }}</h3><button type="button" class="policy-close" aria-label="Close" x-on:click="$refs.confirmRecovery.close()">×</button></div>
                            @if ($recovery->phase === 'awaiting_routing')
                                <p>Update every manually managed address to the destination worker, then check that it serves the restored site. The original environments remain stopped and their data is kept.</p>
                                <ul>@foreach ($recovery->environments as $entry)<li>{{ ucfirst($entry['name']) }}: {{ $entry['result']['url'] }} — port {{ $entry['result']['port'] }}</li>@endforeach</ul>
                            @else
                                <p>First stop and inspect the original requests and jobs, worker data and routing. This resumes the same operation, not a new restore.</p>
                            @endif
                            <form method="post" action="{{ route($siteRoutePrefix.'.recoveries.'.($recovery->phase === 'awaiting_routing' ? 'routing' : 'resume'), $routeParameters + ['recovery' => $recovery->id]) }}" x-on:submit="if (busy) $event.preventDefault(); else busy = true">
                                @csrf
                                <input type="hidden" name="confirmation" value="{{ $recovery->phase === 'awaiting_routing' ? 'routing' : 'inspect' }}">
                                <div class="policy-dialog-actions"><button type="button" class="button-secondary" x-on:click="$refs.confirmRecovery.close()" autofocus :disabled="busy">Cancel</button><button type="submit" :disabled="busy">Confirm</button></div>
                            </form>
                        </dialog>
                    </div>
                @endif
            </section>
        @endif
    @endforeach
    @if (! $userRecord && $canRecover && ! $recoveryActive && ! $syncActive && $migrationWorkers->isNotEmpty())
        <div x-data="{ busy: false }">
            <button type="button" class="button-secondary" x-cloak x-on:click="$refs.confirmMigration.showModal()">Move site</button>
            <dialog class="policy-dialog confirmation-dialog" x-ref="confirmMigration" aria-labelledby="migration-heading" x-on:keydown.escape.capture.stop.prevent="$refs.confirmMigration.close()">
                <div class="policy-dialog-header"><h3 id="migration-heading">Move this site?</h3><button type="button" class="policy-close" aria-label="Close" x-on:click="$refs.confirmMigration.close()">×</button></div>
                <p>All environments will be backed up and moved together. They will be unavailable until the move finishes. Original data and backups are kept; the old environments stay stopped.</p>
                <p>Managed addresses are moved automatically. Other routing must be updated before you confirm completion. SSH access on the destination starts disabled.</p>
                <form method="post" action="{{ route($siteRoutePrefix.'.migrate', $routeParameters) }}" x-on:submit="if (busy) $event.preventDefault(); else busy = true">
                    @csrf
                    <input type="hidden" name="confirmation" value="move"><input type="hidden" name="downtime" value="1">
                    <label>Destination worker<select name="worker_connection_id" required><option value="">Choose a worker</option>@foreach ($migrationWorkers as $worker)<option value="{{ $worker->id }}">{{ $worker->name }}</option>@endforeach</select></label>
                    <div class="policy-dialog-actions"><button type="button" class="button-secondary" x-on:click="$refs.confirmMigration.close()" autofocus :disabled="busy">Cancel</button><button type="submit" :disabled="busy" x-text="busy ? 'Starting…' : 'Move site'">Move site</button></div>
                </form>
            </dialog>
        </div>
    @endif
</div>
