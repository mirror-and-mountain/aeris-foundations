<li>
    <a class="nav-link" href="{{ $href }}" @if ($current) aria-current="page" @endif @if ($navigate ?? false) wire:navigate @endif title="{{ $label }}">
        <svg class="nav-icon" aria-hidden="true" focusable="false"><use href="#icon-{{ $icon }}"></use></svg>
        <span class="nav-label">{{ $label }}</span>
    </a>
</li>
