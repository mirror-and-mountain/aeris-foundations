@php
    $syncEndpoints = $site->environments->filter(fn ($endpoint) => $endpoint->displayStatus() === 'ready'
        && $endpoint->worker_claim_confirmed && ! $endpoint->worker_action_pending && ! $endpoint->worker_deletion_pending)->values();
    $syncSources = $syncEndpoints->map(fn ($endpoint) => [
        'name' => $endpoint->name,
        'tablesUrl' => route($routePrefix.'.sync.tables', $routeParameters + ['environment' => $endpoint->id]),
    ]);
@endphp
<section class="card" id="environment-sync">
        <h2>@copy('pages.sites.environments.sync.environment-sync') @include('aeris::guides.trigger', ['guide' => 'environments.sync.selection', 'title' => \MM\Aeris\Support\Copy::text('pages.guide-titles.site-environments.sync.selection.heading')])</h2>

        @if ($canManageSites)
            <div x-data="environmentSync(@js($syncSources), @js(old('source')), @js(old('destination')), @js(old('selection', [])), @js(config('aeris-copy.pages.sites.environments.sync.runtime')))">
                <p><button type="button" class="button-secondary" x-on:click="$refs.syncDialog.showModal()" @disabled($syncActive || $recoveryActive || $syncEndpoints->count() < 2)>@copy('pages.sites.environments.sync.sync-environments')</button></p>
                <x-aeris::modal class="dialog-md" x-ref="syncDialog" aria-labelledby="sync-heading" x-on:keydown.escape.capture.stop.prevent="if (!busy) $refs.syncDialog.close()">
                    <div class="dialog-header">
                        <h3 id="sync-heading">@copy('pages.sites.environments.sync.sync-environments')</h3>
                        <button type="button" class="dialog-close" aria-label="@copy('pages.sites.environments.sync.close')" x-on:click="$refs.syncDialog.close()" :disabled="busy">×</button>
                    </div>
                    <p>@copy('pages.sites.environments.sync.the-destination-s-selected-content-will-be-replaced-unselected-content-s')</p>
                    <form method="post" action="{{ route($routePrefix.'.sync.run', $routeParameters) }}" x-on:submit="if (busy || !canSubmit) { $event.preventDefault(); return }; busy = true">
                        @csrf
                        <fieldset>
                            <div class="sync-endpoints">
                                <label>@copy('pages.sites.environments.sync.copy-from')<select name="source" x-model="source" x-on:change="sourceChanged()" required>
                                    @foreach ($syncEndpoints as $endpoint)<option value="{{ $endpoint->name }}">{{ config('aeris-copy.pages.sites.environments.sync.environment-names.'.$endpoint->name, ucfirst($endpoint->name)) }}</option>@endforeach
                                </select></label>
                                <span aria-hidden="true">→</span>
                                <label>@copy('pages.sites.environments.sync.copy-to')<select name="destination" x-model="destination" required>
                                    @foreach ($syncEndpoints as $endpoint)<option value="{{ $endpoint->name }}" :disabled="source === @js($endpoint->name)">{{ config('aeris-copy.pages.sites.environments.sync.environment-names.'.$endpoint->name, ucfirst($endpoint->name)) }}</option>@endforeach
                                </select></label>
                            </div>
                            <h3>@copy('pages.sites.environments.sync.what-would-you-like-to-copy') @include('aeris::guides.trigger', ['guide' => 'environments.sync.database', 'title' => \MM\Aeris\Support\Copy::text('pages.guide-titles.site-environments.sync.database.heading')])</h3>
                            <div class="sync-choices">
                                @foreach (['theme' => \MM\Aeris\Support\Copy::text('pages.sites.environments.sync.theme'), 'plugins' => \MM\Aeris\Support\Copy::text('pages.sites.environments.sync.plugins'), 'uploads' => \MM\Aeris\Support\Copy::text('pages.sites.environments.sync.media-uploads')] as $choice => $label)
                                    <label class="checkbox-label"><input type="hidden" name="selection[{{ $choice }}]" value="0"><input type="checkbox" name="selection[{{ $choice }}]" value="1" x-model="{{ $choice }}">{{ $label }}</label>
                                @endforeach
                            </div>
                            <label>@copy('pages.sites.environments.sync.database')<select x-model="databaseMode" x-on:change="databaseChanged()">
                                <option value="none">@copy('pages.sites.environments.sync.don-t-copy-database-content')</option>
                                <option value="all">@copy('pages.sites.environments.sync.whole-database')</option>
                                <option value="tables">@copy('pages.sites.environments.sync.choose-tables')</option>
                            </select></label>
                            <input type="hidden" name="selection[database]" :value="databaseMode === 'all' ? '1' : '0'">
                            <div x-show="databaseMode === 'tables'" x-cloak>
                                <p class="notice">@copy('pages.sites.environments.sync.selected-tables-and-their-rows-will-be-replaced-database-content-can-inc')</p>
                                <p x-show="loading" role="status">@copy('pages.sites.environments.sync.loading-source-tables')</p>
                                <button x-show="tableError" type="button" class="button-secondary" x-on:click="loadTables()" :disabled="loading">@copy('pages.sites.environments.sync.try-again')</button>
                                <div class="sync-table-list">
                                    <template x-for="table in tables" :key="table">
                                        <label class="checkbox-label"><input type="checkbox" name="selection[tables][]" :value="table" x-model="selectedTables" :disabled="databaseMode !== 'tables' || loading"><span x-text="table"></span></label>
                                    </template>
                                </div>
                            </div>
                            <p x-show="databaseMode === 'all'" x-cloak class="notice">@copy('pages.sites.environments.sync.all-database-content-including-users-will-be-copied-the-destination-addr')</p>
                            <label class="checkbox-label"><input type="checkbox" name="overwrite_confirmation" value="1" required>@copy('pages.sites.environments.sync.i-understand-this-will-replace-selected-content-in-the-destination')</label>
                            <label x-show="destination === 'production'" x-cloak>@copy('pages.sites.environments.sync.type-production-to-approve-writing-to-production')<input name="production_confirmation" autocomplete="off" :required="destination === 'production'"></label>
                            <div class="dialog-actions">
                                <button type="button" class="button-secondary" x-on:click="$refs.syncDialog.close()" :disabled="busy" autofocus>@copy('pages.sites.environments.sync.cancel')</button>
                                <button type="submit" :disabled="busy || !canSubmit"><span class="action-spinner" x-show="busy" x-cloak aria-hidden="true"></span><span x-text="busy ? @js(\MM\Aeris\Support\Copy::text('pages.sites.environments.sync.queuing-sync')) : @js(\MM\Aeris\Support\Copy::text('pages.sites.environments.sync.back-up-and-sync'))">@copy('pages.sites.environments.sync.back-up-and-sync')</span></button>
                            </div>
                        </fieldset>
                    </form>
                </x-aeris::modal>
            </div>
        @endif
    @if (! $syncActive && $syncEndpoints->count() < 2)<p class="muted">@copy('pages.sites.environments.sync.start-two-environments-to-use-selective-sync')</p>@endif
    <div data-sync-status>
        <div class="environments-heading">
            <h3>@copy('pages.sites.environments.sync.sync-history')</h3>
            @if ($canManageSites && $syncRuns->isNotEmpty())
                <div x-data="{busy:false}">
                    <button type="button" class="button-secondary" x-on:click="$refs.clearHistory.showModal()">@copy('pages.sites.environments.sync.clear-log')</button>
                    <x-aeris::modal class="dialog-sm" x-ref="clearHistory" aria-labelledby="clear-sync-history-heading" x-on:keydown.escape.capture.stop.prevent="if (!busy) $refs.clearHistory.close()">
                        <div class="dialog-header">
                            <h3 id="clear-sync-history-heading">@copy('pages.sites.environments.sync.clear-sync-history')</h3>
                            <button type="button" class="dialog-close" aria-label="@copy('pages.sites.environments.sync.close')" x-on:click="$refs.clearHistory.close()" :disabled="busy">×</button>
                        </div>
                        <p>@copy('pages.sites.environments.sync.this-permanently-removes-completed-and-released-sync-entries-active-oper')</p>
                        <form method="post" action="{{ route($routePrefix.'.sync.history.clear', $routeParameters) }}" x-on:submit="if(busy){$event.preventDefault();return};busy=true">
                            @csrf @method('DELETE')
                            <input type="hidden" name="confirmation" value="clear">
                            <div class="dialog-actions">
                                <button type="button" class="button-secondary" x-on:click="$refs.clearHistory.close()" :disabled="busy" autofocus>@copy('pages.sites.environments.sync.cancel')</button>
                                <button type="submit" class="button-danger" :disabled="busy" x-text="busy ? @js(\MM\Aeris\Support\Copy::text('pages.sites.environments.sync.clearing')) : @js(\MM\Aeris\Support\Copy::text('pages.sites.environments.sync.clear-log'))">@copy('pages.sites.environments.sync.clear-log')</button>
                            </div>
                        </form>
                    </x-aeris::modal>
                </div>
            @endif
        </div>
        <div class="table-scroll">
        <table class="data-table" aria-label="@copy('pages.sites.environments.sync.environment-sync-history')">
            <thead><tr><th scope="col">@copy('pages.sites.environments.sync.from')</th><th scope="col">@copy('pages.sites.environments.sync.to')</th><th scope="col">@copy('pages.sites.environments.sync.content')</th><th scope="col">@copy('pages.sites.environments.sync.status')</th><th scope="col">@copy('pages.sites.environments.sync.started')</th><th scope="col">@copy('pages.sites.environments.sync.finished')</th><th scope="col">@copy('pages.sites.environments.sync.actions')</th></tr></thead>
            <tbody>
        @forelse ($syncRuns as $run)
            <tr id="sync-{{ $run->id }}" data-environment-status="{{ hash('sha256', json_encode([$run->state, $run->phase, $run->error])) }}" @if (in_array($run->state, ['queued', 'running'], true) && (! $run->error || \MM\Aeris\Support\Problems\OperationProblems::quiet($run))) data-sync-active @endif>
                <td>{{ config('aeris-copy.pages.sites.environments.sync.environment-names.'.$run->source, ucfirst($run->source)) }}</td>
                <td>{{ config('aeris-copy.pages.sites.environments.sync.environment-names.'.$run->destination, ucfirst($run->destination)) }}</td>
                <td>
                    @if ($run->selection)
                        {{ collect(['theme' => \MM\Aeris\Support\Copy::text('pages.sites.environments.sync.theme'), 'plugins' => \MM\Aeris\Support\Copy::text('pages.sites.environments.sync.plugins'), 'uploads' => \MM\Aeris\Support\Copy::text('pages.sites.environments.sync.media-uploads'), 'database' => \MM\Aeris\Support\Copy::text('pages.sites.environments.sync.whole-database')])->filter(fn ($label, $key) => $run->selection[$key] ?? false)->values()->join(', ') }}
                        @if (! empty($run->selection['tables']))
                            @copy('pages.sites.environments.sync.value-value2-selected-tables', ['value' => collect(['theme', 'plugins', 'uploads', 'database'])->contains(fn ($key) => $run->selection[$key] ?? false) ? ', ' : '', 'value2' => count($run->selection['tables'])])
                        @endif
                    @else
                        @copy('pages.sites.environments.sync.legacy-synchronization')
                    @endif
                </td>
                <td>
                    <span class="status status-{{ $run->state }}">{{ config('aeris-copy.pages.sites.environments.sync.states.'.$run->state, ucfirst($run->state)) }}</span>
                    @if (in_array($run->state, ['queued', 'running'], true) && \MM\Aeris\Support\Problems\OperationProblems::quiet($run))
                        <span class="site-meta">@copy('pages.shared.jobs.phases.retrying')</span>
                    @elseif (in_array($run->state, ['queued', 'running'], true) && ! $run->error)
                        <span class="site-meta">{{ $run->phase === 'safety_backup' ? \MM\Aeris\Support\Copy::text('pages.sites.environments.sync.saving-destination-safety-backup') : \MM\Aeris\Support\Copy::text('pages.sites.environments.sync.copying-selected-content') }}</span>
                    @endif
                </td>
                <td>{{ \MM\Aeris\Support\PortalLocale::date($run->created_at, 'Y-m-d H:i T', 'LLL z') }}</td>
                <td>{{ \MM\Aeris\Support\PortalLocale::date($run->finished_at, 'Y-m-d H:i T', 'LLL z') ?? '-' }}</td>
                <td>
                @if ($canManageSites && \MM\Aeris\Sites\Services\IssueActions::ready('sync.check', $site, $run))
                    <form method="post" action="{{ route($routePrefix.'.sync.reconcile', $routeParameters + ['run' => $run->id]) }}" x-data="{busy:false}" x-on:submit="if(busy){$event.preventDefault();return};busy=true">
                        @csrf
                        <button class="button-secondary" :disabled="busy">@copy('pages.sites.environments.sync.check-sync-status')</button>
                    </form>
                    @if (\MM\Aeris\Sites\Services\IssueActions::ready('sync.resume', $site, $run))
                        <form method="post" action="{{ route($routePrefix.'.sync.reconcile', $routeParameters + ['run' => $run->id]) }}" x-data="{busy:false}" x-on:submit="if(busy){$event.preventDefault();return};busy=true">
                            @csrf
                            <input type="hidden" name="resume_monitoring" value="1">
                            <button class="button-secondary" :disabled="busy">@copy('pages.sites.environments.sync.resume-monitoring')</button>
                        </form>
                    @endif
                @endif
                @if ($canManageSites && ! ($customerView ?? false) && \MM\Aeris\Sites\Services\IssueActions::ready('sync.release', $site, $run))
                    <div x-data="{busy:false}">
                        <button class="button-secondary" type="button" x-on:click="$refs.releaseSync.showModal()">@copy('pages.sites.environments.sync.release-after-inspection')</button>
                        <x-aeris::modal class="dialog-sm" x-ref="releaseSync" aria-labelledby="sync-release-{{ $run->id }}" x-on:keydown.escape.capture.stop.prevent="if(!busy) $refs.releaseSync.close()">
                            <h3 id="sync-release-{{ $run->id }}">@copy('pages.sites.environments.sync.release-synchronization')</h3>
                            <p>@copy('pages.sites.environments.sync.inspect-destination-files-and-database-first-this-settles-the-original-o')</p>
                            <form method="post" action="{{ route($routePrefix.'.sync.release', $routeParameters + ['run' => $run->id]) }}" x-on:submit="if(busy){$event.preventDefault();return};busy=true">
                                @csrf
                                <label class="checkbox-label"><input type="checkbox" name="inspected" value="1" required>@copy('pages.sites.environments.sync.i-inspected-the-worker-and-destination-and-confirmed-all-related-work-ha')</label>
                                <label>@copy('pages.sites.environments.sync.type-value', ['value' => $site->slug])<input name="confirmation" required></label>
                                <div class="dialog-actions"><button type="button" class="button-secondary" x-on:click="$refs.releaseSync.close()" :disabled="busy">@copy('pages.sites.environments.sync.cancel')</button><button type="submit" :disabled="busy">@copy('pages.sites.environments.sync.release-operation')</button></div>
                            </form>
                        </x-aeris::modal>
                    </div>
                @endif
                </td>
            </tr>
        @empty
            <tr><td colspan="7" class="muted">@copy('pages.sites.environments.sync.no-synchronizations-yet')</td></tr>
        @endforelse
            </tbody>
        </table>
        </div>
    </div>
</section>
