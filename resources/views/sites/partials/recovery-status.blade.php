<div id="site-recovery-status" data-recovery-status>
    @foreach ($siteRecoveries as $recovery)
        @if ($canRecover && \MM\Aeris\Sites\Services\IssueActions::ready('recovery.pause', $site, $recovery))
            <form class="form-actions" method="post" action="{{ route($siteRoutePrefix.'.recoveries.pause', $routeParameters + ['recovery' => $recovery->id]) }}" x-data="{ busy: false }" x-on:submit="if (busy) $event.preventDefault(); else busy = true">
                @csrf<button type="submit" class="button-secondary" :disabled="busy">{{ $recovery->kind === 'fresh' ? \MM\Aeris\Support\Copy::text('pages.sites.show.recovery-status.pause-preparation') : \MM\Aeris\Support\Copy::text('pages.sites.show.recovery-status.pause-retries') }}</button>
            </form>
        @endif
        @if ($canRecover && (in_array($recovery->state, ['queued', 'running', 'unknown', 'failed'], true) || $recovery->phase === 'awaiting_routing'))
            <section class="card">
                <h2>{{ match ($recovery->kind) { 'migration' => \MM\Aeris\Support\Copy::text('pages.sites.show.recovery-status.moving-site'), 'clone' => \MM\Aeris\Support\Copy::text('pages.sites.show.recovery-status.cloning-environment'), 'fresh' => \MM\Aeris\Support\Copy::text('pages.sites.show.recovery-status.preparing-environment'), default => \MM\Aeris\Support\Copy::text('pages.sites.show.recovery-status.restoring-backup') } }}</h2>
                <p>@copy('pages.sites.show.operation-review.state', ['state' => ucfirst($recovery->state), 'phase' => str_replace('_', ' ', $recovery->phase ?? '')])</p>
                @if ($recovery->kind === 'fresh' && $recovery->state === 'running' && $recovery->phase === 'awaiting_credentials')
                    <p>@copy('pages.sites.show.recovery-status.seed-ready')</p>
                    <form data-seed-credentials method="post" action="{{ route($routePrefix.'.remote-seeds.create', $routeParameters + ['recovery' => $recovery->id]) }}" x-data="{ busy: false }" x-on:submit="if (busy) $event.preventDefault(); else busy = true">
                        @csrf
                        <label>@copy('pages.sites.environments.create.wordpress-administrator-username')<input name="admin_user" maxlength="60" value="admin" required></label>
                        <label>@copy('pages.sites.environments.create.administrator-email')<input name="admin_email" type="email" maxlength="254" required></label>
                        <label>@copy('pages.sites.environments.create.administrator-password')<input name="password" type="password" minlength="12" maxlength="256" autocomplete="new-password" required></label>
                        <label>@copy('pages.sites.environments.create.confirm-password')<input name="password_confirmation" type="password" minlength="12" maxlength="256" autocomplete="new-password" required></label>
                        <button type="submit" :disabled="busy">@copy('pages.sites.environments.create.create-environment-2')</button>
                    </form>
                @endif
                @if ($site->emergency_stop_requested_at && in_array($recovery->state, ['unknown', 'failed'], true))
                    <p>@copy('pages.sites.show.recovery-status.emergency-stop-active')</p>
                @endif
                @if ($canRecover && \MM\Aeris\Sites\Services\IssueActions::ready('recovery.release', $site, $recovery))
                    <div x-data="{ busy: false }">
                        <button type="button" class="button-secondary" x-cloak x-on:click="$refs.confirmRelease.showModal()">@copy('pages.sites.show.recovery-status.release-after-inspection')</button>
                        <x-aeris::modal class="dialog-sm" x-ref="confirmRelease" aria-labelledby="release-heading-{{ $recovery->id }}" x-on:keydown.escape.capture.stop.prevent="$refs.confirmRelease.close()">
                            <div class="dialog-header"><h3 id="release-heading-{{ $recovery->id }}">@copy('pages.sites.show.recovery-status.release-this-operation')</h3><button type="button" class="dialog-close" aria-label="@copy('pages.sites.show.recovery-status.close')" x-on:click="$refs.confirmRelease.close()">×</button></div>
                            <p>@copy('pages.sites.show.recovery-status.stop-related-requests-and-jobs-first-inspect-site-data-and-restore-the-o')</p>
                            <form method="post" action="{{ route($siteRoutePrefix.'.recoveries.release', $routeParameters + ['recovery' => $recovery->id]) }}" x-on:submit="if (busy) $event.preventDefault(); else busy = true">
                                @csrf<input type="hidden" name="confirmation" value="release">
                                <label class="checkbox-label"><input type="checkbox" name="inspected" value="1" required>@copy('pages.sites.show.recovery-status.i-stopped-related-work-and-checked-site-data-and-routing')</label>
                                <div class="dialog-actions"><button type="button" class="button-secondary" x-on:click="$refs.confirmRelease.close()" autofocus :disabled="busy">@copy('pages.sites.show.recovery-status.cancel')</button><button type="submit" :disabled="busy">@copy('pages.sites.show.recovery-status.release-operation')</button></div>
                            </form>
                        </x-aeris::modal>
                    </div>
                @endif
                @if ($canRecover && (\MM\Aeris\Sites\Services\IssueActions::ready('recovery.routing', $site, $recovery) || \MM\Aeris\Sites\Services\IssueActions::ready('recovery.resume', $site, $recovery)))
                    <div class="form-actions" x-data="{ busy: false }">
                        <button type="button" x-cloak x-on:click="$refs.confirmRecovery.showModal()">{{ $recovery->phase === 'awaiting_routing' ? \MM\Aeris\Support\Copy::text('pages.sites.show.recovery-status.confirm-routing') : \MM\Aeris\Support\Copy::text('pages.sites.show.recovery-status.resume-after-inspection') }}</button>
                        <x-aeris::modal class="dialog-sm" x-ref="confirmRecovery" aria-labelledby="recovery-heading-{{ $recovery->id }}" x-on:keydown.escape.capture.stop.prevent="$refs.confirmRecovery.close()">
                            <div class="dialog-header"><h3 id="recovery-heading-{{ $recovery->id }}">{{ $recovery->phase === 'awaiting_routing' ? \MM\Aeris\Support\Copy::text('pages.sites.show.recovery-status.finish-moving-this-site') : \MM\Aeris\Support\Copy::text('pages.sites.show.recovery-status.resume-this-operation') }}</h3><button type="button" class="dialog-close" aria-label="@copy('pages.sites.show.recovery-status.close')" x-on:click="$refs.confirmRecovery.close()">×</button></div>
                            @if ($recovery->phase === 'awaiting_routing')
                                <p>@copy('pages.sites.show.recovery-status.update-every-manually-managed-address-to-the-destination-worker-then-che')</p>
                                <ul>@foreach ($recovery->environments as $entry)<li>{{ config('aeris-copy.pages.sites.show.recovery-status.environment-names.'.$entry['name'], ucfirst($entry['name'])) }}@copy('pages.sites.show.recovery-status.value-port-value2', ['value' => $entry['result']['url'], 'value2' => $entry['result']['port']])</li>@endforeach</ul>
                            @else
                                <p>@copy('pages.sites.show.recovery-status.first-stop-and-inspect-the-original-requests-and-jobs-worker-data-and-ro')</p>
                            @endif
                            <form method="post" action="{{ route($siteRoutePrefix.'.recoveries.'.($recovery->phase === 'awaiting_routing' ? 'routing' : 'resume'), $routeParameters + ['recovery' => $recovery->id]) }}" x-on:submit="if (busy) $event.preventDefault(); else busy = true">
                                @csrf
                                <input type="hidden" name="confirmation" value="{{ $recovery->phase === 'awaiting_routing' ? 'routing' : 'inspect' }}">
                                <div class="dialog-actions"><button type="button" class="button-secondary" x-on:click="$refs.confirmRecovery.close()" autofocus :disabled="busy">@copy('pages.sites.show.recovery-status.cancel')</button><button type="submit" :disabled="busy">@copy('pages.sites.show.recovery-status.confirm')</button></div>
                            </form>
                        </x-aeris::modal>
                    </div>
                @endif
            </section>
        @endif
    @endforeach
    @if ($canRecover && ! $recoveryActive && ! $syncActive && $migrationWorkers->isNotEmpty())
        <div class="form-actions" x-data="siteMigrationResources(@js(route($siteRoutePrefix.'.migration-resources', $routeParameters)), @js($migrationPlans), @js(config('aeris-copy.forms.sites.resource-plan')), @js($site->resource_plan), @js(\MM\Aeris\Sites\Services\ResourcePlans::profiles()))">
            <button type="button" class="button-secondary" x-cloak x-on:click="$refs.confirmMigration.showModal()">@copy('pages.sites.show.recovery-status.move-site')</button>
            <x-aeris::modal class="dialog-lg" x-ref="confirmMigration" aria-labelledby="migration-heading" x-on:keydown.escape.capture.stop.prevent="$refs.confirmMigration.close()">
                <div class="dialog-header"><h3 id="migration-heading">@copy('pages.sites.show.recovery-status.move-this-site')</h3><button type="button" class="dialog-close" aria-label="@copy('pages.sites.show.recovery-status.close')" x-on:click="$refs.confirmMigration.close()">×</button></div>
                <p>@copy('pages.sites.show.recovery-status.all-environments-will-be-backed-up-and-moved-together-they-will-be-unava')</p>
                <p>@copy('pages.sites.show.recovery-status.routing-move-policy')</p>
                <form method="post" action="{{ route($siteRoutePrefix.'.migrate', $routeParameters) }}" x-on:submit="if (busy || !resourcesReady) $event.preventDefault(); else busy = true">
                    @csrf
                    <input type="hidden" name="confirmation" value="move"><input type="hidden" name="downtime" value="1">
                    <label>@copy('pages.sites.show.recovery-status.destination-worker')<select name="worker_connection_id" x-model="destination" x-on:change="$refs.addressChanges.checked = false; loadResources()" required><option value="">@copy('pages.sites.show.recovery-status.choose-a-worker')</option>@foreach ($migrationWorkers as $worker)<option value="{{ $worker->id }}" @disabled($migrationPlans[$worker->id]['error'])>{{ $worker->name }} @if ($migrationPlans[$worker->id]['error']) — {{ $migrationPlans[$worker->id]['error'] }} @else — {{ \MM\Aeris\Support\Copy::text('pages.workers.routing.'.($migrationPlans[$worker->id]['mode'] === 'cloudflare' ? 'cloudflare-label' : 'local-label')) }} @endif</option>@endforeach</select></label>
                    <div x-cloak x-show="destination">
                        <h4>@copy('pages.sites.show.recovery-status.destination-addresses')</h4>
                        <ul>
                            @foreach ($site->environments as $environment)
                                <li>{{ config('aeris-copy.pages.sites.show.recovery-status.environment-names.'.$environment->name, ucfirst($environment->name)) }}: {{ $environment->url }} → <span x-text="plans[destination]?.urls?.[{{ $environment->id }}] || @js(\MM\Aeris\Support\Copy::text('pages.sites.show.recovery-status.local-address-pending'))"></span></li>
                            @endforeach
                        </ul>
                        <p class="notice" x-show="plans[destination]?.changes">@copy('pages.sites.show.recovery-status.address-change-warning')</p>
                        <input type="hidden" name="address_plan" :value="plans[destination]?.fingerprint || ''" :disabled="!plans[destination]?.changes">
                        <label class="checkbox-label" x-show="plans[destination]?.changes"><input x-ref="addressChanges" type="checkbox" name="address_changes" value="1" :required="!!plans[destination]?.changes" :disabled="!plans[destination]?.changes"> @copy('pages.sites.show.recovery-status.approve-address-changes')</label>
                    </div>
                    @include('aeris::environments.migration-resource-preview')
                    <div class="dialog-actions"><button type="button" class="button-secondary" x-on:click="$refs.confirmMigration.close()" autofocus :disabled="busy">@copy('pages.sites.show.recovery-status.cancel')</button><button type="submit" :disabled="busy || !resourcesReady" x-text="busy ? @js(\MM\Aeris\Support\Copy::text('pages.sites.show.recovery-status.starting')) : @js(\MM\Aeris\Support\Copy::text('pages.sites.show.recovery-status.move-site'))">@copy('pages.sites.show.recovery-status.move-site')</button></div>
                </form>
            </x-aeris::modal>
        </div>
    @endif
</div>
