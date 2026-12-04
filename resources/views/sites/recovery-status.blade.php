<div data-recovery-status>
    @foreach ($siteRecoveries as $recovery)
        @if (! $userRecord && $canRecover && in_array($recovery->state, ['queued', 'running'], true) && $recovery->error)
            <form class="form-actions" method="post" action="{{ route($siteRoutePrefix.'.recoveries.pause', $routeParameters + ['recovery' => $recovery->id]) }}" x-data="{ busy: false }" x-on:submit="if (busy) $event.preventDefault(); else busy = true">
                @csrf<button type="submit" class="button-secondary" :disabled="busy">@copy('sites.recovery-status.pause-retries')</button>
            </form>
        @endif
        @if (! $userRecord && $canRecover && (in_array($recovery->state, ['unknown', 'failed'], true) || $recovery->phase === 'awaiting_routing'))
            <section class="card">
                <h2>{{ match ($recovery->kind) { 'migration' => \MM\Aeris\Support\Copy::text('sites.recovery-status.moving-site'), 'clone' => \MM\Aeris\Support\Copy::text('sites.recovery-status.cloning-environment'), default => \MM\Aeris\Support\Copy::text('sites.recovery-status.restoring-backup') } }}</h2>
                @if (! $userRecord && $canRecover && in_array($recovery->state, ['unknown', 'failed'], true)
                    && ! ($recovery->routing['local_cleanup_complete'] ?? false)
                    && ! (isset($recovery->routing['address_mode']) && $recovery->routing['complete']))
                    <div x-data="{ busy: false }">
                        <button type="button" class="button-secondary" x-cloak x-on:click="$refs.confirmRelease.showModal()">@copy('sites.recovery-status.release-after-inspection')</button>
                        <x-aeris::modal class="policy-dialog confirmation-dialog" x-ref="confirmRelease" aria-labelledby="release-heading-{{ $recovery->id }}" x-on:keydown.escape.capture.stop.prevent="$refs.confirmRelease.close()">
                            <div class="policy-dialog-header"><h3 id="release-heading-{{ $recovery->id }}">@copy('sites.recovery-status.release-this-operation')</h3><button type="button" class="policy-close" aria-label="@copy('sites.recovery-status.close')" x-on:click="$refs.confirmRelease.close()">×</button></div>
                            <p>@copy('sites.recovery-status.stop-related-requests-and-jobs-first-inspect-site-data-and-restore-the-o')</p>
                            <form method="post" action="{{ route($siteRoutePrefix.'.recoveries.release', $routeParameters + ['recovery' => $recovery->id]) }}" x-on:submit="if (busy) $event.preventDefault(); else busy = true">
                                @csrf<input type="hidden" name="confirmation" value="release">
                                <label class="checkbox-label"><input type="checkbox" name="inspected" value="1" required>@copy('sites.recovery-status.i-stopped-related-work-and-checked-site-data-and-routing')</label>
                                <div class="policy-dialog-actions"><button type="button" class="button-secondary" x-on:click="$refs.confirmRelease.close()" autofocus :disabled="busy">@copy('sites.recovery-status.cancel')</button><button type="submit" :disabled="busy">@copy('sites.recovery-status.release-operation')</button></div>
                            </form>
                        </x-aeris::modal>
                    </div>
                @endif
                @if (! $userRecord && $canRecover && ($recovery->phase === 'awaiting_routing' || $recovery->state === 'unknown'))
                    <div class="form-actions" x-data="{ busy: false }">
                        <button type="button" x-cloak x-on:click="$refs.confirmRecovery.showModal()">{{ $recovery->phase === 'awaiting_routing' ? \MM\Aeris\Support\Copy::text('sites.recovery-status.confirm-routing') : \MM\Aeris\Support\Copy::text('sites.recovery-status.resume-after-inspection') }}</button>
                        <x-aeris::modal class="policy-dialog confirmation-dialog" x-ref="confirmRecovery" aria-labelledby="recovery-heading-{{ $recovery->id }}" x-on:keydown.escape.capture.stop.prevent="$refs.confirmRecovery.close()">
                            <div class="policy-dialog-header"><h3 id="recovery-heading-{{ $recovery->id }}">{{ $recovery->phase === 'awaiting_routing' ? \MM\Aeris\Support\Copy::text('sites.recovery-status.finish-moving-this-site') : \MM\Aeris\Support\Copy::text('sites.recovery-status.resume-this-operation') }}</h3><button type="button" class="policy-close" aria-label="@copy('sites.recovery-status.close')" x-on:click="$refs.confirmRecovery.close()">×</button></div>
                            @if ($recovery->phase === 'awaiting_routing')
                                <p>@copy('sites.recovery-status.update-every-manually-managed-address-to-the-destination-worker-then-che')</p>
                                <ul>@foreach ($recovery->environments as $entry)<li>{{ config('aeris-copy.sites.recovery-status.environment-names.'.$entry['name'], ucfirst($entry['name'])) }}@copy('sites.recovery-status.value-port-value2', ['value' => $entry['result']['url'], 'value2' => $entry['result']['port']])</li>@endforeach</ul>
                            @else
                                <p>@copy('sites.recovery-status.first-stop-and-inspect-the-original-requests-and-jobs-worker-data-and-ro')</p>
                            @endif
                            <form method="post" action="{{ route($siteRoutePrefix.'.recoveries.'.($recovery->phase === 'awaiting_routing' ? 'routing' : 'resume'), $routeParameters + ['recovery' => $recovery->id]) }}" x-on:submit="if (busy) $event.preventDefault(); else busy = true">
                                @csrf
                                <input type="hidden" name="confirmation" value="{{ $recovery->phase === 'awaiting_routing' ? 'routing' : 'inspect' }}">
                                <div class="policy-dialog-actions"><button type="button" class="button-secondary" x-on:click="$refs.confirmRecovery.close()" autofocus :disabled="busy">@copy('sites.recovery-status.cancel')</button><button type="submit" :disabled="busy">@copy('sites.recovery-status.confirm')</button></div>
                            </form>
                        </x-aeris::modal>
                    </div>
                @endif
            </section>
        @endif
    @endforeach
    @if (! $userRecord && $canRecover && ! $recoveryActive && ! $syncActive && $migrationWorkers->isNotEmpty())
        <div x-data="{ busy: false, destination: '', plans: @js($migrationPlans) }">
            <button type="button" class="button-secondary" x-cloak x-on:click="$refs.confirmMigration.showModal()">@copy('sites.recovery-status.move-site')</button>
            <x-aeris::modal class="policy-dialog confirmation-dialog" x-ref="confirmMigration" aria-labelledby="migration-heading" x-on:keydown.escape.capture.stop.prevent="$refs.confirmMigration.close()">
                <div class="policy-dialog-header"><h3 id="migration-heading">@copy('sites.recovery-status.move-this-site')</h3><button type="button" class="policy-close" aria-label="@copy('sites.recovery-status.close')" x-on:click="$refs.confirmMigration.close()">×</button></div>
                <p>@copy('sites.recovery-status.all-environments-will-be-backed-up-and-moved-together-they-will-be-unava')</p>
                <p>@copy('sites.recovery-status.routing-move-policy')</p>
                <form method="post" action="{{ route($siteRoutePrefix.'.migrate', $routeParameters) }}" x-on:submit="if (busy) $event.preventDefault(); else busy = true">
                    @csrf
                    <input type="hidden" name="confirmation" value="move"><input type="hidden" name="downtime" value="1">
                    <label>@copy('sites.recovery-status.destination-worker')<select name="worker_connection_id" x-model="destination" x-on:change="$refs.addressChanges.checked = false" required><option value="">@copy('sites.recovery-status.choose-a-worker')</option>@foreach ($migrationWorkers as $worker)<option value="{{ $worker->id }}" @disabled($migrationPlans[$worker->id]['error'])>{{ $worker->name }} @if ($migrationPlans[$worker->id]['error']) — {{ $migrationPlans[$worker->id]['error'] }} @else — {{ \MM\Aeris\Support\Copy::text('workers.routing.'.($migrationPlans[$worker->id]['mode'] === 'cloudflare' ? 'cloudflare-label' : 'local-label')) }} @endif</option>@endforeach</select></label>
                    <div x-cloak x-show="destination">
                        <h4>@copy('sites.recovery-status.destination-addresses')</h4>
                        <ul>
                            @foreach ($site->environments as $environment)
                                <li>{{ config('aeris-copy.sites.recovery-status.environment-names.'.$environment->name, ucfirst($environment->name)) }}: {{ $environment->url }} → <span x-text="plans[destination]?.urls?.[{{ $environment->id }}] || @js(\MM\Aeris\Support\Copy::text('sites.recovery-status.local-address-pending'))"></span></li>
                            @endforeach
                        </ul>
                        <p class="notice" x-show="plans[destination]?.changes">@copy('sites.recovery-status.address-change-warning')</p>
                        <input type="hidden" name="address_plan" :value="plans[destination]?.fingerprint || ''" :disabled="!plans[destination]?.changes">
                        <label class="checkbox-label" x-show="plans[destination]?.changes"><input x-ref="addressChanges" type="checkbox" name="address_changes" value="1" :required="!!plans[destination]?.changes" :disabled="!plans[destination]?.changes"> @copy('sites.recovery-status.approve-address-changes')</label>
                    </div>
                    <div class="policy-dialog-actions"><button type="button" class="button-secondary" x-on:click="$refs.confirmMigration.close()" autofocus :disabled="busy">@copy('sites.recovery-status.cancel')</button><button type="submit" :disabled="busy" x-text="busy ? @js(\MM\Aeris\Support\Copy::text('sites.recovery-status.starting')) : @js(\MM\Aeris\Support\Copy::text('sites.recovery-status.move-site'))">@copy('sites.recovery-status.move-site')</button></div>
                </form>
            </x-aeris::modal>
        </div>
    @endif
</div>
