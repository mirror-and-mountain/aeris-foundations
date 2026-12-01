<button class="{{ $menuAction ? '' : 'icon-action' }}" type="submit" name="action" value="{{ $action }}" title="{{ $actionLabel }}" aria-label="{{ $actionLabel }}: {{ $site->title }}">
    <svg class="site-action-icon" aria-hidden="true"><use href="#icon-{{ $actionIcon }}"></use></svg>
    @if ($menuAction)<span>{{ $actionLabel }}</span>@endif
</button>
