@php
    $parameters = $routeParameters + ['environment' => $environment->id];
    $idle = $environment->worker_claim_confirmed && ! $environment->worker_action_pending && ! $environment->worker_deletion_pending;
    $currentBackup = $siteBackups->firstWhere('site_environment_id', $environment->id);
    $isRootEnvironment = $environment->id === $site->rootEnvironment?->id;
    $provisioningFailed = $environment->status === 'failed' && (
        str_starts_with($environment->error ?? '', 'Provisioning failed;')
        || str_starts_with($environment->error ?? '', 'Worker stopped during provisioning;')
    );
    $canDeleteEnvironment = $canManageSites && $idle && ! $syncActive
        && in_array($environment->status, ['ready', 'failed', 'stopped', 'removed', 'purge_failed'], true)
        && (! $isRootEnvironment || $site->environments->count() === 1);
    $deleteLabel = $isRootEnvironment ? \MM\Aeris\Support\Copy::text('pages.sites.show.environment-card.delete-site') : \MM\Aeris\Support\Copy::text('pages.sites.show.environment-card.delete-environment');
    $configuredAddresses = $managedAddresses->get($environment->id, []);
    $usableAddresses = $readyAddresses->get($environment->id, []);
    $addressLocked = ! $idle || $syncActive || $recoveryActive || $environment->status !== 'ready';
    $addressChoices = $configuredAddresses;
    foreach ($availableCustomDomains as $availableDomain) {
        $addressChoices['https://'.$availableDomain->hostname] ??= 'custom_available';
    }
    unset($addressChoices[$environment->url]);
    $domainConnections = [];
    $domainReplacements = [];
    foreach ($availableCustomDomains as $availableDomain) {
        if ($availableDomain->cloudflareHostname?->site_environment_id === $environment->id) {
            $domainConnections['https://'.$availableDomain->hostname] = [
                'html' => view('aeris::integrations.cloudflare.domain-connection', ['domain' => $availableDomain])->render(),
            ];
        } elseif ($availableDomain->cloudflareHostname !== null) {
            $domainReplacements['https://'.$availableDomain->hostname] = $availableDomain->cloudflareHostname->id;
        }
    }
@endphp
<section class="card environment-card" id="environment-{{ $environment->id }}" data-environment-status="{{ hash('sha256', json_encode([$environment->displayStatus(), $environment->status_check_error, $environment->error, $environment->worker_claim_confirmed, $environment->worker_action_pending, $environment->worker_deletion_pending, $environment->runtime_version, $currentBackup?->state, $currentBackup?->phase, $environment->uptime_enabled, $environment->uptime_status, $environment->uptime_error])) }}" x-data="{ busy: null }" x-on:pageshow.window="if ($event.persisted) busy = null">
    <div class="site-record-header">
        <div class="environment-title"><h3>{{ config('aeris-copy.pages.sites.show.environment-card.environment-names.'.$environment->name, ucfirst($environment->name)) }}</h3><span class="status status-{{ $environment->displayStatus() }}">{{ config('aeris-copy.pages.sites.show.environment-card.statuses.'.$environment->statusLabel(), $environment->statusLabel()) }}</span></div>
        <div class="site-record-actions">
            <div class="action-bar environment-actions" x-data="environmentActions()" x-on:keydown.escape.stop.prevent="close(true)" x-on:click.outside="close()" x-on:click="if ($refs.menu.contains($event.target) && $event.target.closest('a, button')) close()">
                @if ($environment->browserUrl())
                    <a class="icon-action" href="{{ $environment->browserUrl() }}" target="_blank" rel="noopener noreferrer" title="@copy('pages.sites.show.environment-card.open-site')" aria-label="@copy('pages.sites.show.environment-card.open-site-value', ['value' => config('aeris-copy.pages.sites.show.environment-card.environment-names.'.$environment->name, ucfirst($environment->name))])"><svg class="action-icon" aria-hidden="true"><use href="#icon-open-site"></use></svg></a>
                    <a class="icon-action" href="{{ $environment->browserUrl() }}/wp-admin/" target="_blank" rel="noopener noreferrer" title="@copy('pages.sites.show.environment-card.wordpress-admin')" aria-label="@copy('pages.sites.show.environment-card.wordpress-admin-value', ['value' => config('aeris-copy.pages.sites.show.environment-card.environment-names.'.$environment->name, ucfirst($environment->name))])"><svg class="action-icon" aria-hidden="true"><use href="#icon-portal-users"></use></svg></a>
                @endif
                @if ($canManageSites && $idle && ! $syncActive)
                    @if (in_array($environment->status, ['stopped', 'removed', 'ready', 'failed'], true))
                        @php($start = in_array($environment->status, ['stopped', 'removed'], true))
                        <form method="post" action="{{ route($routePrefix.'.lifecycle', $parameters) }}" x-on:submit="if (busy) $event.preventDefault(); else busy = 'lifecycle'">
                            @csrf
                            <input type="hidden" name="action" value="{{ $start ? 'start' : 'stop' }}">
                            <button class="icon-action" type="submit" :disabled="busy !== null" title="{{ $start ? \MM\Aeris\Support\Copy::text('pages.sites.show.environment-card.start-containers') : \MM\Aeris\Support\Copy::text('pages.sites.show.environment-card.stop-containers') }}" aria-label="@copy('pages.sites.show.environment-card.action-label', ['action' => $start ? \MM\Aeris\Support\Copy::text('pages.sites.show.environment-card.start-containers') : \MM\Aeris\Support\Copy::text('pages.sites.show.environment-card.stop-containers'), 'environment' => config('aeris-copy.pages.sites.show.environment-card.environment-names.'.$environment->name, ucfirst($environment->name))])">
                                <svg class="action-icon" aria-hidden="true" x-show="busy !== 'lifecycle'"><use href="#icon-{{ $start ? 'start' : 'stop' }}"></use></svg>
                                <span class="action-spinner" role="status" x-cloak x-show="busy === 'lifecycle'"><span class="sr-only">{{ $start ? \MM\Aeris\Support\Copy::text('pages.sites.show.environment-card.starting-containers') : \MM\Aeris\Support\Copy::text('pages.sites.show.environment-card.stopping-containers') }}</span></span>
                            </button>
                        </form>
                    @endif
                    @if ($environment->status === 'ready')
                        @if ($environment->name === 'development')
                            <a class="icon-action" href="{{ route($routePrefix.'.theme.edit', $parameters) }}" title="@copy('pages.sites.show.environment-card.edit-theme')" aria-label="@copy('pages.sites.show.environment-card.edit-theme-value', ['value' => config('aeris-copy.pages.sites.show.environment-card.environment-names.'.$environment->name, ucfirst($environment->name))])"><svg class="action-icon" aria-hidden="true"><use href="#icon-code"></use></svg></a>
                        @endif
                        <button class="icon-action" type="button" x-cloak :disabled="busy !== null" x-on:click="$refs.confirmBackup.showModal()" title="@copy('pages.sites.show.environment-card.create-backup')" aria-label="@copy('pages.sites.show.environment-card.create-backup-value', ['value' => config('aeris-copy.pages.sites.show.environment-card.environment-names.'.$environment->name, ucfirst($environment->name))])"><svg class="action-icon" aria-hidden="true"><use href="#icon-backup"></use></svg></button>
                        <button class="icon-action" type="button" x-cloak :disabled="busy !== null" x-on:click="$refs.confirmClone.showModal()" title="@copy('pages.sites.show.environment-card.clone-environment')" aria-label="@copy('pages.sites.show.environment-card.clone-environment-value', ['value' => config('aeris-copy.pages.sites.show.environment-card.environment-names.'.$environment->name, ucfirst($environment->name))])"><svg class="action-icon" aria-hidden="true"><use href="#icon-clone"></use></svg></button>
                        <form method="post" action="{{ route($routePrefix.'.information', $parameters) }}" x-on:submit="if (busy) $event.preventDefault(); else busy = 'information'">
                            @csrf<button class="icon-action" type="submit" :disabled="busy !== null" title="@copy('pages.sites.show.environment-card.update-site-information')" aria-label="@copy('pages.sites.show.environment-card.update-site-information-value', ['value' => config('aeris-copy.pages.sites.show.environment-card.environment-names.'.$environment->name, ucfirst($environment->name))])">
                                <svg class="action-icon" aria-hidden="true" x-show="busy !== 'information'"><use href="#icon-information"></use></svg>
                                <span class="action-spinner" role="status" x-cloak x-show="busy === 'information'"><span class="sr-only">@copy('pages.sites.show.environment-card.updating-site-information')</span></span>
                            </button>
                        </form>
                    @endif
                    <form method="post" action="{{ route($routePrefix.'.refresh', $parameters) }}" x-on:submit="if (busy) $event.preventDefault(); else busy = 'refresh'">
                        @csrf<button class="icon-action" type="submit" :disabled="busy !== null" title="@copy('pages.sites.show.environment-card.refresh-environment-status')" aria-label="@copy('pages.sites.show.environment-card.refresh-environment-status-value', ['value' => config('aeris-copy.pages.sites.show.environment-card.environment-names.'.$environment->name, ucfirst($environment->name))])">
                            <svg class="action-icon" aria-hidden="true" x-show="busy !== 'refresh'"><use href="#icon-refresh"></use></svg>
                            <span class="action-spinner" role="status" x-cloak x-show="busy === 'refresh'"><span class="sr-only">@copy('pages.sites.show.environment-card.refreshing-environment-status')</span></span>
                        </button>
                    </form>
                @endif
                @if ($canManageSites)
                    @if (($idle && $environment->status === 'ready') || str_starts_with($environment->worker_action_pending ?? '', 'runtime:'))
                        <a class="icon-action" href="{{ route($routePrefix.'.runtime.show', $parameters) }}" title="@copy('pages.environment-runtime.title')" aria-label="@copy('pages.environment-runtime.title')"><svg class="action-icon" aria-hidden="true"><use href="#icon-settings"></use></svg></a>
                    @endif
                    @if ($idle && ! $syncActive && $environment->status === 'ready')
                        <a class="icon-action" href="{{ route($routePrefix.'.wordpress-administrators.create', $parameters) }}" title="@copy('pages.sites.show.environment-card.add-wordpress-administrator')" aria-label="@copy('pages.sites.show.environment-card.add-wordpress-administrator-value', ['value' => config('aeris-copy.pages.sites.show.environment-card.environment-names.'.$environment->name, ucfirst($environment->name))])"><svg class="action-icon" aria-hidden="true"><use href="#icon-users"></use></svg></a>
                    @endif
                    @if (! $canDeleteEnvironment)
                        <button class="icon-action danger" type="button" disabled title="{{ $isRootEnvironment && $site->environments->count() > 1 ? \MM\Aeris\Support\Copy::text('pages.sites.show.environment-card.remove-other-environments-first') : \MM\Aeris\Support\Copy::text('pages.sites.show.environment-card.deletion-is-not-available-for-this-environment-yet') }}" aria-label="@copy('pages.sites.show.environment-card.action-label', ['action' => $deleteLabel, 'environment' => config('aeris-copy.pages.sites.show.environment-card.environment-names.'.$environment->name, ucfirst($environment->name))])"><svg class="action-icon" aria-hidden="true"><use href="#icon-delete"></use></svg></button>
                    @elseif ($localSite && $isRootEnvironment)
                        <a class="icon-action danger" href="{{ route('sites.delete', $site) }}" title="{{ $deleteLabel }}" aria-label="@copy('pages.sites.show.environment-card.action-label', ['action' => $deleteLabel, 'environment' => config('aeris-copy.pages.sites.show.environment-card.environment-names.'.$environment->name, ucfirst($environment->name))])" x-on:click="if (busy !== null) $event.preventDefault()" :aria-disabled="busy !== null"><svg class="action-icon" aria-hidden="true"><use href="#icon-delete"></use></svg></a>
                    @else
                        <button class="icon-action danger" type="button" x-cloak x-on:click="$refs.confirmDelete.showModal()" :disabled="busy !== null" title="{{ $deleteLabel }}" aria-label="@copy('pages.sites.show.environment-card.action-label', ['action' => $deleteLabel, 'environment' => config('aeris-copy.pages.sites.show.environment-card.environment-names.'.$environment->name, ucfirst($environment->name))])">
                            <svg class="action-icon" aria-hidden="true" x-show="busy !== 'delete'"><use href="#icon-delete"></use></svg>
                            <span class="action-spinner" role="status" x-cloak x-show="busy === 'delete'"><span class="sr-only">{{ $isRootEnvironment ? \MM\Aeris\Support\Copy::text('pages.sites.show.environment-card.deleting-site') : \MM\Aeris\Support\Copy::text('pages.sites.show.environment-card.deleting-environment') }}</span></span>
                        </button>
                    @endif
                @endif
                <div class="environment-action-overflow" x-ref="overflow" x-show="overflowCount > 0" x-cloak>
                    <button class="icon-action" type="button" x-ref="toggle" x-on:click="open ? close(true) : show()" x-on:keydown.arrow-down.prevent="show()" :aria-expanded="open" aria-controls="environment-actions-{{ $environment->id }}" aria-label="@copy('pages.sites.show.environment-card.more-actions-value', ['value' => config('aeris-copy.pages.sites.show.environment-card.environment-names.'.$environment->name, ucfirst($environment->name))])" title="@copy('pages.sites.show.environment-card.more-actions')">
                        <svg class="action-icon" aria-hidden="true"><use href="#icon-more"></use></svg>
                    </button>
                    <div class="action-menu environment-overflow-menu" id="environment-actions-{{ $environment->id }}" x-ref="menu" x-show="open" x-cloak role="group" aria-label="@copy('pages.sites.show.environment-card.more-actions-value', ['value' => config('aeris-copy.pages.sites.show.environment-card.environment-names.'.$environment->name, ucfirst($environment->name))])"></div>
                </div>
            </div>
            @if ($canManageSites && $idle && ! $syncActive && $environment->status === 'ready')
                <x-aeris::modal class="dialog-sm" x-ref="confirmBackup" aria-labelledby="backup-heading-{{ $environment->id }}" x-on:keydown.escape.capture.stop.prevent="$refs.confirmBackup.close()">
                    <div class="dialog-header">
                        <h3 id="backup-heading-{{ $environment->id }}">@copy('pages.sites.show.environment-card.back-up-value', ['value' => config('aeris-copy.pages.sites.show.environment-card.environment-names.'.$environment->name, ucfirst($environment->name))])</h3>
                        <button type="button" class="dialog-close" aria-label="@copy('pages.sites.show.environment-card.close')" x-on:click="$refs.confirmBackup.close()">×</button>
                    </div>
                    <p>@copy('pages.sites.show.environment-card.this-saves-a-copy-of-your-site-it-will-be-briefly-unavailable')</p>
                    <form method="post" action="{{ route($routePrefix.'.backup', $parameters) }}" x-on:submit="if (busy) $event.preventDefault(); else busy = 'backup'">
                        @csrf
                        <input type="hidden" name="downtime" value="1">
                        <div class="dialog-actions">
                            <button type="button" class="button-secondary" x-on:click="$refs.confirmBackup.close()" autofocus :disabled="busy !== null">@copy('pages.sites.show.environment-card.cancel')</button>
                            <button type="submit" :disabled="busy !== null" x-text="busy === 'backup' ? @js(\MM\Aeris\Support\Copy::text('pages.sites.show.environment-card.starting')) : @js(\MM\Aeris\Support\Copy::text('pages.sites.show.environment-card.create-backup'))">@copy('pages.sites.show.environment-card.create-backup')</button>
                        </div>
                    </form>
                </x-aeris::modal>
                <x-aeris::modal class="dialog-sm" x-ref="confirmClone" aria-labelledby="clone-heading-{{ $environment->id }}" x-on:keydown.escape.capture.stop.prevent="$refs.confirmClone.close()">
                    <div class="dialog-header">
                        <h3 id="clone-heading-{{ $environment->id }}">@copy('pages.sites.show.environment-card.clone-value', ['value' => config('aeris-copy.pages.sites.show.environment-card.environment-names.'.$environment->name, ucfirst($environment->name))])</h3>
                        <button type="button" class="dialog-close" aria-label="@copy('pages.sites.show.environment-card.close')" x-on:click="$refs.confirmClone.close()">×</button>
                    </div>
                    <p>@copy('pages.sites.show.environment-card.this-copies-all-files-and-the-database-an-existing-destination-will-be-o')</p>
                    <form method="post" action="{{ route(str_replace('.environments', '', $routePrefix).'.clone', $routeParameters) }}" x-data="{ cloneDestination: '', existingDestinations: @js($site->environments->pluck('name')->values()) }" x-on:submit="if (busy) $event.preventDefault(); else busy = 'clone'">
                        @csrf
                        <input type="hidden" name="source" value="{{ $environment->name }}">
                        <input type="hidden" name="confirmation" value="overwrite">
                        <label>@copy('pages.sites.show.environment-card.destination')<select name="destination" x-model="cloneDestination" required>
                            <option value="">@copy('pages.sites.show.environment-card.choose-an-environment')</option>
                            @foreach (['development', 'staging', 'production'] as $name)
                                @php($target = $site->environments->firstWhere('name', $name))
                                @if ($name !== $environment->name && ($target ? $target->status === 'ready' && ! $target->worker_action_pending && $target->worker_claim_confirmed : true))
                                    <option value="{{ $name }}">{{ config('aeris-copy.pages.sites.show.environment-card.environment-names.'.$name, ucfirst($name)) }} — {{ $target ? \MM\Aeris\Support\Copy::text('pages.sites.show.environment-card.overwrite-existing') : \MM\Aeris\Support\Copy::text('pages.sites.show.environment-card.create-new') }}</option>
                                @endif
                            @endforeach
                        </select></label>
                        @if ($site->organization_id !== null)
                            <div x-cloak x-show="cloneDestination && !existingDestinations.includes(cloneDestination)">
                                <label>@copy('pages.sites.show.environment-card.clone-worker')<select name="worker_connection_id" required :disabled="!cloneDestination || existingDestinations.includes(cloneDestination)">
                                    <option value="" disabled @selected(! $cloneWorkers->contains('id', $site->rootEnvironment?->worker_connection_id))>@copy('pages.sites.show.recovery-status.choose-a-worker')</option>
                                    @foreach ($cloneWorkers as $worker)<option value="{{ $worker->id }}" @selected($worker->id === $site->rootEnvironment?->worker_connection_id)>@if ($worker->id === $site->rootEnvironment?->worker_connection_id)@copy('pages.sites.show.environment-card.clone-original-worker') — @endif{{ $worker->name }}</option>@endforeach
                                </select></label>
                                @if ($cloneWorkers->isEmpty())<p>@copy('pages.sites.show.environment-card.clone-no-workers')</p>@endif
                                <p class="muted">@copy('pages.sites.show.environment-card.clone-worker-help')</p>
                            </div>
                        @endif
                        <div class="dialog-actions">
                            <button type="button" class="button-secondary" x-on:click="$refs.confirmClone.close()" autofocus :disabled="busy !== null">@copy('pages.sites.show.environment-card.cancel')</button>
                            <button type="submit" class="button-danger" :disabled="busy !== null" x-text="busy === 'clone' ? @js(\MM\Aeris\Support\Copy::text('pages.sites.show.environment-card.starting')) : @js(\MM\Aeris\Support\Copy::text('pages.sites.show.environment-card.clone-environment'))">@copy('pages.sites.show.environment-card.clone-environment')</button>
                        </div>
                    </form>
                </x-aeris::modal>
            @endif
        </div>
    </div>
    <dl class="definition-list">
        <dt>@copy('pages.sites.show.environment-card.wordpress-title')</dt><dd>{{ $environment->title ?? $site->title }}</dd>
        @if ($environment->url)<dt>@copy('pages.sites.show.environment-card.site-address')</dt><dd>{{ $environment->url }}</dd>@endif
        <dt>@copy('pages.sites.show.environment-card.runtime-version')</dt><dd>{{ $environment->runtime_version ?? \MM\Aeris\Support\Copy::text('pages.sites.show.environment-card.runtime-unavailable') }}</dd>
    </dl>
    @if ($canManageSites && $environment->status === 'failed' && ! $environment->worker_claim_confirmed)
        <p class="notice">@copy('pages.sites.show.environment-card.provisioning-unconfirmed-guidance')</p>
    @elseif ($canManageSites && $provisioningFailed)
        <div class="notice">
            <p><strong>@copy('pages.sites.show.environment-card.provisioning-recovery-heading')</strong></p>
            <ol>
                <li>@copy('pages.sites.show.environment-card.provisioning-recovery-inspect')</li>
                @if ($canDeleteEnvironment)
                    <li>@copy($isRootEnvironment ? 'pages.sites.show.environment-card.provisioning-recovery-delete-site' : 'pages.sites.show.environment-card.provisioning-recovery-delete-environment')</li>
                @else
                    <li>@copy('pages.sites.show.environment-card.provisioning-recovery-blocked')</li>
                @endif
            </ol>
        </div>
    @endif
    @if (! $environment->worker_claim_confirmed)
        @if ($canManageSites && $isRootEnvironment && $site->environments->count() === 1)
            <details>
                <summary>@copy('pages.sites.show.environment-card.unconfirmed-reservation')</summary>
                <form method="post" action="{{ route($localSite ? 'sites.release-reservation' : 'organizations.sites.release-reservation', $routeParameters) }}">
                    @csrf
                    <p>@copy('pages.sites.show.environment-card.inspect-the-worker-site-data-and-dns-first-stop-the-original-request-and')</p>
                    <label class="checkbox-label"><input type="checkbox" name="inspected" value="1" required> @copy('pages.sites.show.environment-card.i-inspected-the-worker-and-dns-and-confirmed-all-related-work-has-stoppe')</label>
                    <label>@copy('pages.sites.show.environment-card.type-value-to-release-this-reservation', ['value' => $site->slug])<input name="confirmation" required></label>
                    <button class="button button-secondary">@copy('pages.sites.show.environment-card.release-reservation-only')</button>
                </form>
            </details>
        @endif
    @elseif (! $idle)
        @if ($canManageSites && $environment->worker_action_pending === 'address' && $environment->pending_url)
            <p>@copy('pages.sites.show.environment-card.requested-address-value', ['value' => $environment->pending_url])</p>
            <form method="post" action="{{ route($routePrefix.'.address.reconcile', $parameters) }}">@csrf<button>@copy('pages.sites.show.environment-card.confirm-completed-address-change')</button></form>
        @endif
    @endif
    @if ($canManageSites)
        @if (! $idle && ! str_starts_with($environment->worker_action_pending ?? '', 'sync:') && ! str_starts_with($environment->worker_action_pending ?? '', 'recovery:'))
            <details>
                <summary>@copy('pages.sites.show.environment-card.operator-recovery-after-inspection')</summary>
                <ol>
                    <li>@copy('pages.sites.show.environment-card.review-check-work')</li>
                    <li>@copy('pages.sites.show.environment-card.review-check-data')</li>
                </ol>
                <p>@copy('pages.sites.show.environment-card.stop-and-inspect-original-requests-jobs-first-resolve-partial-database-c')</p>
                <details>
                    <summary>@copy('pages.sites.show.environment-card.review-blocked-heading')</summary>
                    <p class="muted">@copy('pages.sites.show.environment-card.missing-environment-recovery')</p>
                </details>
                <form method="post" action="{{ route($routePrefix.'.recover', $parameters) }}">
                    @csrf
                    <label>@copy('pages.sites.show.environment-card.type-value', ['value' => $environment->worker_site_slug])<input name="confirmation" required></label>
                    <label><input name="inspected" type="checkbox" value="1" required> @copy('pages.sites.show.environment-card.i-stopped-the-original-requests-jobs-and-verified-worker-data-wordpress')</label>
                    <button>@copy('pages.sites.show.environment-card.reconcile-inspected-worker-outcome')</button>
                </form>
            </details>
        @endif
        @if ($canChangeAddress && $addressChoices !== [])
            <details id="change-site-address-{{ $environment->id }}" @if (session('address_setup_environment') === $environment->id) open @endif
                x-data="siteAddress(@js([
                    'selection' => array_key_exists(old('public_url', ''), $addressChoices) ? old('public_url', '') : '',
                    'configured' => array_keys($configuredAddresses),
                    'usable' => array_keys($usableAddresses),
                    'custom' => array_values(array_filter(array_keys($addressChoices), fn ($address) => $addressChoices[$address] !== 'vanity')),
                    'connections' => (object) $domainConnections,
                    'replacements' => (object) $domainReplacements,
                    'prepareUrl' => route($routePrefix.'.address.prepare', $parameters),
                    'expectedUrl' => $environment->url,
                    'csrf' => csrf_token(),
                    'noticeSource' => 'domain-setup-'.$environment->id,
                    'reopen' => session('address_setup_environment') === $environment->id && ! $addressLocked,
                    'copy' => config('aeris-copy.pages.sites.show.environment-card.address-picker'),
                ]))">
                <summary><span class="section-summary">@copy('pages.sites.show.environment-card.change-site-address') @include('aeris::guides.trigger', ['guide' => 'environments.card.change-address', 'title' => \MM\Aeris\Support\Copy::text('guides.site-environments.card.change-address.heading')])</span></summary>
                <form method="post" action="{{ route($routePrefix.'.address', $parameters) }}"
                    x-on:submit="if(busy !== null || checking || needsCheck) $event.preventDefault(); else if(needsSetup) { $event.preventDefault(); openSetup() } else busy = 'address'">
                    @csrf
                    @if ($addressLocked)<p class="muted">@copy('pages.sites.show.environment-card.address-picker.busy-site')</p>@endif
                    <fieldset class="address-controls" @disabled($addressLocked)>
                    <input type="hidden" name="_method" value="PUT" :value="needsSetup ? 'POST' : 'PUT'">
                    <input type="hidden" name="expected_url" value="{{ $environment->url }}">
                    <label>@copy('pages.sites.show.environment-card.new-site-address')
                        <select name="public_url" x-model="selection" x-ref="addressSelect" :disabled="checking" required>
                            <option value="">@copy('pages.sites.show.environment-card.address-picker.choose')</option>
                            @foreach ($addressChoices as $address => $type)
                                <option value="{{ $address }}" @selected(old('public_url') === $address)>{{ $address }} ({{ \MM\Aeris\Support\Copy::text('pages.sites.show.environment-card.address-picker.'.match ($type) { 'vanity' => 'default', 'custom' => isset($usableAddresses[$address]) ? 'custom' : 'check-required', default => 'setup-required' }) }})</option>
                            @endforeach
                        </select>
                    </label>
                    <div class="form-actions" x-show="customSelected &amp;&amp; !needsSetup" x-cloak>
                        <button type="button" class="button-secondary" x-on:click="openSetup()" :disabled="checking || busy !== null">@copy('pages.sites.show.environment-card.address-picker.domain-settings')</button>
                    </div>
                    <p x-show="needsCheck" x-cloak>@copy('pages.sites.show.environment-card.address-picker.not-ready')</p>
                    <div x-show="selection &amp;&amp; !needsSetup &amp;&amp; !needsCheck" x-cloak>
                        <label>@copy('pages.sites.show.environment-card.type-the-new-hostname-to-confirm')<input name="confirmation" :required="selection !== '' &amp;&amp; !needsSetup &amp;&amp; !needsCheck" :disabled="needsSetup || needsCheck || !selection"></label>
                    </div>
                    <div class="form-actions"><button :disabled="!selection || needsCheck || checking || busy !== null" x-text="busy === 'address' ? @js(\MM\Aeris\Support\Copy::text('pages.sites.show.environment-card.address-picker.changing')) : (needsSetup ? @js(\MM\Aeris\Support\Copy::text('pages.sites.show.environment-card.address-picker.prepare')) : @js(\MM\Aeris\Support\Copy::text('pages.sites.show.environment-card.address-picker.confirm')))">@copy('pages.sites.show.environment-card.address-picker.confirm')</button></div>
                    </fieldset>
                </form>
                <x-aeris::modal class="domain-setup-dialog" x-ref="domainSetup" aria-labelledby="domain-setup-heading-{{ $environment->id }}" x-on:cancel="if(checking) $event.preventDefault()" x-on:click="if($event.target === $el && !checking) $el.close()">
                    <div class="dialog-header">
                        <h3 id="domain-setup-heading-{{ $environment->id }}">@copy('pages.sites.show.environment-card.address-picker.modal-heading')</h3>
                        <button type="button" class="dialog-close" aria-label="@copy('pages.sites.show.environment-card.close')" x-on:click="$refs.domainSetup.close()" :disabled="checking">×</button>
                    </div>
                    <p class="domain-setup-address" x-text="selection"></p>
                    <p>@copy('pages.sites.show.environment-card.address-picker.modal-intro')</p>
                    <p x-show="!hasSetup &amp;&amp; !replacesSetup" x-cloak>@copy('pages.sites.show.environment-card.address-picker.start-setup')</p>
                    <div x-show="!hasSetup &amp;&amp; replacesSetup" x-cloak>
                        <p class="notice">@copy('pages.sites.show.environment-card.address-picker.replace-warning')</p>
                        <label class="checkbox-label"><input type="checkbox" x-model="replaceConfirmed" :disabled="checking"> @copy('pages.sites.show.environment-card.address-picker.replace-confirm')</label>
                    </div>
                    <div x-html="setupHtml"></div>
                    <p class="notice" role="status" x-show="checking" x-cloak>@copy('pages.sites.show.environment-card.address-picker.checking')</p>
                    <p class="notice" role="status" x-show="setupMessage" x-text="setupMessage" x-cloak></p>
                    <p class="notice" role="alert" x-show="setupError" x-text="setupError" x-cloak></p>
                    <div class="dialog-actions">
                        <button type="button" class="button-secondary" x-on:click="$refs.domainSetup.close()" :disabled="checking">@copy('pages.sites.show.environment-card.close')</button>
                        <button type="button" x-on:click="checkDomain()" :disabled="checking || (!hasSetup &amp;&amp; replacesSetup &amp;&amp; !replaceConfirmed)" x-text="hasSetup ? @js(\MM\Aeris\Support\Copy::text('pages.organizations.domains.check-domain-and-certificate')) : @js(\MM\Aeris\Support\Copy::text('pages.sites.show.environment-card.address-picker.prepare'))">@copy('pages.organizations.domains.check-domain-and-certificate')</button>
                    </div>
                </x-aeris::modal>
            </details>
        @endif
        @if ($canDeleteEnvironment && ! ($localSite && $isRootEnvironment))
            <x-aeris::modal class="dialog-sm" x-ref="confirmDelete" aria-labelledby="delete-heading-{{ $environment->id }}" x-on:keydown.escape.capture.stop.prevent="if (busy === null) $refs.confirmDelete.close()">
                <div class="dialog-header">
                    <h3 id="delete-heading-{{ $environment->id }}">{{ $isRootEnvironment ? \MM\Aeris\Support\Copy::text('pages.sites.show.environment-card.delete-site-2') : \MM\Aeris\Support\Copy::text('pages.sites.show.environment-card.delete-environment-2') }}</h3>
                    <button type="button" class="dialog-close" aria-label="@copy('pages.sites.show.environment-card.close')" x-on:click="$refs.confirmDelete.close()" :disabled="busy !== null">×</button>
                </div>
                @if (! $isRootEnvironment)
                    <form method="post" action="{{ route($routePrefix.'.destroy', $parameters) }}" x-on:submit="if (busy !== null) $event.preventDefault(); else busy = 'delete'">
                        @csrf @method('DELETE')
                        <p>@copy('pages.sites.show.environment-card.this-irreversibly-deletes-this-environment-s-files-and-database-not-the')</p>
                        <p>@copy('pages.shared.deletion.cloudflare-cleanup')</p>
                        <label>@copy('pages.sites.show.environment-card.type-value-to-confirm', ['value' => $environment->worker_site_slug])<input name="confirmation" required></label>
                        <div class="dialog-actions">
                            <button type="button" class="button-secondary" x-on:click="$refs.confirmDelete.close()" :disabled="busy !== null">@copy('pages.sites.show.environment-card.cancel')</button>
                            <span class="action-spinner" role="status" x-cloak x-show="busy === 'delete'"><span class="sr-only">@copy('pages.sites.show.environment-card.deleting-environment')</span></span>
                            <button class="button button-danger" :disabled="busy !== null" x-text="busy === 'delete' ? @js(\MM\Aeris\Support\Copy::text('pages.sites.show.environment-card.deleting')) : @js(\MM\Aeris\Support\Copy::text('pages.sites.show.environment-card.delete-environment'))">@copy('pages.sites.show.environment-card.delete-environment')</button>
                        </div>
                    </form>
                @else
                    <form method="post" action="{{ route('organizations.sites.destroy', $routeParameters) }}" x-on:submit="if (busy !== null) $event.preventDefault(); else busy = 'delete'">
                        @csrf @method('DELETE')
                        <p>@copy('pages.sites.show.environment-card.this-deletes-the-final-environment-and-its-site-record-back-up-files-and')</p>
                        <p>@copy('pages.shared.deletion.cloudflare-cleanup')</p>
                        <label>@copy('pages.sites.show.environment-card.type-value-to-confirm', ['value' => $site->slug])<input name="confirmation" required></label>
                        <div class="dialog-actions">
                            <button type="button" class="button-secondary" x-on:click="$refs.confirmDelete.close()" :disabled="busy !== null">@copy('pages.sites.show.environment-card.cancel')</button>
                            <span class="action-spinner" role="status" x-cloak x-show="busy === 'delete'"><span class="sr-only">@copy('pages.sites.show.environment-card.deleting-site')</span></span>
                            <button class="button button-danger" :disabled="busy !== null" x-text="busy === 'delete' ? @js(\MM\Aeris\Support\Copy::text('pages.sites.show.environment-card.deleting')) : @js(\MM\Aeris\Support\Copy::text('pages.sites.show.environment-card.permanently-delete-site'))">@copy('pages.sites.show.environment-card.permanently-delete-site')</button>
                        </div>
                    </form>
                @endif
            </x-aeris::modal>
        @endif
    @endif
    @include('aeris::environments.uptime')
    @if ($environment->resource_allocation)
        @php($limits = $environment->resource_allocation)
        @php($totalCpu = collect($limits)->filter(fn ($value) => is_array($value))->sum('cpu_millis'))
        @php($totalMemory = collect($limits)->filter(fn ($value) => is_array($value))->sum('memory_mb'))
        <details x-data="{ resourceEnvironment: @js($environment->name) }">
            <summary>Environment size: {{ $totalCpu }} millicores, {{ $totalMemory }} MiB</summary>
            <p>Disk: {{ ($limits['disk_mb'] ?? 0) > 0 ? $limits['disk_mb'].' MiB' : 'unlimited' }}.</p>
            @if ($canManageSites && $idle && ! $syncActive && ! $recoveryActive && $environment->status === 'stopped')
                <form method="post" action="{{ route($routePrefix.'.resources', $parameters) }}"
                    x-data="{ resourceReady: false }" x-on:resource-allocation-status="resourceReady = $event.detail.ready">
                    @csrf @method('PUT')
                    @include('aeris::environments.resource-fields', ['resourceDefaults' => $limits, 'resourceEnvironment' => 'resourceEnvironment',
                        'resourceProfileName' => $environment->name, 'resourceCapacityEndpoint' => route($routePrefix.'.resources.capacity', $parameters)])
                    <button type="submit" :disabled="!resourceReady">@copy('forms.sites.environment-resources.update')</button>
                </form>
            @else
                <p>@copy('forms.sites.environment-resources.stop')</p>
            @endif
        </details>
    @endif
</section>
