@foreach (app(\MM\Aeris\Forms\FormFields::class)->fields($form, $operation, request()) as $fieldName => $field)
    @php
        $fieldId = $form.'-'.$operation.'-'.($record?->getKey() ?? 'new').'-'.$fieldName;
        $fieldValue = old($fieldName, $record?->getAttribute($fieldName) ?? ($field['default'] ?? null));
        $fieldType = $field['type'] ?? 'text';
    @endphp
    @if (isset($field['view']))
        @include($field['view'], ['field' => $field, 'name' => $fieldName, 'value' => $fieldValue, 'id' => $fieldId])
    @elseif ($fieldType === 'checkbox')
        <input type="hidden" name="{{ $fieldName }}" value="0">
        <label class="checkbox-label" for="{{ $fieldId }}"><input id="{{ $fieldId }}" name="{{ $fieldName }}" type="checkbox" value="1" @if ($livewire ?? false) wire:model="extensionFields.{{ $fieldName }}" @endif @checked($fieldValue)> {{ $field['label'] }}</label>
    @else
        <label for="{{ $fieldId }}">{{ $field['label'] }}</label>
        @if ($fieldType === 'textarea')
            <textarea id="{{ $fieldId }}" name="{{ $fieldName }}" rows="4" @if ($livewire ?? false) wire:model="extensionFields.{{ $fieldName }}" @endif>{{ $fieldValue }}</textarea>
        @elseif ($fieldType === 'select')
            <select id="{{ $fieldId }}" name="{{ $fieldName }}" @if ($livewire ?? false) wire:model="extensionFields.{{ $fieldName }}" @endif>
                @foreach ($field['options'] ?? [] as $option => $label)
                    <option value="{{ $option }}" @selected((string) $fieldValue === (string) $option)>{{ $label }}</option>
                @endforeach
            </select>
        @else
            <input id="{{ $fieldId }}" name="{{ $fieldName }}" type="{{ $fieldType }}" value="{{ $fieldValue }}" @if ($livewire ?? false) wire:model="extensionFields.{{ $fieldName }}" @endif>
        @endif
    @endif
    @if (! empty($field['help']))<small>{{ $field['help'] }}</small>@endif
    @error($fieldName)<p class="notice error" role="alert">{{ $message }}</p>@enderror
@endforeach
