<button class="{{ $menuAction ? '' : 'icon-action' }}" type="submit" name="action" value="{{ $action }}" title="{{ $actionLabel }}" aria-label="@copy('sites.user-lifecycle-action.action-label', ['action' => $actionLabel, 'site' => $site->title])">
    <svg class="site-action-icon" aria-hidden="true"><use href="#icon-{{ $actionIcon }}"></use></svg>
    @if ($menuAction)<span>{{ $actionLabel }}</span>@endif
</button>
