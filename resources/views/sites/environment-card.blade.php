@php
    $parameters = $routeParameters + ['environment' => $environment->id];
    $idle = $environment->worker_claim_confirmed && ! $environment->worker_action_pending && ! $environment->worker_deletion_pending;
    $currentBackup = \MM\Aeris\Models\SiteBackup::where('site_environment_id', $environment->id)->latest()->first();
    $canDeleteEnvironment = $canManageSites && $idle && ! $syncActive
        && in_array($environment->status, ['ready', 'failed', 'stopped', 'removed', 'purge_failed'], true)
        && ($environment->name !== 'development' || $site->environments->count() === 1);
    $deleteLabel = $environment->name === 'development' ? 'Delete site' : 'Delete environment';
@endphp
<section class="card environment-card" id="environment-{{ $environment->id }}" data-environment-status="{{ hash('sha256', json_encode([$environment->status, $environment->status_check_error, $environment->error, $environment->worker_claim_confirmed, $environment->worker_action_pending, $environment->worker_deletion_pending, $currentBackup?->state, $currentBackup?->phase])) }}" x-data="{ busy: null }" x-on:pageshow.window="if ($event.persisted) busy = null">
    <div class="site-record-header">
        <div class="environment-title"><h3>{{ ucfirst($environment->name) }}</h3><span class="status status-{{ $environment->status }}">{{ $environment->statusLabel() }}</span></div>
        <div class="site-record-actions">
            <div class="site-action-bar environment-actions">
                @if ($environment->browserUrl())
                    <a class="icon-action" href="{{ $environment->browserUrl() }}" target="_blank" rel="noopener noreferrer" title="Open site" aria-label="Open site: {{ ucfirst($environment->name) }}"><svg class="site-action-icon" aria-hidden="true"><use href="#icon-open-site"></use></svg></a>
                    <a class="icon-action" href="{{ $environment->browserUrl() }}/wp-admin/" target="_blank" rel="noopener noreferrer" title="WordPress admin" aria-label="WordPress admin: {{ ucfirst($environment->name) }}"><svg class="site-action-icon" aria-hidden="true"><use href="#icon-portal-users"></use></svg></a>
                @endif
                @if ($canManageSites && $idle && ! $syncActive)
                    @if (in_array($environment->status, ['stopped', 'removed', 'ready', 'failed'], true))
                        @php($start = in_array($environment->status, ['stopped', 'removed'], true))
                        <form method="post" action="{{ route($routePrefix.'.lifecycle', $parameters) }}" x-on:submit="if (busy) $event.preventDefault(); else busy = 'lifecycle'">
                            @csrf
                            <input type="hidden" name="action" value="{{ $start ? 'start' : 'stop' }}">
                            <button class="icon-action" type="submit" :disabled="busy !== null" title="{{ $start ? 'Start containers' : 'Stop containers' }}" aria-label="{{ $start ? 'Start containers' : 'Stop containers' }}: {{ ucfirst($environment->name) }}">
                                <svg class="site-action-icon" aria-hidden="true" x-show="busy !== 'lifecycle'"><use href="#icon-{{ $start ? 'start' : 'stop' }}"></use></svg>
                                <span class="site-action-spinner" role="status" x-cloak x-show="busy === 'lifecycle'"><span class="sr-only">{{ $start ? 'Starting containers…' : 'Stopping containers…' }}</span></span>
                            </button>
                        </form>
                    @endif
                    @if ($environment->status === 'ready')
                        <button class="icon-action" type="button" x-cloak :disabled="busy !== null" x-on:click="$refs.confirmBackup.showModal()" title="Create backup" aria-label="Create backup: {{ ucfirst($environment->name) }}"><svg class="site-action-icon" aria-hidden="true"><use href="#icon-backup"></use></svg></button>
                        <button class="icon-action" type="button" x-cloak :disabled="busy !== null" x-on:click="$refs.confirmClone.showModal()" title="Clone environment" aria-label="Clone environment: {{ ucfirst($environment->name) }}"><svg class="site-action-icon" aria-hidden="true"><use href="#icon-clone"></use></svg></button>
                        <form method="post" action="{{ route($routePrefix.'.information', $parameters) }}" x-on:submit="if (busy) $event.preventDefault(); else busy = 'information'">
                            @csrf<button class="icon-action" type="submit" :disabled="busy !== null" title="Update site information" aria-label="Update site information: {{ ucfirst($environment->name) }}">
                                <svg class="site-action-icon" aria-hidden="true" x-show="busy !== 'information'"><use href="#icon-information"></use></svg>
                                <span class="site-action-spinner" role="status" x-cloak x-show="busy === 'information'"><span class="sr-only">Updating site information…</span></span>
                            </button>
                        </form>
                    @endif
                    <form method="post" action="{{ route($routePrefix.'.refresh', $parameters) }}" x-on:submit="if (busy) $event.preventDefault(); else busy = 'refresh'">
                        @csrf<button class="icon-action" type="submit" :disabled="busy !== null" title="Refresh environment status" aria-label="Refresh environment status: {{ ucfirst($environment->name) }}">
                            <svg class="site-action-icon" aria-hidden="true" x-show="busy !== 'refresh'"><use href="#icon-refresh"></use></svg>
                            <span class="site-action-spinner" role="status" x-cloak x-show="busy === 'refresh'"><span class="sr-only">Refreshing environment status…</span></span>
                        </button>
                    </form>
                @endif
                @if ($canManageSites)
                    @if ($idle && ! $syncActive && $environment->status === 'ready')
                        <a class="icon-action" href="{{ route($routePrefix.'.wordpress-administrators.create', $parameters) }}" title="Add WordPress administrator" aria-label="Add WordPress administrator: {{ ucfirst($environment->name) }}"><svg class="site-action-icon" aria-hidden="true"><use href="#icon-users"></use></svg></a>
                    @endif
                    @if (! $canDeleteEnvironment)
                        <button class="icon-action danger" type="button" disabled title="{{ $environment->name === 'development' && $site->environments->count() > 1 ? 'Remove other environments first.' : 'Deletion is not available for this environment yet.' }}" aria-label="{{ $deleteLabel }}: {{ ucfirst($environment->name) }}"><svg class="site-action-icon" aria-hidden="true"><use href="#icon-delete"></use></svg></button>
                    @elseif ($localSite && $environment->name === 'development')
                        <a class="icon-action danger" href="{{ route('sites.delete', $site) }}" title="{{ $deleteLabel }}" aria-label="{{ $deleteLabel }}: {{ ucfirst($environment->name) }}" x-on:click="if (busy !== null) $event.preventDefault()" :aria-disabled="busy !== null"><svg class="site-action-icon" aria-hidden="true"><use href="#icon-delete"></use></svg></a>
                    @else
                        <button class="icon-action danger" type="button" x-cloak x-on:click="$refs.confirmDelete.showModal()" :disabled="busy !== null" title="{{ $deleteLabel }}" aria-label="{{ $deleteLabel }}: {{ ucfirst($environment->name) }}">
                            <svg class="site-action-icon" aria-hidden="true" x-show="busy !== 'delete'"><use href="#icon-delete"></use></svg>
                            <span class="site-action-spinner" role="status" x-cloak x-show="busy === 'delete'"><span class="sr-only">{{ $environment->name === 'development' ? 'Deleting site…' : 'Deleting environment…' }}</span></span>
                        </button>
                    @endif
                @endif
            </div>
            @if ($canManageSites && $idle && ! $syncActive && $environment->status === 'ready')
                <dialog class="policy-dialog confirmation-dialog" x-ref="confirmBackup" aria-labelledby="backup-heading-{{ $environment->id }}" x-on:keydown.escape.capture.stop.prevent="$refs.confirmBackup.close()">
                    <div class="policy-dialog-header">
                        <h3 id="backup-heading-{{ $environment->id }}">Back up {{ ucfirst($environment->name) }}?</h3>
                        <button type="button" class="policy-close" aria-label="Close" x-on:click="$refs.confirmBackup.close()">×</button>
                    </div>
                    <p>This saves a copy of your site. It will be briefly unavailable.</p>
                    <form method="post" action="{{ route($routePrefix.'.backup', $parameters) }}" x-on:submit="if (busy) $event.preventDefault(); else busy = 'backup'">
                        @csrf
                        <input type="hidden" name="downtime" value="1">
                        <div class="policy-dialog-actions">
                            <button type="button" class="button-secondary" x-on:click="$refs.confirmBackup.close()" autofocus :disabled="busy !== null">Cancel</button>
                            <button type="submit" :disabled="busy !== null" x-text="busy === 'backup' ? 'Starting…' : 'Create backup'">Create backup</button>
                        </div>
                    </form>
                </dialog>
                <dialog class="policy-dialog confirmation-dialog" x-ref="confirmClone" aria-labelledby="clone-heading-{{ $environment->id }}" x-on:keydown.escape.capture.stop.prevent="$refs.confirmClone.close()">
                    <div class="policy-dialog-header">
                        <h3 id="clone-heading-{{ $environment->id }}">Clone {{ ucfirst($environment->name) }}?</h3>
                        <button type="button" class="policy-close" aria-label="Close" x-on:click="$refs.confirmClone.close()">×</button>
                    </div>
                    <p>This copies all files and the database. An existing destination will be overwritten after a safety backup. Both environments may be briefly unavailable.</p>
                    <form method="post" action="{{ route(str_replace('.environments', '', $routePrefix).'.clone', $routeParameters) }}" x-on:submit="if (busy) $event.preventDefault(); else busy = 'clone'">
                        @csrf
                        <input type="hidden" name="source" value="{{ $environment->name }}">
                        <input type="hidden" name="confirmation" value="overwrite">
                        <label>Destination<select name="destination" required>
                            <option value="">Choose an environment</option>
                            @foreach (['development', 'staging', 'production'] as $name)
                                @php($target = $site->environments->firstWhere('name', $name))
                                @if ($name !== $environment->name && ($target ? $target->status === 'ready' && ! $target->worker_action_pending && $target->worker_claim_confirmed : ! $userRecord || config('aeris.user_site_provisioning_enabled')))
                                    <option value="{{ $name }}">{{ ucfirst($name) }} — {{ $target ? 'overwrite existing' : 'create new' }}</option>
                                @endif
                            @endforeach
                        </select></label>
                        <div class="policy-dialog-actions">
                            <button type="button" class="button-secondary" x-on:click="$refs.confirmClone.close()" autofocus :disabled="busy !== null">Cancel</button>
                            <button type="submit" class="button-danger" :disabled="busy !== null" x-text="busy === 'clone' ? 'Starting…' : 'Clone environment'">Clone environment</button>
                        </div>
                    </form>
                </dialog>
            @endif
            @if ($environment->status_check_error && ! $userRecord)<p class="notice error">{{ $environment->status_check_error }}</p>@endif
        </div>
    </div>
    <dl class="site-record-details">
        <dt>WordPress title</dt><dd>{{ $environment->title ?? $site->title }}</dd>
        @if ($environment->url)<dt>Site address</dt><dd>{{ $environment->url }}</dd>@endif
    </dl>
    @if (! $environment->browserUrl() && $environment->url && ! str_starts_with($environment->url, 'https://'))
        <p class="muted">The worker reports a host-local URL; external ingress is not configured.</p>
    @endif
    @if ($environment->browserUrl() && str_starts_with($environment->browserUrl(), 'http://localhost:'))
        <p class="muted">Local links work only in a browser on the worker host.</p>
    @endif
    @if ($syncActive)<p class="notice">A synchronization is active or awaiting confirmation. Check its status below.</p>@endif
    <div data-backup-status="{{ $environment->id }}">
        @if ($currentBackup)
            @if (in_array($currentBackup->state, ['queued', 'running', 'transferring'], true))
                <div class="notice" role="status" data-backup-active>Backup {{ str_replace('_', ' ', $currentBackup->phase) }}.
                    @if ($currentBackup->error)
                        <p>Needs attention. Check the message above.</p>
                    @else
                        <div class="progress-track" role="progressbar" aria-label="Backup in progress"></div>
                    @endif
                </div>
            @elseif ($currentBackup->state !== 'ready')
                <p class="notice error" role="status">{{ $userRecord ? 'Backup needs attention. Check the message above.' : 'Backup '.$currentBackup->state.'. '.$currentBackup->error }}</p>
            @endif
        @endif
    </div>
    @if (! $environment->worker_claim_confirmed)
        @if ($siteRecoveries->contains(fn ($operation) => $environment->worker_action_pending === 'recovery:'.$operation->id && in_array($operation->state, ['queued', 'running'], true) && ! $operation->error))
            <p class="notice">This environment is being created. Check the progress above.</p>
        @elseif ($userRecord)
            <p class="muted">This environment needs attention. Check the message above.</p>
        @else
            <p class="notice error">The creation outcome is unconfirmed. A portal operator must inspect the worker and any site data before releasing this reservation.</p>
        @endif
        @if ($canManageSites && ! $userRecord && $environment->name === 'development' && $site->environments->count() === 1)
            <details>
                <summary>Unconfirmed reservation</summary>
                <form method="post" action="{{ route($localSite ? 'sites.release-reservation' : 'organizations.sites.release-reservation', $routeParameters) }}">
                    @csrf
                    <p>Inspect the worker, site data and DNS first. Stop the original request and background jobs and resolve any remaining data. Releasing this record does not delete worker data or change DNS.</p>
                    <label class="checkbox-label"><input type="checkbox" name="inspected" value="1" required> I inspected the worker and DNS and confirmed all related work has stopped.</label>
                    <label>Type {{ $site->slug }} to release this reservation<input name="confirmation" required></label>
                    <button class="button button-secondary">Release reservation only</button>
                </form>
            </details>
        @endif
    @elseif (! $idle)
        @if (! str_starts_with($environment->worker_action_pending ?? '', 'recovery:') && (! $currentBackup || $environment->worker_action_pending !== 'backup' || ! in_array($currentBackup->state, ['queued', 'running', 'transferring'], true)))
            <p class="notice error">{{ $userRecord ? "We couldn't confirm this operation completed. Please get help before trying again." : 'An operation is unconfirmed or in progress. Inspect the worker before retrying.' }}</p>
            @if ($userRecord) @include('aeris::components.support-contact') @endif
        @endif
        @if ($canManageSites && $environment->worker_action_pending === 'address' && $environment->pending_url)
            <p>Requested address: {{ $environment->pending_url }}</p>
            <form method="post" action="{{ route($routePrefix.'.address.reconcile', $parameters) }}">@csrf<button>Confirm completed address change</button></form>
        @endif
    @endif
    @if ($canManageSites)
        @if ($environment->error && ! $userRecord)<p class="notice error">{{ $environment->error }}</p>@endif
        @if (! $userRecord && ! $idle && ! str_starts_with($environment->worker_action_pending ?? '', 'recovery:'))
            <details>
                <summary>Operator recovery after inspection</summary>
                <p>Stop and inspect original requests/jobs first. Resolve partial database changes and external routing. This only reads worker metadata; it never repeats a destructive action. Missing reservations require managed routes to be removed. Development additionally requires a pending logical site deletion and no children.</p>
                <form method="post" action="{{ route($routePrefix.'.recover', $parameters) }}">
                    @csrf
                    <label>Type {{ $environment->worker_site_slug }}<input name="confirmation" required></label>
                    <label><input name="inspected" type="checkbox" value="1" required> I stopped the original requests/jobs and verified worker data, WordPress and DNS are consistent.</label>
                    <button>Reconcile inspected worker outcome</button>
                </form>
            </details>
        @endif
        @if ($canChangeAddress && $idle && ! $syncActive && $environment->status === 'ready')
            <details>
                <summary>Change site address</summary>
                <p>Changing this address updates WordPress and links stored in its database. First, make sure the new address is connected to this environment and works publicly. A private database backup is made before the change; back up any other important data too.</p>
                <p>Keep the original site address (vanity route) while a connected custom domain depends on it.</p>
                <form method="post" action="{{ route($routePrefix.'.address', $parameters) }}">
                    @csrf @method('PUT')
                    <input type="hidden" name="expected_url" value="{{ $environment->url }}">
                    <label>New site address
                        <select name="public_url" required>
                            <option value="">Select a configured address</option>
                            @foreach ($managedAddresses->get($environment->id, []) as $address => $type)
                                <option value="{{ $address }}" @selected($environment->url === $address)>{{ $address }} ({{ $type === 'vanity' ? 'vanity' : 'custom domain' }})</option>
                            @endforeach
                        </select>
                    </label>
                    <small>To use your own domain, first connect it on the <a href="{{ route($userRecord ? 'user.organizations.domains' : 'organizations.domains', $organization->id) }}">domains page</a>. Check DNS, certificate and public routing before switching.</small>
                    <label>Type the new hostname to confirm<input name="confirmation" required></label>
                    <label class="checkbox-label"><input name="routing_ready" type="checkbox" value="1" required> I have checked the new address, DNS and certificate, and backed up any external data.</label>
                    <button>Confirm address change</button>
                </form>
            </details>
        @endif
        @if ($canDeleteEnvironment && ! ($localSite && $environment->name === 'development'))
            <dialog class="policy-dialog confirmation-dialog" x-ref="confirmDelete" aria-labelledby="delete-heading-{{ $environment->id }}" x-on:keydown.escape.capture.stop.prevent="if (busy === null) $refs.confirmDelete.close()">
                <div class="policy-dialog-header">
                    <h3 id="delete-heading-{{ $environment->id }}">{{ $environment->name === 'development' ? 'Delete site?' : 'Delete environment?' }}</h3>
                    <button type="button" class="policy-close" aria-label="Close" x-on:click="$refs.confirmDelete.close()" :disabled="busy !== null">×</button>
                </div>
                @if ($environment->name !== 'development')
                    <form method="post" action="{{ route($routePrefix.'.destroy', $parameters) }}" x-on:submit="if (busy !== null) $event.preventDefault(); else busy = 'delete'">
                        @csrf @method('DELETE')
                        <p>This irreversibly deletes this environment's files and database, not the other environments or site record. Back up any data first. @if ($userRecord)Contact your portal administrator if managed routing needs to be removed.@else Remove managed DNS first.@endif</p>
                        <label>Type {{ $userRecord ? $site->slug : $environment->worker_site_slug }} to confirm<input name="confirmation" required></label>
                        <div class="policy-dialog-actions">
                            <button type="button" class="button-secondary" x-on:click="$refs.confirmDelete.close()" :disabled="busy !== null">Cancel</button>
                            <span class="site-action-spinner" role="status" x-cloak x-show="busy === 'delete'"><span class="sr-only">Deleting environment…</span></span>
                            <button class="button button-danger" :disabled="busy !== null" x-text="busy === 'delete' ? 'Deleting…' : 'Delete environment'">Delete environment</button>
                        </div>
                    </form>
                @else
                    <form method="post" action="{{ route($userRecord ? 'user.organizations.sites.destroy' : 'organizations.sites.destroy', $routeParameters) }}" x-on:submit="if (busy !== null) $event.preventDefault(); else busy = 'delete'">
                        @csrf @method('DELETE')
                        <p>This deletes the final environment and its site record. Back up files and databases first. @if ($userRecord)Contact your portal administrator if managed routing needs to be removed.@else Remove managed routing first.@endif</p>
                        <label>Type {{ $site->slug }} to confirm<input name="confirmation" required></label>
                        <div class="policy-dialog-actions">
                            <button type="button" class="button-secondary" x-on:click="$refs.confirmDelete.close()" :disabled="busy !== null">Cancel</button>
                            <span class="site-action-spinner" role="status" x-cloak x-show="busy === 'delete'"><span class="sr-only">Deleting site…</span></span>
                            <button class="button button-danger" :disabled="busy !== null" x-text="busy === 'delete' ? 'Deleting…' : 'Permanently delete site'">Permanently delete site</button>
                        </div>
                    </form>
                @endif
            </dialog>
        @endif
    @endif
</section>
