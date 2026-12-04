<button class="{{ $menuAction ? '' : 'icon-action' }}" type="button" title="{{ $actionLabel }}" aria-label="@copy('sites.local-action.action-label', ['action' => $actionLabel, 'site' => $site->title])" wire:click="operate({{ $site->id }}, '{{ $action }}')" wire:loading.attr="disabled" wire:target="operate,refreshWordPressTitle">
    <svg class="site-action-icon" aria-hidden="true" wire:loading.remove wire:target="operate({{ $site->id }}, '{{ $action }}')"><use href="#icon-{{ $actionIcon }}"></use></svg>
    <span class="site-action-spinner" wire:loading.inline-block wire:target="operate({{ $site->id }}, '{{ $action }}')" role="status"><span class="sr-only">{{ $loadingLabel }}</span></span>
    @if ($menuAction)<span>{{ $actionLabel }}</span>@endif
</button>
