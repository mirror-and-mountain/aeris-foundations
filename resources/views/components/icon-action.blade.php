@props(['icon', 'label', 'type' => 'button', 'href' => null, 'danger' => false])
@if ($href !== null)
    <a {{ $attributes->class(['icon-action', 'danger' => $danger]) }} href="{{ $href }}" title="{{ $label }}" aria-label="{{ $label }}">
        <svg class="action-icon" aria-hidden="true"><use href="#icon-{{ $icon }}"></use></svg>
    </a>
@else
    <button {{ $attributes->class(['icon-action', 'danger' => $danger]) }} type="{{ $type }}" title="{{ $label }}" aria-label="{{ $label }}">
        <svg class="action-icon" aria-hidden="true"><use href="#icon-{{ $icon }}"></use></svg>
    </button>
@endif
