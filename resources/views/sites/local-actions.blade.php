@php
    $environment = $site->rootEnvironment;
    $browserUrl = $environment?->browserUrl();
    $canOpen = $browserUrl !== null;
    $canOperate = $environment && $environment->worker_claim_confirmed && ! in_array($environment->status, ['provisioning', 'operating', 'purging', 'purge_failed', 'missing'], true);
    $canDelete = $environment && $environment->worker_claim_confirmed && ! in_array($environment->status, ['provisioning', 'operating', 'purging', 'missing'], true);
    $startAction = $canOperate && in_array($environment->status, ['stopped', 'removed'], true);
@endphp
@if ($environment && ! $environment->worker_claim_confirmed)
    <details>
        <summary>@copy('sites.local-actions.release-reservation')</summary>
        <form method="post" action="{{ route('sites.release-reservation', $site) }}">
            @csrf
            <label for="release-{{ $site->id }}">@copy('sites.local-actions.type-value-to-release-the-reservation', ['value' => $site->slug])</label>
            <input id="release-{{ $site->id }}" name="confirmation" required>
            <button class="button button-secondary" type="submit">@copy('sites.local-actions.release-reservation-only')</button>
        </form>
    </details>
@elseif ($environment?->status === 'ready')
    @if (! $canOpen && ! str_starts_with($environment->url ?? '', 'https://'))
        <h3>@copy('sites.local-actions.site-address') @include('aeris::guides.trigger', ['guide' => 'sites.local-actions.addresses', 'title' => \MM\Aeris\Support\Copy::text('sites.local-actions.guide.addresses.heading')])</h3>
    @endif
@endif
<div class="site-action-bar">
    @if ($canOpen)
        <a class="icon-action" href="{{ $browserUrl }}" target="_blank" rel="noopener noreferrer" title="@copy('sites.local-actions.open-site')" aria-label="@copy('sites.local-actions.open-site-value', ['value' => $site->title])"><svg class="site-action-icon" aria-hidden="true"><use href="#icon-open-site"></use></svg></a>
    @endif
    @if ($canOperate)
        @include('aeris::sites.local-action', ['menuAction' => false, 'action' => $startAction ? 'start' : 'stop', 'actionIcon' => $startAction ? 'start' : 'stop', 'actionLabel' => $startAction ? \MM\Aeris\Support\Copy::text('sites.local-actions.start-containers') : \MM\Aeris\Support\Copy::text('sites.local-actions.stop-containers'), 'loadingLabel' => $startAction ? \MM\Aeris\Support\Copy::text('sites.local-actions.starting-containers') : \MM\Aeris\Support\Copy::text('sites.local-actions.stopping-containers')])
    @endif
    @if ($canOpen || $canOperate || $canDelete)
        <details class="site-action-dropdown" x-data x-on:click.outside="$el.removeAttribute('open')" x-on:keydown.escape.stop="$el.removeAttribute('open'); $refs.toggle.focus()">
            <summary class="icon-action" title="@copy('sites.local-actions.more-actions')" aria-label="@copy('sites.local-actions.more-actions-value', ['value' => $site->title])" x-ref="toggle"><svg class="site-action-icon" aria-hidden="true"><use href="#icon-more"></use></svg></summary>
            <div class="site-action-menu">
                @if ($environment->status === 'ready')
                    <button type="button" wire:click="updateSiteInformation({{ $site->id }})" wire:loading.attr="disabled" wire:target="updateSiteInformation,operate">
                        <svg class="site-action-icon" aria-hidden="true" wire:loading.remove wire:target="updateSiteInformation({{ $site->id }})"><use href="#icon-refresh"></use></svg>
                        <span class="site-action-spinner" wire:loading.inline-block wire:target="updateSiteInformation({{ $site->id }})" role="status"><span class="sr-only">@copy('sites.local-actions.updating-site-information')</span></span>
                        <span>@copy('sites.local-actions.update-site-information')</span>
                    </button>
                @endif
                @if ($canOpen)
                    <a href="{{ $browserUrl }}" target="_blank" rel="noopener noreferrer"><svg class="site-action-icon" aria-hidden="true"><use href="#icon-open-site"></use></svg><span>@copy('sites.local-actions.open-site')</span></a>
                    <a href="{{ $browserUrl }}/wp-admin/" target="_blank" rel="noopener noreferrer" aria-label="@copy('sites.local-actions.wordpress-admin-value', ['value' => $site->title])"><svg class="site-action-icon" aria-hidden="true"><use href="#icon-portal-users"></use></svg><span>@copy('sites.local-actions.wordpress-admin')</span></a>
                @endif
                @if ($canOperate)
                    @include('aeris::sites.local-action', ['menuAction' => true, 'action' => $startAction ? 'start' : 'stop', 'actionIcon' => $startAction ? 'start' : 'stop', 'actionLabel' => $startAction ? \MM\Aeris\Support\Copy::text('sites.local-actions.start-containers') : \MM\Aeris\Support\Copy::text('sites.local-actions.stop-containers'), 'loadingLabel' => $startAction ? \MM\Aeris\Support\Copy::text('sites.local-actions.starting-containers') : \MM\Aeris\Support\Copy::text('sites.local-actions.stopping-containers')])
                    @if ($environment->status !== 'removed')
                        @include('aeris::sites.local-action', ['menuAction' => true, 'action' => 'remove', 'actionIcon' => 'remove-containers', 'actionLabel' => \MM\Aeris\Support\Copy::text('sites.local-actions.remove-containers-keep-data'), 'loadingLabel' => \MM\Aeris\Support\Copy::text('sites.local-actions.removing-containers')])
                    @endif
                @endif
                @if ($canDelete)
                    <a class="danger" href="{{ route('sites.delete', $site) }}" aria-label="@copy('sites.local-actions.permanently-delete-site-value', ['value' => $site->title])"><svg class="site-action-icon" aria-hidden="true"><use href="#icon-delete"></use></svg><span>@copy('sites.local-actions.permanently-delete-site')</span></a>
                @endif
            </div>
        </details>
    @endif
</div>
<a class="button button-secondary" href="{{ route('sites.environments.index', $site) }}">@copy('sites.local-actions.environments')</a>
