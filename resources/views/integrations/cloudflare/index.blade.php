@extends('aeris::layouts.app')
@section('title', \MM\Aeris\Support\Copy::text('pages.integrations.cloudflare.text-cloudflare-integration'))
@section('content')
    @php
        $messages = [];
        foreach ($deployments as $deployment) {
            $workerName = $workers->firstWhere('id', $deployment->worker_connection_id)?->name ?? $deployment->worker_key;
            $stateMessage = match ($deployment->state) {
                'uncertain' => \MM\Aeris\Support\Copy::text('pages.integrations.cloudflare.p-tunnel-creation-could-not-be-confirmed-it'),
                'creating' => \MM\Aeris\Support\Copy::text('pages.integrations.cloudflare.p-tunnel-creation-is-still-in-progress-or'),
                'starting', 'stopping', 'deleting' => \MM\Aeris\Support\Copy::text('pages.integrations.cloudflare.p-this-tunnel-operation-is-not-confirmed-stop'),
                default => null,
            };
            if ($stateMessage) $messages[] = $workerName.': '.$stateMessage;
            if ($deployment->error) $messages[] = $workerName.': '.$deployment->error;
            foreach ($deployment->routes as $route) {
                if ($route->state !== 'configured') {
                    $messages[] = \MM\Aeris\Support\Copy::text('pages.integrations.cloudflare.p-route').' '.$route->hostname.' '
                        .\MM\Aeris\Support\Copy::text('pages.integrations.cloudflare.p-needs-attention').$route->state
                        .\MM\Aeris\Support\Copy::text('pages.integrations.cloudflare.p-inspect-it-before-retrying-or-deleting-it');
                }
                if ($route->error) $messages[] = $route->hostname.': '.$route->error;
            }
        }
    @endphp
    @include('aeris::components.notice-source', ['modelMessages' => $messages, 'noticeSource' => 'cloudflare'])
    @include('aeris::settings.navigation', ['activeTab' => 'integrations'])
    <p><a href="{{ route('settings.integrations') }}">@copy('pages.integrations.cloudflare.a-back-to-integrations')</a></p>
    <h2>@copy('pages.integrations.cloudflare.text-cloudflare') @include('aeris::guides.trigger', ['guide' => 'integrations.cloudflare.overview', 'title' => \MM\Aeris\Support\Copy::text('pages.integrations.cloudflare.text-cloudflare')])</h2>
    <div class="cloudflare-integration" x-data="cloudflareIntegration(@js([
            'domainsEnabled' => (string) old('enabled', (int) ($integration?->settings['domains_enabled'] ?? $integration?->enabled ?? false)),
            'storageEnabled' => (string) old('storage_enabled', (int) ($integration?->settings['storage_enabled'] ?? false)),
            'backupStorage' => old('backup_storage', $r2Default),
            'disconnectCleanup' => '0',
            'testConnectionUrl' => route('integrations.cloudflare.connection.test'),
            'copy' => config('aeris-copy.pages.integrations.cloudflare.runtime'),
        ]))">
        <section class="card">
        <h2>@copy('pages.integrations.cloudflare.text-cloudflare-account') @include('aeris::guides.trigger', ['guide' => 'integrations.cloudflare.account', 'title' => \MM\Aeris\Support\Copy::text('pages.integrations.cloudflare.text-cloudflare-account')])</h2>
        @if ($connected)
        <p class="configuration-notice" style="margin-top:-0.5rem" role="status">@copy('pages.integrations.cloudflare.p-connected')</p>
        @if ($integration?->settings['cleanup_pending'] ?? false)<p class="notice" role="alert">@copy('pages.integrations.cloudflare.cleanup-pending')</p>@endif
        <label for="account_id">@copy('pages.integrations.cloudflare.label-account-id')</label>
        <input id="account_id" value="{{ $integration->settings['account_id'] }}" readonly>
        <label for="token">@copy('pages.integrations.cloudflare.label-api-token')</label>
        <input id="token" value="{{ \MM\Aeris\Support\Copy::text('pages.integrations.cloudflare.token-stored') }}" readonly>
        <div class="form-actions"><button type="button" class="button-secondary" x-on:click="$refs.disconnect.querySelector('form').reset(); disconnectCleanup = '0'; $refs.disconnect.showModal()">@copy('pages.integrations.cloudflare.button-disconnect')</button></div>
        @else
        <form method="post" action="{{ route('integrations.cloudflare.connection.store') }}" x-ref="connection" x-on:submit="if(!verification || testingConnection) $event.preventDefault()">
            @csrf
            <label for="account_id">@copy('pages.integrations.cloudflare.label-account-id')</label>
            <input id="account_id" name="account_id" value="{{ old('account_id') }}" maxlength="32" required :readonly="testingConnection" x-on:input="resetConnectionTest()">
            <label for="token">@copy('pages.integrations.cloudflare.label-api-token')</label>
            <input id="token" name="token" type="password" autocomplete="new-password" required :readonly="testingConnection" x-on:input="resetConnectionTest()">
            <input type="hidden" name="verification" :value="verification">
            <div class="form-actions">
            <button type="button" :disabled="testingConnection" x-on:click="testConnection()" x-text="testingConnection ? @js(\MM\Aeris\Support\Copy::text('pages.integrations.cloudflare.action-testing')) : @js(\MM\Aeris\Support\Copy::text('pages.integrations.cloudflare.action-test-connection'))">@copy('pages.integrations.cloudflare.action-test-connection')</button>
            <template x-if="verification"><button type="submit">@copy('pages.integrations.cloudflare.button-connect')</button></template>
            </div>
        </form>
        @endif
        </section>
        @if (! $connected)<p class="notice">@copy('pages.integrations.cloudflare.p-connect-your-cloudflare-account-above-before-configuring')</p>@endif
        <form class="card cloudflare-settings-card" method="post" action="{{ route('integrations.cloudflare.save') }}" x-data="{busy:false,dirty:false}" x-on:submit="if(busy){$event.preventDefault();return};$refs.operation.value=$event.submitter?.value || 'save';busy=true">
        @csrf @method('PUT')
        <input type="hidden" name="service" value="domains">
        <input type="hidden" name="operation" value="save" x-ref="operation">
        <fieldset class="mt-0" @disabled(! $connected)>
        <legend><h2>@copy('pages.integrations.cloudflare.text-domains-and-tunnels') @include('aeris::guides.trigger', ['guide' => 'integrations.cloudflare.domains', 'title' => \MM\Aeris\Support\Copy::text('pages.integrations.cloudflare.text-domains-and-tunnels')])</h2></legend>
        <div class="cloudflare-configuration-fields" x-on:input="dirty=true">
        <label for="zone_id">@copy('pages.integrations.cloudflare.label-zone-id')</label>
        <input id="zone_id" name="zone_id" value="{{ $zoneLocked ? ($integration?->settings['zone_id'] ?? '') : old('zone_id', $integration?->settings['zone_id'] ?? '') }}" maxlength="32" @readonly($zoneLocked) @if($zoneLocked) aria-describedby="cloudflare-zone-lock" @endif>
        </div>
        @if ($zoneLocked)<p class="configuration-notice" id="cloudflare-zone-lock">@copy('pages.integrations.cloudflare.zone-locked')</p>@endif
        <div class="form-actions"><button type="submit" value="test" :disabled="busy" x-text="busy ? @js(\MM\Aeris\Support\Copy::text('pages.integrations.cloudflare.action-working')) : @js(\MM\Aeris\Support\Copy::text('pages.integrations.cloudflare.action-test-and-save-configuration'))">@copy('pages.integrations.cloudflare.action-test-and-save-configuration')</button></div>
        <p x-cloak x-show="dirty" class="configuration-notice">@copy('pages.integrations.cloudflare.p-configuration-changed-test-and-save-it-again')</p>
        @if ($zoneReady)
        <div class="cloudflare-service-settings" x-show="!dirty">
            <p class="configuration-notice">@copy('pages.integrations.cloudflare.p-zone-access-verified-tunnel-and-dns-write')</p>
            <label for="enabled">@copy('pages.integrations.cloudflare.label-domains-and-tunnel-provisioning')</label>
            <select id="enabled" name="enabled" x-model="domainsEnabled">
                <option value="0" @disabled($domainsInUse)>@copy('pages.integrations.cloudflare.option-disabled')</option>
                <option value="1" @selected(old('enabled', $integration?->settings['domains_enabled'] ?? $integration?->enabled) == 1)>@copy('pages.integrations.cloudflare.option-enabled')</option>
            </select>
            @if ($domainsInUse)<p class="configuration-notice">@copy('pages.workers.routing.in-use-notice')</p>@endif
            <div class="form-actions"><button type="submit" value="save" :disabled="busy || dirty">@copy('pages.integrations.cloudflare.button-save-domains-settings')</button></div>
        </div>
        @endif
        </fieldset>
        </form>
        <div class="card cloudflare-settings-card" x-data="{busy:false}">
        <div class="card-header">
            <h2>@copy('pages.integrations.cloudflare.text-backup-storage') @include('aeris::guides.trigger', ['guide' => 'integrations.cloudflare.storage', 'title' => \MM\Aeris\Support\Copy::text('pages.integrations.cloudflare.text-backup-storage')])</h2>
            <button type="button" class="button-secondary" x-cloak x-on:click="$refs.addBucket.showModal()" @disabled(! $connected)>@copy('pages.integrations.cloudflare.r2-add-bucket-button')</button>
        </div>
        <div class="table-scroll">
            <table class="data-table">
                <thead><tr><th>@copy('pages.integrations.cloudflare.r2-bucket-heading')</th><th>@copy('pages.integrations.cloudflare.r2-status-heading')</th></tr></thead>
                <tbody>
                @forelse ($r2Locations as $handle => $label)
                    <tr><td>{{ $label }}</td><td>@copy('pages.integrations.cloudflare.r2-verified')</td></tr>
                @empty
                    <tr><td colspan="2">@copy('pages.integrations.cloudflare.r2-no-buckets')</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        @php
            $reopenBucketModal = $connected && $errors->any() && old('service') === 'storage' && old('operation') === 'test';
        @endphp
        <x-aeris::modal x-ref="addBucket" aria-labelledby="add-r2-bucket-heading"
            x-on:cancel="if(busy) $event.preventDefault()" x-on:click="if($event.target === $el && !busy) $el.close()"
            x-init="if ({{ $reopenBucketModal ? 'true' : 'false' }}) $nextTick(() => $el.showModal())">
            <div class="dialog-header">
                <h3 id="add-r2-bucket-heading">@copy('pages.integrations.cloudflare.r2-add-bucket')</h3>
                <button type="button" class="dialog-close" aria-label="@copy('pages.sites.show.environment-card.close')" x-on:click="$refs.addBucket.close()" :disabled="busy">×</button>
            </div>
            <p>@copy('pages.integrations.cloudflare.r2-bucket-help')</p>
            @if ($reopenBucketModal)
                <div class="notice error" role="alert">
                    <ul>@foreach ($errors->all() as $message)<li>{{ \MM\Aeris\Support\LegacyMessage::text($message) }}</li>@endforeach</ul>
                </div>
            @endif
            <form method="post" action="{{ route('integrations.cloudflare.save') }}" x-on:submit="if(busy){$event.preventDefault();return};busy=true">
                @csrf @method('PUT')
                <input type="hidden" name="service" value="storage">
                <input type="hidden" name="operation" value="test">
                <label for="r2_bucket">@copy('pages.integrations.cloudflare.label-private-r2-bucket')</label>
                <input id="r2_bucket" name="r2_bucket" value="{{ old('r2_bucket') }}" maxlength="63" placeholder="{{ \MM\Aeris\Support\Copy::text('pages.integrations.cloudflare.placeholder-aeris-backups') }}" required>
                <label for="r2_access_key_id">@copy('pages.integrations.cloudflare.label-r2-access-key-id')</label>
                <input id="r2_access_key_id" name="r2_access_key_id" type="password" autocomplete="new-password">
                <label for="r2_secret_access_key">@copy('pages.integrations.cloudflare.label-r2-secret-access-key')</label>
                <input id="r2_secret_access_key" name="r2_secret_access_key" type="password" autocomplete="new-password">
                <div class="dialog-actions">
                    <button type="button" class="button-secondary" x-on:click="$refs.addBucket.close()" :disabled="busy">@copy('pages.integrations.cloudflare.button-cancel')</button>
                    <button type="submit" :disabled="busy" x-text="busy ? @js(\MM\Aeris\Support\Copy::text('pages.integrations.cloudflare.action-working')) : @js(\MM\Aeris\Support\Copy::text('pages.integrations.cloudflare.action-test-and-save-configuration'))">@copy('pages.integrations.cloudflare.action-test-and-save-configuration')</button>
                </div>
            </form>
        </x-aeris::modal>
        @if ($r2Locations || ($integration?->settings['storage_enabled'] ?? false))
        <form method="post" action="{{ route('integrations.cloudflare.save') }}" x-data="{busy:false}" x-on:submit="if(busy){$event.preventDefault();return};busy=true">
        @csrf @method('PUT')
        <input type="hidden" name="service" value="storage">
        <fieldset class="mt-0" @disabled(! $connected)>
            <label for="storage_enabled">@copy('pages.integrations.cloudflare.label-cloudflare-r2-storage')</label>
            <select id="storage_enabled" name="storage_enabled" x-model="storageEnabled" x-on:change="if(storageEnabled === '0') backupStorage = 'aeris'">
                <option value="0">@copy('pages.integrations.cloudflare.option-disabled')</option><option value="1" @selected(old('storage_enabled', $integration?->settings['storage_enabled'] ?? false) == 1)>@copy('pages.integrations.cloudflare.option-enabled')</option>
            </select>
            <label for="backup_storage">@copy('pages.integrations.cloudflare.label-store-new-backups-in')</label>
            <select id="backup_storage" name="backup_storage" x-model="backupStorage">
                <option value="aeris">@copy('pages.integrations.cloudflare.option-aeris-storage-driver')</option>
                @if ($r2Default !== 'aeris' && ! isset($r2Locations[$r2Default]))
                    <option value="{{ $r2Default }}" disabled selected>@copy('pages.integrations.cloudflare.r2-invalid-default')</option>
                @endif
                @foreach ($r2Locations as $handle => $label)
                    <option value="{{ $handle }}" :disabled="storageEnabled !== '1'" @selected(old('backup_storage', $r2Default) === $handle)>{{ $label }}</option>
                @endforeach
            </select>
            <div class="form-actions"><button type="submit" :disabled="busy">@copy('pages.integrations.cloudflare.button-save-storage-settings')</button></div>
        </fieldset>
        </form>
        @endif
        </div>
        <div class="card-grid">
        <form class="card cloudflare-settings-card" method="post" action="{{ route('integrations.cloudflare.save') }}" x-data="{busy:false}" x-on:submit="if(busy){$event.preventDefault();return};busy=true">
        @csrf @method('PUT')
        <input type="hidden" name="service" value="email">
        <fieldset class="mt-0" @disabled(! $connected)>
            <legend><h2>@copy('pages.integrations.cloudflare.email-title') @include('aeris::guides.trigger', ['guide' => 'integrations.cloudflare.email', 'title' => \MM\Aeris\Support\Copy::text('pages.integrations.cloudflare.email-title')])</h2></legend>
            <p>@copy('pages.integrations.cloudflare.email-description')</p>
            <label for="email_enabled">@copy('pages.integrations.cloudflare.email-enabled')</label>
            <select id="email_enabled" name="email_enabled">
                <option value="0" @selected(! old('email_enabled', $integration?->settings['email_enabled'] ?? false))>@copy('pages.integrations.cloudflare.option-disabled')</option>
                <option value="1" @selected(old('email_enabled', $integration?->settings['email_enabled'] ?? false))>@copy('pages.integrations.cloudflare.option-enabled')</option>
            </select>
            <label for="email_from">@copy('pages.integrations.cloudflare.email-from')</label>
            <input id="email_from" name="email_from" type="email" maxlength="254" value="{{ old('email_from', $integration?->settings['email_from'] ?? '') }}">
            <div class="form-actions"><button type="submit" :disabled="busy">@copy('pages.integrations.cloudflare.email-save')</button></div>
        </fieldset>
        </form>
        @if (app(\MM\Aeris\Features\Features::class)->enabled('aeris.customer-portals'))
        <form class="card cloudflare-settings-card" method="post" action="{{ route('integrations.cloudflare.save') }}" x-data="{busy:false}" x-on:submit="if(busy){$event.preventDefault();return};busy=true">
        @csrf @method('PUT')
        <input type="hidden" name="service" value="customer_email">
        <fieldset class="mt-0" @disabled(! $connected)>
            <legend><h2>@copy('pages.integrations.cloudflare.customer-email-title') @include('aeris::guides.trigger', ['guide' => 'integrations.cloudflare.email', 'title' => \MM\Aeris\Support\Copy::text('pages.integrations.cloudflare.email-title')])</h2></legend>
            <p>@copy('pages.integrations.cloudflare.customer-email-description')</p>
            <label for="customer_email_enabled">@copy('pages.integrations.cloudflare.customer-email-enabled')</label>
            <select id="customer_email_enabled" name="customer_email_enabled">
                <option value="0" @selected(! old('customer_email_enabled', $integration?->settings['customer_email_enabled'] ?? false))>@copy('pages.integrations.cloudflare.option-disabled')</option>
                <option value="1" @selected(old('customer_email_enabled', $integration?->settings['customer_email_enabled'] ?? false))>@copy('pages.integrations.cloudflare.option-enabled')</option>
            </select>
            <label for="customer_email_from">@copy('pages.integrations.cloudflare.customer-email-from')</label>
            <input id="customer_email_from" name="customer_email_from" type="email" maxlength="254" value="{{ old('customer_email_from', $integration?->settings['customer_email_from'] ?? '') }}">
            <div class="form-actions"><button type="submit" :disabled="busy">@copy('pages.integrations.cloudflare.email-save')</button></div>
        </fieldset>
        </form>
        @endif
        </div>
    <h2>@copy('pages.integrations.cloudflare.text-workers-and-domain-readiness') @include('aeris::guides.trigger', ['guide' => 'integrations.cloudflare.workers', 'title' => \MM\Aeris\Support\Copy::text('pages.integrations.cloudflare.text-workers-and-domain-readiness')])</h2>
    <p class="muted">@copy('pages.workers.routing.readiness-note')</p>
    <div class="card table-scroll">
    <table class="data-table">
        <thead><tr><th>@copy('pages.integrations.cloudflare.th-worker')</th><th>@copy('pages.workers.routing.heading')</th><th>@copy('pages.workers.routing.status-heading')</th><th>@copy('pages.integrations.cloudflare.th-managed-tunnel')</th><th>@copy('pages.integrations.cloudflare.th-last-checked')</th><th>@copy('pages.integrations.cloudflare.th-actions')</th></tr></thead>
        <tbody>
        @forelse ($workers as $worker)
            @php
                $capability = app(\MM\Aeris\Integrations\Cloudflare\Services\CloudflareWorkerCompatibility::class)->status($worker);
                $deployment = $deployments->firstWhere('worker_connection_id', $worker->id);
                $connector = $worker->cloudflare_connector_status ?? [];
                $hasConnector = ($connector['running'] ?? false) || filled($connector['tunnel_id'] ?? null);
                $canSetUp = $connected && $zoneReady && ($integration?->settings['domains_enabled'] ?? $integration?->enabled);
            @endphp
            <tr>
                <td><a href="{{ route('workers.show', $worker->id) }}">{{ $worker->name }}</a></td>
                <td>{{ \MM\Aeris\Support\Copy::text($worker->cloudflare_enabled ? 'pages.workers.routing.cloudflare-label' : 'pages.workers.routing.local-label') }}</td>
                <td><span class="status status-{{ $capability['operational'] ? 'ready' : 'stopped' }}">{{ \MM\Aeris\Support\Copy::text('pages.workers.routing.states.'.($capability['mode'] === 'local' ? 'local' : ($capability['operational'] ? 'operational' : 'not-operational'))) }}</span><small>{{ $capability['routing_message'] }}</small><small>{{ $capability['message'] }}</small></td>
                <td>
                    @if ($deployment)
                        @if (! in_array($deployment->state, ['configured', 'running'], true))
                            @copy('pages.integrations.cloudflare.td-needs-attention') {{ $deployment->state }}@copy('pages.integrations.cloudflare.td-inspect-worker-and-cloudflare')
                        @elseif (($connector['running'] ?? false) && ($connector['tunnel_id'] ?? null) === $deployment->tunnel_id)
                            @copy('pages.integrations.cloudflare.td-running-at-last-check')
                        @elseif (filled($connector['tunnel_id'] ?? null) && $connector['tunnel_id'] !== $deployment->tunnel_id)
                            @copy('pages.integrations.cloudflare.td-different-connector-needs-review')
                        @else
                            @copy('pages.integrations.cloudflare.td-configured-connector-not-confirmed-running')
                        @endif
                    @elseif ($hasConnector)
                        @copy('pages.integrations.cloudflare.td-existing-connector-needs-review-before-setup')
                    @else
                        @copy('pages.integrations.cloudflare.td-no-managed-tunnel')
                    @endif
                </td>
                <td>{{ $worker->cloudflare_checked_at?->diffForHumans() ?? \MM\Aeris\Support\Copy::text('pages.integrations.cloudflare.text-never') }}</td>
                <td x-data="{busy:false,mode:@js($worker->cloudflare_enabled ? 'cloudflare' : 'local')}" x-on:pageshow.window="if ($event.persisted) busy=false">
                    <div class="action-bar worker-routing-actions">
                    <form method="post" action="{{ route('integrations.cloudflare.workers.check', $worker) }}" x-data="{busy:false}" x-on:submit="busy=true">
                        @csrf <button type="submit" class="icon-action" :disabled="busy" title="@copy('pages.integrations.cloudflare.action-test-compatibility')" aria-label="@copy('pages.workers.routing.test-worker', ['worker' => $worker->name])">
                            <svg class="action-icon" aria-hidden="true" x-show="!busy"><use href="#icon-refresh"></use></svg>
                            <span class="action-spinner" role="status" x-cloak x-show="busy"><span class="sr-only">@copy('pages.integrations.cloudflare.action-testing')</span></span>
                        </button>
                    </form>
                    <button type="button" class="icon-action" x-cloak x-on:click="$refs.modeDialog.showModal()" title="@copy('pages.workers.routing.change-mode')" aria-label="@copy('pages.workers.routing.change-mode-for', ['worker' => $worker->name])"><svg class="action-icon" aria-hidden="true"><use href="#icon-settings"></use></svg></button>
                    </div>
                    <x-aeris::modal class="dialog-sm" x-ref="modeDialog" aria-labelledby="worker-mode-heading-{{ $worker->id }}" x-on:cancel="if(busy) $event.preventDefault()" x-on:click="if($event.target === $el && !busy) $el.close()">
                        <div class="dialog-header">
                            <h3 id="worker-mode-heading-{{ $worker->id }}">@copy('pages.workers.routing.change-mode-for', ['worker' => $worker->name])</h3>
                            <button type="button" class="dialog-close" aria-label="@copy('pages.sites.show.environment-card.close')" x-on:click="$refs.modeDialog.close()" :disabled="busy">×</button>
                        </div>
                    <form method="post" action="{{ route('integrations.cloudflare.workers.save', $worker) }}" x-on:submit="if(busy){$event.preventDefault();return};busy=true">
                        @csrf @method('PUT')
                        <p>@copy('pages.workers.routing.mode-effect')</p>
                        <label for="worker-mode-{{ $worker->id }}">@copy('pages.workers.routing.heading')</label>
                        <select id="worker-mode-{{ $worker->id }}" name="mode" x-model="mode" aria-describedby="worker-mode-impact-{{ $worker->id }}">
                            <option value="local" @selected(! $worker->cloudflare_enabled)>@copy('pages.workers.routing.local-label')</option>
                            <option value="cloudflare" @selected($worker->cloudflare_enabled) @disabled(! $canSetUp || $capability['compatible'] !== true)>@copy('pages.workers.routing.cloudflare-label')</option>
                        </select>
                        <div id="worker-mode-impact-{{ $worker->id }}" aria-live="polite">
                            @if (($workerEnvironmentCounts[$worker->id] ?? 0) > 0)
                                <p class="notice" x-cloak x-show="mode !== @js($worker->cloudflare_enabled ? 'cloudflare' : 'local')">@copy('pages.workers.routing.existing-environments', ['count' => $workerEnvironmentCounts[$worker->id]])</p>
                            @endif
                            <p class="notice" x-cloak x-show="mode === 'local' && mode !== @js($worker->cloudflare_enabled ? 'cloudflare' : 'local')">@copy('pages.workers.routing.local-warning')</p>
                        </div>
                        <div class="dialog-actions">
                            <button type="button" class="button-secondary" autofocus :disabled="busy" x-on:click="$refs.modeDialog.close()">@copy('pages.integrations.cloudflare.button-cancel')</button>
                            <button type="submit" :disabled="busy || mode === @js($worker->cloudflare_enabled ? 'cloudflare' : 'local')">@copy('pages.workers.routing.save')</button>
                        </div>
                    </form>
                    </x-aeris::modal>
                </td>
            </tr>
        @empty
            <tr><td colspan="6">@copy('pages.integrations.cloudflare.td-no-registered-workers')</td></tr>
        @endforelse
        </tbody>
    </table>
    </div>
    <x-aeris::modal x-ref="disconnect" x-on:cancel="if(disconnecting) $event.preventDefault()" x-on:click="if($event.target === $el && !disconnecting) $el.close()" aria-labelledby="disconnect-cloudflare-title">
        <div class="dialog-header">
            <h3 id="disconnect-cloudflare-title">@copy('pages.integrations.cloudflare.h2-disconnect-cloudflare')</h3>
            <button type="button" class="dialog-close" aria-label="@copy('pages.sites.show.environment-card.close')" x-on:click="$refs.disconnect.close()" :disabled="disconnecting">×</button>
        </div>
        <p x-show="disconnectCleanup === '0'">@copy('pages.integrations.cloudflare.p-this-removes-all-saved-cloudflare-settings-and')</p>
        <form method="post" action="{{ route('integrations.cloudflare.connection.destroy') }}" x-on:submit="if(disconnecting){$event.preventDefault();return};disconnecting=true">
            @csrf @method('DELETE')
            <input type="hidden" name="confirmed" value="1">
            <label for="cloudflare-disconnect-mode">@copy('pages.integrations.cloudflare.disconnect-mode')</label>
            <select id="cloudflare-disconnect-mode" name="cleanup" x-model="disconnectCleanup" :aria-disabled="disconnecting">
                <option value="0">@copy('pages.integrations.cloudflare.action-disconnect-cloudflare')</option>
                <option value="1">@copy('pages.integrations.cloudflare.action-disconnect-cleanup')</option>
            </select>
            <div x-show="disconnectCleanup === '1'" x-cloak>
                <p class="notice">@copy('pages.integrations.cloudflare.cleanup-warning')</p>
                <label>@copy('pages.integrations.cloudflare.cleanup-type-confirmation', ['confirmation' => \MM\Aeris\Support\Copy::text('pages.integrations.cloudflare.cleanup-confirmation-word')])
                    <input name="cleanup_confirmation" :required="disconnectCleanup === '1'" :disabled="disconnectCleanup !== '1'" autocomplete="off">
                </label>
            </div>
            <div class="dialog-actions">
                <button type="button" class="button-secondary" :disabled="disconnecting" x-on:click="$refs.disconnect.close()">@copy('pages.integrations.cloudflare.button-cancel')</button>
                <button type="submit" class="button button-danger" :disabled="disconnecting" x-text="disconnecting ? @js(\MM\Aeris\Support\Copy::text('pages.integrations.cloudflare.action-disconnecting')) : (disconnectCleanup === '1' ? @js(\MM\Aeris\Support\Copy::text('pages.integrations.cloudflare.action-disconnect-cleanup')) : @js(\MM\Aeris\Support\Copy::text('pages.integrations.cloudflare.action-disconnect-cloudflare')))">@copy('pages.integrations.cloudflare.action-disconnect-cloudflare')</button>
            </div>
        </form>
    </x-aeris::modal>
    @if (($integration?->settings['domains_enabled'] ?? $integration?->enabled) || $deployments->isNotEmpty())
    <h2>@copy('pages.integrations.cloudflare.text-worker-tunnel-status') @include('aeris::guides.trigger', ['guide' => 'integrations.cloudflare.tunnels', 'title' => \MM\Aeris\Support\Copy::text('pages.integrations.cloudflare.text-worker-tunnel-status')])</h2>
    @forelse ($deployments as $deployment)
        <div class="card">
            @php($health = $tunnelHealth[$deployment->id] ?? null)
            <strong>{{ $workers->firstWhere('id', $deployment->worker_connection_id)?->name ?? $deployment->worker_key }}</strong> · {{ $deployment->state }}
            @if ($health) · @copy('pages.integrations.cloudflare.tunnel-health.'.$health) @endif
            @php($erroredRoutes = $deployment->routes->where('state', 'error')->count())
            @if ($health === 'missing')
                <p class="notice warning">@copy('pages.integrations.cloudflare.tunnel-missing-help')</p>
                <p>@copy('pages.integrations.cloudflare.tunnel-replace-help')</p>
            @elseif ($deployment->error)
                <p class="notice warning">{{ $deployment->error }}</p>
            @elseif ($erroredRoutes > 0)
                <p class="notice warning">@copy('pages.integrations.cloudflare.routes-need-attention', ['count' => $erroredRoutes])</p>
            @endif
            @if ($health === 'missing' || (in_array($deployment->state, ['configured', 'running'], true) && ($deployment->error || $erroredRoutes > 0 || $health === 'down')))
                <form method="post" action="{{ route('integrations.cloudflare.tunnels.repair', $deployment) }}" x-data="{busy:false}" x-on:submit="if(busy){$event.preventDefault();return};busy=true">
                    @csrf
                    <button type="submit" class="button" :disabled="busy" x-text="busy ? @js(\MM\Aeris\Support\Copy::text('pages.integrations.cloudflare.action-repairing-tunnel')) : @js(\MM\Aeris\Support\Copy::text('pages.integrations.cloudflare.action-'.($health === 'missing' ? 'replace' : 'repair').'-tunnel'))">@copy('pages.integrations.cloudflare.action-'.($health === 'missing' ? 'replace' : 'repair').'-tunnel')</button>
                </form>
            @endif
        </div>
    @empty
        <p>@copy('pages.integrations.cloudflare.p-no-managed-tunnels-yet-they-are-created')</p>
    @endforelse
    <p><a href="{{ route('settings.cloudflare') }}">@copy('pages.integrations.cloudflare.a-cloudflare-for-saas-diagnostics')</a></p>
    @endif
    </div>
@endsection
