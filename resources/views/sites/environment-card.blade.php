@php
    $parameters = $routeParameters + ['environment' => $environment->id];
    $idle = $environment->worker_claim_confirmed && ! $environment->worker_action_pending && ! $environment->worker_deletion_pending;
@endphp
<section class="card environment-card" id="environment-{{ $environment->id }}" x-data="{ busy: null }" x-on:pageshow.window="if ($event.persisted) busy = null">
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
                        <form method="post" action="{{ route($routePrefix.'.information', $parameters) }}" x-on:submit="if (busy) $event.preventDefault(); else busy = 'information'">
                            @csrf<button class="icon-action" type="submit" :disabled="busy !== null" title="Update site information" aria-label="Update site information: {{ ucfirst($environment->name) }}">
                                <svg class="site-action-icon" aria-hidden="true" x-show="busy !== 'information'"><use href="#icon-information"></use></svg>
                                <span class="site-action-spinner" role="status" x-cloak x-show="busy === 'information'"><span class="sr-only">Updating site information…</span></span>
                            </button>
                        </form>
                    @endif
                    <form method="post" action="{{ route($routePrefix.'.refresh', $parameters) }}" x-on:submit="if (busy) $event.preventDefault(); else busy = 'refresh'">
                        @csrf<button class="icon-action" type="submit" :disabled="busy !== null" title="Refresh worker status" aria-label="Refresh worker status: {{ ucfirst($environment->name) }}">
                            <svg class="site-action-icon" aria-hidden="true" x-show="busy !== 'refresh'"><use href="#icon-refresh"></use></svg>
                            <span class="site-action-spinner" role="status" x-cloak x-show="busy === 'refresh'"><span class="sr-only">Refreshing worker status…</span></span>
                        </button>
                    </form>
                @endif
                @if ($canManageSites)
                    @if ($idle && ! $syncActive && $environment->status === 'ready')
                        <a class="icon-action" href="{{ route($routePrefix.'.wordpress-administrators.create', $parameters) }}" title="Add WordPress administrator" aria-label="Add WordPress administrator: {{ ucfirst($environment->name) }}"><svg class="site-action-icon" aria-hidden="true"><use href="#icon-users"></use></svg></a>
                    @endif
                @endif
            </div>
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
    @if (! $environment->worker_claim_confirmed)
        <p class="notice error">The creation outcome is unconfirmed. A portal operator must inspect the worker and any site data before releasing this reservation.</p>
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
        <p class="notice error">An operation is unconfirmed or in progress. Inspect the worker before retrying.</p>
        @if ($canManageSites && $environment->worker_action_pending === 'address' && $environment->pending_url)
            <p>Requested address: {{ $environment->pending_url }}</p>
            <form method="post" action="{{ route($routePrefix.'.address.reconcile', $parameters) }}">@csrf<button>Confirm completed address change</button></form>
        @endif
    @endif
    @if ($canManageSites)
        @if ($environment->error)<p class="notice error">{{ $environment->error }}</p>@endif
        @if (! $userRecord && ! $idle)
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
        @if ($idle && ! $syncActive && $environment->status === 'ready')
            <details>
                <summary>Change site address</summary>
                <p>Changing this address updates WordPress and links stored in its database. First, make sure the new address is connected to this environment and works publicly. A private database backup is made before the change; back up any other important data too.</p>
                <p>Keep the original site address (vanity route) while a connected custom domain depends on it.</p>
                <form method="post" action="{{ route($routePrefix.'.address', $parameters) }}">
                    @csrf @method('PUT')
                    <input type="hidden" name="expected_url" value="{{ $environment->url }}">
                    @if ($automaticDomains)
                        <label>New site address
                            <select name="public_url" required>
                                <option value="">Select a configured address</option>
                                @foreach ($managedAddresses->get($environment->id, []) as $address => $type)
                                    <option value="{{ $address }}" @selected($environment->url === $address)>{{ $address }} ({{ $type === 'vanity' ? 'vanity' : 'custom domain' }})</option>
                                @endforeach
                            </select>
                        </label>
                        <small>@if (! $localSite)To use your own domain, first connect it on the <a href="{{ route($userRecord ? 'user.organizations.domains' : 'organizations.domains', $organization->id) }}">domains page</a>. @endif Check DNS, certificate and public routing before switching.</small>
                    @else
                        <label>New site address<input name="public_url" type="url" placeholder="https://www.example.com" required></label>
                        <small>Your portal administrator must configure DNS, a certificate and routing to this environment first.</small>
                    @endif
                    <label>Type the new hostname to confirm<input name="confirmation" required></label>
                    <label class="checkbox-label"><input name="routing_ready" type="checkbox" value="1" required> I have checked the new address, DNS and certificate, and backed up any external data.</label>
                    <button>Confirm address change</button>
                </form>
            </details>
        @endif
        @if ($idle && ! $syncActive && in_array($environment->status, ['ready', 'failed', 'stopped', 'removed', 'purge_failed'], true))
            <details>
                <summary>Remove containers or environment</summary>
                @if (in_array($environment->status, ['ready', 'failed', 'stopped'], true))
                    <form method="post" action="{{ route($routePrefix.'.lifecycle', $parameters) }}" x-on:submit="if (busy) $event.preventDefault(); else busy = 'remove'">
                        @csrf<input type="hidden" name="action" value="remove">
                        <button type="submit" :disabled="busy !== null">
                            <span x-show="busy !== 'remove'">Remove containers (keep data)</span>
                            <span class="spinner" role="status" x-cloak x-show="busy === 'remove'">Removing containers…</span>
                        </button>
                    </form>
                @endif
                @if ($environment->name !== 'development')
                    <form method="post" action="{{ route($routePrefix.'.destroy', $parameters) }}">
                        @csrf @method('DELETE')
                        <p>This irreversibly deletes this environment's files and database. Back up any data first. @if ($userRecord)Contact your portal administrator if managed routing needs to be removed.@else Remove managed DNS first.@endif</p>
                        <label>Type {{ $userRecord ? $site->slug : $environment->worker_site_slug }} to confirm<input name="confirmation" required></label>
                        <button class="button button-danger">Permanently delete environment</button>
                    </form>
                @elseif ($site->environments->count() === 1)
                    @if ($localSite)
                        <a class="button button-danger" href="{{ route('sites.delete', $site) }}">Permanently delete site</a>
                    @else
                        <form method="post" action="{{ route($userRecord ? 'user.organizations.sites.destroy' : 'organizations.sites.destroy', $routeParameters) }}">
                            @csrf @method('DELETE')
                            <p>This deletes the final environment and its site record. Back up files and databases first. @if ($userRecord)Contact your portal administrator if managed routing needs to be removed.@else Remove managed routing first.@endif</p>
                            <label>Type {{ $site->slug }} to confirm<input name="confirmation" required></label>
                            <button class="button button-danger">Permanently delete site</button>
                        </form>
                    @endif
                @endif
            </details>
        @endif
    @endif
</section>
