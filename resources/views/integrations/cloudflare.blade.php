@extends('aeris::sites.layout')
@section('title', \MM\Aeris\Support\Copy::text('integrations.cloudflare.text-cloudflare-integration'))
@section('content')
    @php
        $messages = [];
        foreach ($deployments as $deployment) {
            $workerName = $workers->firstWhere('id', $deployment->worker_connection_id)?->name ?? $deployment->worker_key;
            $stateMessage = match ($deployment->state) {
                'uncertain' => \MM\Aeris\Support\Copy::text('integrations.cloudflare.p-tunnel-creation-could-not-be-confirmed-it'),
                'creating' => \MM\Aeris\Support\Copy::text('integrations.cloudflare.p-tunnel-creation-is-still-in-progress-or'),
                'starting', 'stopping', 'deleting' => \MM\Aeris\Support\Copy::text('integrations.cloudflare.p-this-tunnel-operation-is-not-confirmed-stop'),
                default => null,
            };
            if ($stateMessage) $messages[] = $workerName.': '.$stateMessage;
            if ($deployment->error) $messages[] = $workerName.': '.$deployment->error;
            foreach ($deployment->routes as $route) {
                if ($route->state !== 'configured') {
                    $messages[] = \MM\Aeris\Support\Copy::text('integrations.cloudflare.p-route').' '.$route->hostname.' '
                        .\MM\Aeris\Support\Copy::text('integrations.cloudflare.p-needs-attention').$route->state
                        .\MM\Aeris\Support\Copy::text('integrations.cloudflare.p-inspect-it-before-retrying-or-deleting-it');
                }
                if ($route->error) $messages[] = $route->hostname.': '.$route->error;
            }
        }
    @endphp
    @include('aeris::components.notice-source', ['modelMessages' => $messages, 'noticeSource' => 'cloudflare'])
    @include('aeris::settings.navigation', ['activeTab' => 'integrations'])
    <p><a href="{{ route('settings.integrations') }}">@copy('integrations.cloudflare.a-back-to-integrations')</a></p>
    <h2>@copy('integrations.cloudflare.text-cloudflare') @include('aeris::guides.trigger', ['guide' => 'integrations.cloudflare.overview', 'title' => \MM\Aeris\Support\Copy::text('integrations.cloudflare.text-cloudflare')])</h2>
    <div class="cloudflare-integration" x-data="cloudflareIntegration(@js([
            'domainsEnabled' => (string) old('enabled', (int) ($integration?->settings['domains_enabled'] ?? $integration?->enabled ?? false)),
            'storageEnabled' => (string) old('storage_enabled', (int) ($integration?->settings['storage_enabled'] ?? false)),
            'backupStorage' => old('backup_storage', $integration?->settings['backup_storage'] ?? 'aeris'),
            'disconnectCleanup' => '0',
            'testConnectionUrl' => route('integrations.cloudflare.connection.test'),
            'copy' => config('aeris-copy.integrations.cloudflare.runtime'),
        ]))">
        <section class="card">
        <h2>@copy('integrations.cloudflare.text-cloudflare-account') @include('aeris::guides.trigger', ['guide' => 'integrations.cloudflare.account', 'title' => \MM\Aeris\Support\Copy::text('integrations.cloudflare.text-cloudflare-account')])</h2>
        @if ($connected)
        <p class="notice" role="status">@copy('integrations.cloudflare.p-connected')</p>
        @if ($integration?->settings['cleanup_pending'] ?? false)<p class="notice" role="alert">@copy('integrations.cloudflare.cleanup-pending')</p>@endif
        <label for="account_id">@copy('integrations.cloudflare.label-account-id')</label>
        <input id="account_id" value="{{ $integration->settings['account_id'] }}" readonly>
        <label for="token">@copy('integrations.cloudflare.label-api-token')</label>
        <input id="token" value="{{ \MM\Aeris\Support\Copy::text('integrations.cloudflare.token-stored') }}" readonly>
        <div class="form-actions"><button type="button" class="button-secondary" x-on:click="$refs.disconnect.querySelector('form').reset(); disconnectCleanup = '0'; $refs.disconnect.showModal()">@copy('integrations.cloudflare.button-disconnect')</button></div>
        @else
        <form method="post" action="{{ route('integrations.cloudflare.connection.store') }}" x-ref="connection" x-on:submit="if(!verification || testingConnection) $event.preventDefault()">
            @csrf
            <label for="account_id">@copy('integrations.cloudflare.label-account-id')</label>
            <input id="account_id" name="account_id" value="{{ old('account_id') }}" maxlength="32" required :readonly="testingConnection" x-on:input="resetConnectionTest()">
            <label for="token">@copy('integrations.cloudflare.label-api-token')</label>
            <input id="token" name="token" type="password" autocomplete="new-password" required :readonly="testingConnection" x-on:input="resetConnectionTest()">
            <input type="hidden" name="verification" :value="verification">
            <div class="form-actions">
            <button type="button" :disabled="testingConnection" x-on:click="testConnection()" x-text="testingConnection ? @js(\MM\Aeris\Support\Copy::text('integrations.cloudflare.action-testing')) : @js(\MM\Aeris\Support\Copy::text('integrations.cloudflare.action-test-connection'))">@copy('integrations.cloudflare.action-test-connection')</button>
            <template x-if="verification"><button type="submit">@copy('integrations.cloudflare.button-connect')</button></template>
            </div>
        </form>
        @endif
        </section>
        @if (! $connected)<p class="notice">@copy('integrations.cloudflare.p-connect-your-cloudflare-account-above-before-configuring')</p>@endif
        <div class="dashboard-grid">
        <form class="card" method="post" action="{{ route('integrations.cloudflare.save') }}" x-data="{busy:false,dirty:false}" x-on:submit="if(busy){$event.preventDefault();return};$refs.operation.value=$event.submitter?.value || 'save';busy=true">
        @csrf @method('PUT')
        <input type="hidden" name="service" value="domains">
        <input type="hidden" name="operation" value="save" x-ref="operation">
        <fieldset style="border:0;padding:0;min-width:0" @disabled(! $connected)>
        <legend><h2>@copy('integrations.cloudflare.text-domains-and-tunnels') @include('aeris::guides.trigger', ['guide' => 'integrations.cloudflare.domains', 'title' => \MM\Aeris\Support\Copy::text('integrations.cloudflare.text-domains-and-tunnels')])</h2></legend>
        <div x-on:input="dirty=true">
        <label for="zone_id">@copy('integrations.cloudflare.label-zone-id')</label>
        <input id="zone_id" name="zone_id" value="{{ $zoneLocked ? ($integration?->settings['zone_id'] ?? '') : old('zone_id', $integration?->settings['zone_id'] ?? '') }}" maxlength="32" @readonly($zoneLocked) @if($zoneLocked) aria-describedby="cloudflare-zone-lock" @endif>
        </div>
        @if ($zoneLocked)<p class="notice" id="cloudflare-zone-lock">@copy('integrations.cloudflare.zone-locked')</p>@endif
        <div class="form-actions"><button type="submit" value="test" :disabled="busy" x-text="busy ? @js(\MM\Aeris\Support\Copy::text('integrations.cloudflare.action-working')) : @js(\MM\Aeris\Support\Copy::text('integrations.cloudflare.action-test-and-save-configuration'))">@copy('integrations.cloudflare.action-test-and-save-configuration')</button></div>
        <p x-cloak x-show="dirty" class="notice">@copy('integrations.cloudflare.p-configuration-changed-test-and-save-it-again')</p>
        @if ($zoneReady)
        <div x-show="!dirty">
            <p class="notice">@copy('integrations.cloudflare.p-zone-access-verified-tunnel-and-dns-write')</p>
            <label for="enabled">@copy('integrations.cloudflare.label-domains-and-tunnel-provisioning')</label>
            <select id="enabled" name="enabled" x-model="domainsEnabled">
                <option value="0" @disabled($domainsInUse)>@copy('integrations.cloudflare.option-disabled')</option>
                <option value="1" @selected(old('enabled', $integration?->settings['domains_enabled'] ?? $integration?->enabled) == 1)>@copy('integrations.cloudflare.option-enabled')</option>
            </select>
            @if ($domainsInUse)<p class="notice">@copy('workers.routing.in-use-notice')</p>@endif
            <div class="form-actions"><button type="submit" value="save" :disabled="busy || dirty">@copy('integrations.cloudflare.button-save-domains-settings')</button></div>
        </div>
        @endif
        </fieldset>
        </form>
        <form class="card" method="post" action="{{ route('integrations.cloudflare.save') }}" x-data="{busy:false,dirty:false}" x-on:submit="if(busy){$event.preventDefault();return};$refs.operation.value=$event.submitter?.value || 'save';busy=true">
        @csrf @method('PUT')
        <input type="hidden" name="service" value="storage">
        <input type="hidden" name="operation" value="save" x-ref="operation">
        <fieldset style="border:0;padding:0;min-width:0" @disabled(! $connected)>
            <legend><h2>@copy('integrations.cloudflare.text-backup-storage') @include('aeris::guides.trigger', ['guide' => 'integrations.cloudflare.storage', 'title' => \MM\Aeris\Support\Copy::text('integrations.cloudflare.text-backup-storage')])</h2></legend>
            <div x-on:input="dirty=true">
                <label for="r2_bucket">@copy('integrations.cloudflare.label-private-r2-bucket')</label>
                <input id="r2_bucket" name="r2_bucket" value="{{ old('r2_bucket', $r2Profile['bucket'] ?? '') }}" maxlength="63" placeholder="{{ \MM\Aeris\Support\Copy::text('integrations.cloudflare.placeholder-aeris-backups') }}">
                <label for="r2_access_key_id">@copy('integrations.cloudflare.label-r2-access-key-id')</label>
                <input id="r2_access_key_id" name="r2_access_key_id" type="password" autocomplete="new-password">
                <label for="r2_secret_access_key">@copy('integrations.cloudflare.label-r2-secret-access-key')</label>
                <input id="r2_secret_access_key" name="r2_secret_access_key" type="password" autocomplete="new-password">
            </div>
            <div class="form-actions"><button type="submit" value="test" :disabled="busy" x-text="busy ? @js(\MM\Aeris\Support\Copy::text('integrations.cloudflare.action-working')) : @js(\MM\Aeris\Support\Copy::text('integrations.cloudflare.action-test-and-save-configuration'))">@copy('integrations.cloudflare.action-test-and-save-configuration')</button></div>
            <p x-cloak x-show="dirty" class="notice">@copy('integrations.cloudflare.p-configuration-changed-test-and-save-it-again')</p>
            @if (($integration?->settings['storage_verified'] ?? false) || ($integration?->settings['storage_enabled'] ?? false))
            <div x-show="!dirty">
            @if ($integration?->settings['storage_verified'] ?? false)<p class="notice">@copy('integrations.cloudflare.p-private-r2-upload-read-and-cleanup-verified')</p>@else<p class="notice">@copy('integrations.cloudflare.p-test-the-saved-configuration-before-enabling-or')</p>@endif
            <label for="storage_enabled">@copy('integrations.cloudflare.label-cloudflare-r2-storage')</label>
            <select id="storage_enabled" name="storage_enabled" x-model="storageEnabled" x-on:change="if(storageEnabled === '0') backupStorage = 'aeris'">
                <option value="0">@copy('integrations.cloudflare.option-disabled')</option><option value="1" @selected(old('storage_enabled', $integration?->settings['storage_enabled'] ?? false) == 1)>@copy('integrations.cloudflare.option-enabled')</option>
            </select>
            <label for="backup_storage">@copy('integrations.cloudflare.label-store-new-backups-in')</label>
            <select id="backup_storage" name="backup_storage" x-model="backupStorage">
                <option value="aeris">@copy('integrations.cloudflare.option-aeris-storage-driver')</option>
                <option value="r2" :disabled="storageEnabled !== '1'" @selected(old('backup_storage', $integration?->settings['backup_storage'] ?? 'aeris') === 'r2')>@copy('integrations.cloudflare.option-cloudflare-r2')</option>
            </select>
            <div class="form-actions"><button type="submit" value="save" :disabled="busy || dirty">@copy('integrations.cloudflare.button-save-storage-settings')</button></div>
            </div>
            @endif
        </fieldset>
        </form>
        </div>
    <h2>@copy('integrations.cloudflare.text-workers-and-domain-readiness') @include('aeris::guides.trigger', ['guide' => 'integrations.cloudflare.workers', 'title' => \MM\Aeris\Support\Copy::text('integrations.cloudflare.text-workers-and-domain-readiness')])</h2>
    <div class="table-scroll">
    <table class="site-table">
        <thead><tr><th>@copy('integrations.cloudflare.th-worker')</th><th>@copy('workers.routing.heading')</th><th>@copy('workers.routing.status-heading')</th><th>@copy('integrations.cloudflare.th-managed-tunnel')</th><th>@copy('integrations.cloudflare.th-last-checked')</th><th>@copy('integrations.cloudflare.th-actions')</th></tr></thead>
        <tbody>
        @forelse ($workers as $worker)
            @php
                $capability = app(\MM\Aeris\Services\CloudflareWorkerCompatibility::class)->status($worker);
                $deployment = $deployments->firstWhere('worker_connection_id', $worker->id);
                $connector = $worker->cloudflare_connector_status ?? [];
                $hasConnector = ($connector['running'] ?? false) || filled($connector['tunnel_id'] ?? null);
                $canSetUp = $connected && $zoneReady && ($integration?->settings['domains_enabled'] ?? $integration?->enabled);
            @endphp
            <tr>
                <td>{{ $worker->name }}</td>
                <td>{{ \MM\Aeris\Support\Copy::text($worker->cloudflare_enabled ? 'workers.routing.cloudflare-label' : 'workers.routing.local-label') }}</td>
                <td><span class="status status-{{ $capability['operational'] ? 'ready' : ($capability['mode'] === 'cloudflare' ? 'failed' : 'stopped') }}">{{ \MM\Aeris\Support\Copy::text('workers.routing.states.'.($capability['mode'] === 'local' ? 'local' : ($capability['operational'] ? 'operational' : 'not-operational'))) }}</span><br><small>{{ $capability['routing_message'] }}</small><br><small>{{ $capability['message'] }}</small></td>
                <td>
                    @if ($deployment)
                        @if (! in_array($deployment->state, ['configured', 'running'], true))
                            @copy('integrations.cloudflare.td-needs-attention') {{ $deployment->state }}@copy('integrations.cloudflare.td-inspect-worker-and-cloudflare')
                        @elseif (($connector['running'] ?? false) && ($connector['tunnel_id'] ?? null) === $deployment->tunnel_id)
                            @copy('integrations.cloudflare.td-running-at-last-check')
                        @elseif (filled($connector['tunnel_id'] ?? null) && $connector['tunnel_id'] !== $deployment->tunnel_id)
                            @copy('integrations.cloudflare.td-different-connector-needs-review')
                        @else
                            @copy('integrations.cloudflare.td-configured-connector-not-confirmed-running')
                        @endif
                    @elseif ($hasConnector)
                        @copy('integrations.cloudflare.td-existing-connector-needs-review-before-setup')
                    @else
                        @copy('integrations.cloudflare.td-no-managed-tunnel')
                    @endif
                </td>
                <td>{{ $worker->cloudflare_checked_at?->diffForHumans() ?? \MM\Aeris\Support\Copy::text('integrations.cloudflare.text-never') }}</td>
                <td x-data="{busy:false,mode:@js($worker->cloudflare_enabled ? 'cloudflare' : 'local')}" x-on:pageshow.window="if ($event.persisted) busy=false">
                    <div class="site-action-bar worker-routing-actions">
                    <form method="post" action="{{ route('integrations.cloudflare.workers.check', $worker) }}" x-data="{busy:false}" x-on:submit="busy=true">
                        @csrf <button type="submit" class="icon-action" :disabled="busy" title="@copy('integrations.cloudflare.action-test-compatibility')" aria-label="@copy('workers.routing.test-worker', ['worker' => $worker->name])">
                            <svg class="site-action-icon" aria-hidden="true" x-show="!busy"><use href="#icon-refresh"></use></svg>
                            <span class="site-action-spinner" role="status" x-cloak x-show="busy"><span class="sr-only">@copy('integrations.cloudflare.action-testing')</span></span>
                        </button>
                    </form>
                    <button type="button" class="icon-action" x-cloak x-on:click="$refs.modeDialog.showModal()" title="@copy('workers.routing.change-mode')" aria-label="@copy('workers.routing.change-mode-for', ['worker' => $worker->name])"><svg class="site-action-icon" aria-hidden="true"><use href="#icon-settings"></use></svg></button>
                    </div>
                    <x-aeris::modal class="confirmation-dialog" x-ref="modeDialog" aria-labelledby="worker-mode-heading-{{ $worker->id }}" x-on:cancel="if(busy) $event.preventDefault()" x-on:click="if($event.target === $el && !busy) $el.close()">
                        <div class="policy-dialog-header">
                            <h3 id="worker-mode-heading-{{ $worker->id }}">@copy('workers.routing.change-mode-for', ['worker' => $worker->name])</h3>
                            <button type="button" class="policy-close" aria-label="@copy('sites.environment-card.close')" x-on:click="$refs.modeDialog.close()" :disabled="busy">×</button>
                        </div>
                    <form method="post" action="{{ route('integrations.cloudflare.workers.save', $worker) }}" x-on:submit="if(busy){$event.preventDefault();return};busy=true">
                        @csrf @method('PUT')
                        <p>@copy('workers.routing.mode-effect')</p>
                        <label for="worker-mode-{{ $worker->id }}">@copy('workers.routing.heading')</label>
                        <select id="worker-mode-{{ $worker->id }}" name="mode" x-model="mode" aria-describedby="worker-mode-impact-{{ $worker->id }}">
                            <option value="local" @selected(! $worker->cloudflare_enabled)>@copy('workers.routing.local-label')</option>
                            <option value="cloudflare" @selected($worker->cloudflare_enabled) @disabled(! $canSetUp || $capability['compatible'] !== true)>@copy('workers.routing.cloudflare-label')</option>
                        </select>
                        <div id="worker-mode-impact-{{ $worker->id }}" aria-live="polite">
                            @if (($workerEnvironmentCounts[$worker->id] ?? 0) > 0)
                                <p class="notice" x-cloak x-show="mode !== @js($worker->cloudflare_enabled ? 'cloudflare' : 'local')">@copy('workers.routing.existing-environments', ['count' => $workerEnvironmentCounts[$worker->id]])</p>
                            @endif
                            <p class="notice" x-cloak x-show="mode === 'local' && mode !== @js($worker->cloudflare_enabled ? 'cloudflare' : 'local')">@copy('workers.routing.local-warning')</p>
                        </div>
                        <div class="policy-dialog-actions">
                            <button type="button" class="button-secondary" autofocus :disabled="busy" x-on:click="$refs.modeDialog.close()">@copy('integrations.cloudflare.button-cancel')</button>
                            <button type="submit" :disabled="busy || mode === @js($worker->cloudflare_enabled ? 'cloudflare' : 'local')">@copy('workers.routing.save')</button>
                        </div>
                    </form>
                    </x-aeris::modal>
                </td>
            </tr>
        @empty
            <tr><td colspan="6">@copy('integrations.cloudflare.td-no-registered-workers')</td></tr>
        @endforelse
        </tbody>
    </table>
    </div>
    <x-aeris::modal x-ref="disconnect" x-on:cancel="if(disconnecting) $event.preventDefault()" x-on:click="if($event.target === $el && !disconnecting) $el.close()" aria-labelledby="disconnect-cloudflare-title">
        <div class="policy-dialog-header">
            <h3 id="disconnect-cloudflare-title">@copy('integrations.cloudflare.h2-disconnect-cloudflare')</h3>
            <button type="button" class="policy-close" aria-label="@copy('sites.environment-card.close')" x-on:click="$refs.disconnect.close()" :disabled="disconnecting">×</button>
        </div>
        <p x-show="disconnectCleanup === '0'">@copy('integrations.cloudflare.p-this-removes-all-saved-cloudflare-settings-and')</p>
        <form method="post" action="{{ route('integrations.cloudflare.connection.destroy') }}" x-on:submit="if(disconnecting){$event.preventDefault();return};disconnecting=true">
            @csrf @method('DELETE')
            <input type="hidden" name="confirmed" value="1">
            <label for="cloudflare-disconnect-mode">@copy('integrations.cloudflare.disconnect-mode')</label>
            <select id="cloudflare-disconnect-mode" name="cleanup" x-model="disconnectCleanup" :aria-disabled="disconnecting">
                <option value="0">@copy('integrations.cloudflare.action-disconnect-cloudflare')</option>
                <option value="1">@copy('integrations.cloudflare.action-disconnect-cleanup')</option>
            </select>
            <div x-show="disconnectCleanup === '1'" x-cloak>
                <p class="notice">@copy('integrations.cloudflare.cleanup-warning')</p>
                <label>@copy('integrations.cloudflare.cleanup-type-confirmation', ['confirmation' => \MM\Aeris\Support\Copy::text('integrations.cloudflare.cleanup-confirmation-word')])
                    <input name="cleanup_confirmation" :required="disconnectCleanup === '1'" :disabled="disconnectCleanup !== '1'" autocomplete="off">
                </label>
            </div>
            <div class="policy-dialog-actions">
                <button type="button" class="button-secondary" :disabled="disconnecting" x-on:click="$refs.disconnect.close()">@copy('integrations.cloudflare.button-cancel')</button>
                <button type="submit" class="button button-danger" :disabled="disconnecting" x-text="disconnecting ? @js(\MM\Aeris\Support\Copy::text('integrations.cloudflare.action-disconnecting')) : (disconnectCleanup === '1' ? @js(\MM\Aeris\Support\Copy::text('integrations.cloudflare.action-disconnect-cleanup')) : @js(\MM\Aeris\Support\Copy::text('integrations.cloudflare.action-disconnect-cloudflare')))">@copy('integrations.cloudflare.action-disconnect-cloudflare')</button>
            </div>
        </form>
    </x-aeris::modal>
    @if (($integration?->settings['domains_enabled'] ?? $integration?->enabled) || $deployments->isNotEmpty())
    <h2>@copy('integrations.cloudflare.text-worker-tunnel-status') @include('aeris::guides.trigger', ['guide' => 'integrations.cloudflare.tunnels', 'title' => \MM\Aeris\Support\Copy::text('integrations.cloudflare.text-worker-tunnel-status')])</h2>
    @forelse ($deployments as $deployment)
        <div class="card">
            <strong>{{ $workers->firstWhere('id', $deployment->worker_connection_id)?->name ?? $deployment->worker_key }}</strong> · {{ $deployment->state }}
        </div>
    @empty
        <p>@copy('integrations.cloudflare.p-no-managed-tunnels-yet-they-are-created')</p>
    @endforelse
    <p><a href="{{ route('settings.cloudflare') }}">@copy('integrations.cloudflare.a-cloudflare-for-saas-diagnostics')</a></p>
    @endif
    </div>
@endsection
