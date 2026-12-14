<div x-data>
    @if (isset($icon))
        <button type="button" class="icon-action danger" x-on:click="$refs.cancelDialog.showModal()" title="{{ $triggerLabel ?? $label }}" aria-label="{{ $triggerLabel ?? $label }}"><svg class="action-icon" aria-hidden="true"><use href="#icon-{{ $icon }}"></use></svg></button>
    @else
        <button type="button" class="button-secondary" x-on:click="$refs.cancelDialog.showModal()">{{ $label }}</button>
    @endif
    <x-aeris::modal class="dialog-sm" x-ref="cancelDialog" aria-labelledby="{{ $dialogId }}">
        <div class="dialog-header">
            <h2 id="{{ $dialogId }}">{{ $label }}</h2>
            <button type="button" class="dialog-close" x-on:click="$refs.cancelDialog.close()" aria-label="@copy('pages.customer-portals.cancel-action')">&times;</button>
        </div>
        <p>{{ $description }}</p>
        <div class="dialog-actions">
            <button type="button" class="button-secondary" x-on:click="$refs.cancelDialog.close()">@copy('pages.customer-portals.cancel-action')</button>
            <form method="post" action="{{ $action }}">
                @csrf
                @if (($method ?? 'POST') !== 'POST') @method($method) @endif
                <button type="submit" class="button-danger">{{ $label }}</button>
            </form>
        </div>
    </x-aeris::modal>
</div>
