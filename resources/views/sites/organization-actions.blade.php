@php($browserUrl = $environment->browserUrl())
@php($siteActionPrefix = $siteTableMode === 'user' ? 'user.organizations.sites' : 'organizations.sites')
@if ($canManageSites && $environment->name === 'development')
    <a class="button button-secondary" href="{{ route($siteActionPrefix.'.environments.index', [$organization->id, $site->id]) }}">@copy('sites.organization-actions.environments')</a>
@endif
@if ($browserUrl && ! $canManageSites)
    <div class="site-action-bar">
        <a class="icon-action" href="{{ $browserUrl }}" target="_blank" rel="noopener noreferrer" title="@copy('sites.organization-actions.open-site')" aria-label="@copy('sites.organization-actions.open-site-value', ['value' => $site->title])"><svg class="site-action-icon" aria-hidden="true"><use href="#icon-open-site"></use></svg></a>
        <a class="icon-action" href="{{ $browserUrl }}/wp-admin/" target="_blank" rel="noopener noreferrer" title="@copy('sites.organization-actions.wordpress-admin')" aria-label="@copy('sites.organization-actions.wordpress-admin-value', ['value' => $site->title])"><svg class="site-action-icon" aria-hidden="true"><use href="#icon-portal-users"></use></svg></a>
    </div>
@endif
@if ($canManageSites && ! $environment->worker_deletion_pending && ! $environment->worker_action_pending && $environment->worker_claim_confirmed && $environment->name === 'development')
    <div class="site-action-bar">
        @if ($browserUrl)
            <a class="icon-action" href="{{ $browserUrl }}" target="_blank" rel="noopener noreferrer" title="@copy('sites.organization-actions.open-site')" aria-label="@copy('sites.organization-actions.open-site-value', ['value' => $site->title])"><svg class="site-action-icon" aria-hidden="true"><use href="#icon-open-site"></use></svg></a>
        @endif
        @if (in_array($environment->status, ['stopped', 'removed', 'ready', 'failed'], true))
            <form method="post" action="{{ route($siteActionPrefix.'.lifecycle', [$organization->id, $site->id]) }}">
                @csrf
                @if (in_array($environment->status, ['stopped', 'removed'], true))
                    @include('aeris::sites.user-lifecycle-action', ['menuAction' => false, 'action' => 'start', 'actionIcon' => 'start', 'actionLabel' => \MM\Aeris\Support\Copy::text('sites.organization-actions.start-containers')])
                @endif
                @if (in_array($environment->status, ['ready', 'failed'], true))
                    @include('aeris::sites.user-lifecycle-action', ['menuAction' => false, 'action' => 'stop', 'actionIcon' => 'stop', 'actionLabel' => \MM\Aeris\Support\Copy::text('sites.organization-actions.stop-containers')])
                @endif
            </form>
        @endif
        <details class="site-action-dropdown" x-data x-on:click.outside="$el.removeAttribute('open')" x-on:keydown.escape.stop="$el.removeAttribute('open'); $refs.toggle.focus()">
            <summary class="icon-action" title="@copy('sites.organization-actions.more-actions')" aria-label="@copy('sites.organization-actions.more-actions-value', ['value' => $site->title])" x-ref="toggle"><svg class="site-action-icon" aria-hidden="true"><use href="#icon-more"></use></svg></summary>
            <div class="site-action-menu">
                @if ($environment->status === 'ready')
                    <form method="post" action="{{ route($siteActionPrefix.'.refresh', [$organization->id, $site->id]) }}" x-data="{ busy: false }" x-on:submit="busy = true">
                        @csrf
                        <input type="hidden" name="source" value="wordpress">
                        <button type="submit" :disabled="busy">
                            <svg class="site-action-icon" aria-hidden="true" x-show="!busy"><use href="#icon-refresh"></use></svg>
                            <span class="site-action-spinner" x-cloak x-show="busy" role="status"><span class="sr-only">@copy('sites.organization-actions.updating-site-information')</span></span>
                            <span>@copy('sites.organization-actions.update-site-information')</span>
                        </button>
                    </form>
                @endif
                @if ($browserUrl)
                    <a href="{{ $browserUrl }}" target="_blank" rel="noopener noreferrer"><svg class="site-action-icon" aria-hidden="true"><use href="#icon-open-site"></use></svg><span>@copy('sites.organization-actions.open-site')</span></a>
                    <a href="{{ $browserUrl }}/wp-admin/" target="_blank" rel="noopener noreferrer" aria-label="@copy('sites.organization-actions.wordpress-admin-value', ['value' => $site->title])"><svg class="site-action-icon" aria-hidden="true"><use href="#icon-portal-users"></use></svg><span>@copy('sites.organization-actions.wordpress-admin')</span></a>
                @endif
                <form method="post" action="{{ route($siteActionPrefix.'.refresh', [$organization->id, $site->id]) }}" x-data="{ busy: false }" x-on:submit="busy = true">
                    @csrf
                    <button type="submit" title="@copy('sites.organization-actions.refresh-worker-status')" aria-label="@copy('sites.organization-actions.refresh-worker-status-value', ['value' => $site->title])" :disabled="busy">
                        <svg class="site-action-icon" aria-hidden="true" x-show="!busy"><use href="#icon-refresh"></use></svg>
                        <span class="site-action-spinner" x-cloak x-show="busy" role="status"><span class="sr-only">@copy('sites.organization-actions.refreshing-worker-status')</span></span>
                        <span>@copy('sites.organization-actions.refresh-worker-status')</span>
                    </button>
                </form>
                <form method="post" action="{{ route($siteActionPrefix.'.lifecycle', [$organization->id, $site->id]) }}">
                    @csrf
                    @if (in_array($environment->status, ['stopped', 'removed'], true))
                        @include('aeris::sites.user-lifecycle-action', ['menuAction' => true, 'action' => 'start', 'actionIcon' => 'start', 'actionLabel' => \MM\Aeris\Support\Copy::text('sites.organization-actions.start-containers')])
                    @endif
                    @if (in_array($environment->status, ['ready', 'failed'], true))
                        @include('aeris::sites.user-lifecycle-action', ['menuAction' => true, 'action' => 'stop', 'actionIcon' => 'stop', 'actionLabel' => \MM\Aeris\Support\Copy::text('sites.organization-actions.stop-containers')])
                    @endif
                    @if (in_array($environment->status, ['ready', 'failed', 'stopped'], true))
                        @include('aeris::sites.user-lifecycle-action', ['menuAction' => true, 'action' => 'remove', 'actionIcon' => 'remove-containers', 'actionLabel' => \MM\Aeris\Support\Copy::text('sites.organization-actions.remove-containers-keep-data')])
                    @endif
                </form>
                @if ($environment->status !== 'unknown')
                    <details>
                        <summary class="danger" title="@copy('sites.organization-actions.permanently-delete-site')" aria-label="@copy('sites.organization-actions.permanently-delete-site-value', ['value' => $site->title])"><svg class="site-action-icon" aria-hidden="true"><use href="#icon-delete"></use></svg><span>@copy('sites.organization-actions.permanently-delete-site')</span></summary>
                        <form method="post" action="{{ route($siteActionPrefix.'.destroy', [$organization->id, $site->id]) }}" x-data="{ busy: false }" x-on:submit="busy = true">
                            @csrf @method('DELETE')
                            <p>@copy('sites.organization-actions.permanent-deletion-warning')</p>
                            <p>@copy('common.deletion.cloudflare-cleanup')</p>
                            <label for="delete-site-{{ $site->id }}">@copy('sites.organization-actions.type-value-to-permanently-delete-this-site', ['value' => $site->slug])</label>
                            <input id="delete-site-{{ $site->id }}" name="confirmation" required>
                            <button class="button button-danger" type="submit" :disabled="busy"><span x-show="!busy">@copy('sites.organization-actions.permanently-delete-site')</span><span class="spinner" x-cloak x-show="busy">@copy('sites.organization-actions.deleting')</span></button>
                        </form>
                    </details>
                @endif
            </div>
        </details>
    </div>
@endif
@if ($siteTableMode === 'management' && $canManageInfrastructure && $environment->name === 'development' && $environment->worker_action_pending && $environment->worker_action_pending !== 'address')
    <details>
        <summary>@copy('sites.organization-actions.unconfirmed-operation')</summary>
        <form method="post" action="{{ route('organizations.sites.release-action', [$organization, $site->id]) }}">
            @csrf
            <p>@copy('sites.organization-actions.the-value-operation-is-unconfirmed-or-in-progress-inspect-the-worker-and', ['value' => $environment->worker_action_pending])</p>
            <label class="checkbox-label"><input type="checkbox" name="inspected" value="1" required> @copy('sites.organization-actions.i-inspected-the-worker-and-confirmed-all-related-work-has-stopped')</label>
            <label for="release-action-{{ $site->id }}">@copy('sites.organization-actions.type-value-to-clear-this-operation', ['value' => $site->slug])</label>
            <input id="release-action-{{ $site->id }}" name="confirmation" required>
            <button class="button button-secondary" type="submit">@copy('sites.organization-actions.clear-operation-only')</button>
        </form>
    </details>
@endif
@if ($siteTableMode === 'management' && $canManageInfrastructure && $environment->name === 'development' && (! $environment->worker_claim_confirmed || $environment->worker_deletion_pending))
    <details>
        <summary>@copy('sites.organization-actions.unconfirmed-reservation')</summary>
        <form method="post" action="{{ route('organizations.sites.release-reservation', [$organization, $site->id]) }}">
            @csrf
            <p>@copy('sites.organization-actions.inspect-the-worker-site-data-and-dns-first-do-not-release-while-the-requ')</p>
            <label class="checkbox-label"><input type="checkbox" name="inspected" value="1" required> @copy('sites.organization-actions.i-inspected-the-worker-and-dns-resolved-any-remaining-data-and-confirmed')</label>
            <label for="release-site-{{ $site->id }}">@copy('sites.organization-actions.type-value-to-release-this-reservation', ['value' => $site->slug])</label>
            <input id="release-site-{{ $site->id }}" name="confirmation" required>
            <button class="button button-secondary" type="submit">@copy('sites.organization-actions.release-reservation-only')</button>
        </form>
    </details>
@endif
