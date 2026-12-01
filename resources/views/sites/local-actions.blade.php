@php
    $environment = $site->developmentEnvironment;
    $browserUrl = $environment?->browserUrl();
    $canOpen = $browserUrl !== null;
    $canOperate = $environment && $environment->worker_claim_confirmed && ! in_array($environment->status, ['provisioning', 'operating', 'purging', 'purge_failed', 'missing'], true);
    $canDelete = $environment && $environment->worker_claim_confirmed && ! in_array($environment->status, ['provisioning', 'operating', 'purging', 'missing'], true);
    $startAction = $canOperate && in_array($environment->status, ['stopped', 'removed'], true);
@endphp
@if ($environment && ! $environment->worker_claim_confirmed)
    <details>
        <summary>Release reservation</summary>
        <form method="post" action="{{ route('sites.release-reservation', $site) }}">
            @csrf
            <label for="release-{{ $site->id }}">Type {{ $site->slug }} to release the reservation</label>
            <input id="release-{{ $site->id }}" name="confirmation" required>
            <button class="button button-secondary" type="submit">Release reservation only</button>
        </form>
    </details>
@elseif ($environment?->status === 'ready')
    @if (! $canOpen && ! str_starts_with($environment->url ?? '', 'https://'))
        <p class="muted">The worker reports a host-local URL; external ingress is not configured.</p>
    @endif
@endif
<div class="site-action-bar">
    @if ($canOpen)
        <a class="icon-action" href="{{ $browserUrl }}" target="_blank" rel="noopener noreferrer" title="Open site" aria-label="Open site: {{ $site->title }}"><svg class="site-action-icon" aria-hidden="true"><use href="#icon-open-site"></use></svg></a>
    @endif
    @if ($canOperate)
        @include('aeris::sites.local-action', ['menuAction' => false, 'action' => $startAction ? 'start' : 'stop', 'actionIcon' => $startAction ? 'start' : 'stop', 'actionLabel' => $startAction ? 'Start containers' : 'Stop containers', 'loadingLabel' => $startAction ? 'Starting containers…' : 'Stopping containers…'])
    @endif
    @if ($canOpen || $canOperate || $canDelete)
        <details class="site-action-dropdown" x-data x-on:click.outside="$el.removeAttribute('open')" x-on:keydown.escape.stop="$el.removeAttribute('open'); $refs.toggle.focus()">
            <summary class="icon-action" title="More actions" aria-label="More actions: {{ $site->title }}" x-ref="toggle"><svg class="site-action-icon" aria-hidden="true"><use href="#icon-more"></use></svg></summary>
            <div class="site-action-menu">
                @if ($environment->status === 'ready')
                    <button type="button" wire:click="updateSiteInformation({{ $site->id }})" wire:loading.attr="disabled" wire:target="updateSiteInformation,operate">
                        <svg class="site-action-icon" aria-hidden="true" wire:loading.remove wire:target="updateSiteInformation({{ $site->id }})"><use href="#icon-refresh"></use></svg>
                        <span class="site-action-spinner" wire:loading.inline-block wire:target="updateSiteInformation({{ $site->id }})" role="status"><span class="sr-only">Updating site information…</span></span>
                        <span>Update site information</span>
                    </button>
                @endif
                @if ($canOpen)
                    <a href="{{ $browserUrl }}" target="_blank" rel="noopener noreferrer"><svg class="site-action-icon" aria-hidden="true"><use href="#icon-open-site"></use></svg><span>Open site</span></a>
                    <a href="{{ $browserUrl }}/wp-admin/" target="_blank" rel="noopener noreferrer" aria-label="WordPress admin: {{ $site->title }}"><svg class="site-action-icon" aria-hidden="true"><use href="#icon-portal-users"></use></svg><span>WordPress admin</span></a>
                @endif
                @if ($canOperate)
                    @include('aeris::sites.local-action', ['menuAction' => true, 'action' => $startAction ? 'start' : 'stop', 'actionIcon' => $startAction ? 'start' : 'stop', 'actionLabel' => $startAction ? 'Start containers' : 'Stop containers', 'loadingLabel' => $startAction ? 'Starting containers…' : 'Stopping containers…'])
                    @if ($environment->status !== 'removed')
                        @include('aeris::sites.local-action', ['menuAction' => true, 'action' => 'remove', 'actionIcon' => 'remove-containers', 'actionLabel' => 'Remove containers (keep data)', 'loadingLabel' => 'Removing containers…'])
                    @endif
                @endif
                @if ($canDelete)
                    <a class="danger" href="{{ route('sites.delete', $site) }}" aria-label="Permanently delete site: {{ $site->title }}"><svg class="site-action-icon" aria-hidden="true"><use href="#icon-delete"></use></svg><span>Permanently delete site</span></a>
                @endif
            </div>
        </details>
    @endif
</div>
<a class="button button-secondary" href="{{ route('sites.environments.index', $site) }}">Environments &amp; SSH</a>
