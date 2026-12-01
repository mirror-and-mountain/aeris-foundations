@php($browserUrl = $environment->browserUrl())
@php($siteActionPrefix = $siteTableMode === 'user' ? 'user.organizations.sites' : 'organizations.sites')
@if ($canManageSites && $environment->name === 'development')
    <a class="button button-secondary" href="{{ route($siteActionPrefix.'.environments.index', [$organization->id, $site->id]) }}">Environments &amp; SSH</a>
@endif
@if ($browserUrl && ! $canManageSites)
    <div class="site-action-bar">
        <a class="icon-action" href="{{ $browserUrl }}" target="_blank" rel="noopener noreferrer" title="Open site" aria-label="Open site: {{ $site->title }}"><svg class="site-action-icon" aria-hidden="true"><use href="#icon-open-site"></use></svg></a>
        <a class="icon-action" href="{{ $browserUrl }}/wp-admin/" target="_blank" rel="noopener noreferrer" title="WordPress admin" aria-label="WordPress admin: {{ $site->title }}"><svg class="site-action-icon" aria-hidden="true"><use href="#icon-portal-users"></use></svg></a>
    </div>
@endif
@if ($canManageSites && ! $environment->worker_deletion_pending && ! $environment->worker_action_pending && $environment->worker_claim_confirmed && $environment->name === 'development')
    <div class="site-action-bar">
        @if ($browserUrl)
            <a class="icon-action" href="{{ $browserUrl }}" target="_blank" rel="noopener noreferrer" title="Open site" aria-label="Open site: {{ $site->title }}"><svg class="site-action-icon" aria-hidden="true"><use href="#icon-open-site"></use></svg></a>
        @endif
        @if (in_array($environment->status, ['stopped', 'removed', 'ready', 'failed'], true))
            <form method="post" action="{{ route($siteActionPrefix.'.lifecycle', [$organization->id, $site->id]) }}">
                @csrf
                @if (in_array($environment->status, ['stopped', 'removed'], true))
                    @include('aeris::sites.user-lifecycle-action', ['menuAction' => false, 'action' => 'start', 'actionIcon' => 'start', 'actionLabel' => 'Start containers'])
                @endif
                @if (in_array($environment->status, ['ready', 'failed'], true))
                    @include('aeris::sites.user-lifecycle-action', ['menuAction' => false, 'action' => 'stop', 'actionIcon' => 'stop', 'actionLabel' => 'Stop containers'])
                @endif
            </form>
        @endif
        <details class="site-action-dropdown" x-data x-on:click.outside="$el.removeAttribute('open')" x-on:keydown.escape.stop="$el.removeAttribute('open'); $refs.toggle.focus()">
            <summary class="icon-action" title="More actions" aria-label="More actions: {{ $site->title }}" x-ref="toggle"><svg class="site-action-icon" aria-hidden="true"><use href="#icon-more"></use></svg></summary>
            <div class="site-action-menu">
                @if ($environment->status === 'ready')
                    <form method="post" action="{{ route($siteActionPrefix.'.refresh', [$organization->id, $site->id]) }}" x-data="{ busy: false }" x-on:submit="busy = true">
                        @csrf
                        <input type="hidden" name="source" value="wordpress">
                        <button type="submit" :disabled="busy">
                            <svg class="site-action-icon" aria-hidden="true" x-show="!busy"><use href="#icon-refresh"></use></svg>
                            <span class="site-action-spinner" x-cloak x-show="busy" role="status"><span class="sr-only">Updating site information…</span></span>
                            <span>Update site information</span>
                        </button>
                    </form>
                @endif
                @if ($browserUrl)
                    <a href="{{ $browserUrl }}" target="_blank" rel="noopener noreferrer"><svg class="site-action-icon" aria-hidden="true"><use href="#icon-open-site"></use></svg><span>Open site</span></a>
                    <a href="{{ $browserUrl }}/wp-admin/" target="_blank" rel="noopener noreferrer" aria-label="WordPress admin: {{ $site->title }}"><svg class="site-action-icon" aria-hidden="true"><use href="#icon-portal-users"></use></svg><span>WordPress admin</span></a>
                @endif
                <form method="post" action="{{ route($siteActionPrefix.'.refresh', [$organization->id, $site->id]) }}" x-data="{ busy: false }" x-on:submit="busy = true">
                    @csrf
                    <button type="submit" title="Refresh worker status" aria-label="Refresh worker status: {{ $site->title }}" :disabled="busy">
                        <svg class="site-action-icon" aria-hidden="true" x-show="!busy"><use href="#icon-refresh"></use></svg>
                        <span class="site-action-spinner" x-cloak x-show="busy" role="status"><span class="sr-only">Refreshing worker status…</span></span>
                        <span>Refresh worker status</span>
                    </button>
                </form>
                <form method="post" action="{{ route($siteActionPrefix.'.lifecycle', [$organization->id, $site->id]) }}">
                    @csrf
                    @if (in_array($environment->status, ['stopped', 'removed'], true))
                        @include('aeris::sites.user-lifecycle-action', ['menuAction' => true, 'action' => 'start', 'actionIcon' => 'start', 'actionLabel' => 'Start containers'])
                    @endif
                    @if (in_array($environment->status, ['ready', 'failed'], true))
                        @include('aeris::sites.user-lifecycle-action', ['menuAction' => true, 'action' => 'stop', 'actionIcon' => 'stop', 'actionLabel' => 'Stop containers'])
                    @endif
                    @if (in_array($environment->status, ['ready', 'failed', 'stopped'], true))
                        @include('aeris::sites.user-lifecycle-action', ['menuAction' => true, 'action' => 'remove', 'actionIcon' => 'remove-containers', 'actionLabel' => 'Remove containers (keep data)'])
                    @endif
                </form>
                @if ($environment->status !== 'unknown')
                    <details>
                        <summary class="danger" title="Permanently delete site" aria-label="Permanently delete site: {{ $site->title }}"><svg class="site-action-icon" aria-hidden="true"><use href="#icon-delete"></use></svg><span>Permanently delete site</span></summary>
                        <form method="post" action="{{ route($siteActionPrefix.'.destroy', [$organization->id, $site->id]) }}" x-data="{ busy: false }" x-on:submit="busy = true">
                            @csrf @method('DELETE')
                            <p>Permanent deletion removes the worker's site files and database. DNS is not changed. Back up the site first.</p>
                            <label for="delete-site-{{ $site->id }}">Type {{ $site->slug }} to permanently delete this site</label>
                            <input id="delete-site-{{ $site->id }}" name="confirmation" required>
                            <button class="button button-danger" type="submit" :disabled="busy"><span x-show="!busy">Permanently delete site</span><span class="spinner" x-cloak x-show="busy">Deleting…</span></button>
                        </form>
                    </details>
                @endif
            </div>
        </details>
    </div>
@endif
@if ($siteTableMode === 'management' && $canManageInfrastructure && $environment->name === 'development' && $environment->worker_action_pending && $environment->worker_action_pending !== 'address')
    <details>
        <summary>Unconfirmed operation</summary>
        <form method="post" action="{{ route('organizations.sites.release-action', [$organization, $site->id]) }}">
            @csrf
            <p>The {{ $environment->worker_action_pending }} operation is unconfirmed or in progress. Inspect the worker and wait until the request and all related work have stopped before clearing it. This does not change worker data or DNS.</p>
            <label class="checkbox-label"><input type="checkbox" name="inspected" value="1" required> I inspected the worker and confirmed all related work has stopped.</label>
            <label for="release-action-{{ $site->id }}">Type {{ $site->slug }} to clear this operation</label>
            <input id="release-action-{{ $site->id }}" name="confirmation" required>
            <button class="button button-secondary" type="submit">Clear operation only</button>
        </form>
    </details>
@endif
@if ($siteTableMode === 'management' && $canManageInfrastructure && $environment->name === 'development' && (! $environment->worker_claim_confirmed || $environment->worker_deletion_pending))
    <details>
        <summary>Unconfirmed reservation</summary>
        <form method="post" action="{{ route('organizations.sites.release-reservation', [$organization, $site->id]) }}">
            @csrf
            <p>Inspect the worker, site data and DNS first. Do not release while the request or background provisioning is running. This does not remove worker data or change DNS.</p>
            <label class="checkbox-label"><input type="checkbox" name="inspected" value="1" required> I inspected the worker and DNS, resolved any remaining data, and confirmed all related work has stopped.</label>
            <label for="release-site-{{ $site->id }}">Type {{ $site->slug }} to release this reservation</label>
            <input id="release-site-{{ $site->id }}" name="confirmation" required>
            <button class="button button-secondary" type="submit">Release reservation only</button>
        </form>
    </details>
@endif
