@foreach (app(\MM\Aeris\Forms\FormFields::class)->fields($form, $operation, request()) as $fieldName => $field)
    @php
        $fieldId = $form.'-'.$operation.'-'.($record?->getKey() ?? 'new').'-'.$fieldName;
        $fieldValue = old($fieldName, $record?->getAttribute($fieldName) ?? ($field['default'] ?? null));
        $fieldType = $field['type'] ?? 'text';
        $fieldCopy = 'aeris-copy.forms.'.$form.'.'.$operation.'.'.$fieldName;
        $fieldLabel = config($fieldCopy.'.label', $field['label']);
        $fieldHelp = config($fieldCopy.'.description', $field['help'] ?? null);
        $fieldValidationAttributes = new \Illuminate\View\ComponentAttributeBag($errors->has($fieldName) ? ['aria-invalid' => 'true', 'aria-describedby' => $fieldId.'-error'] : []);
    @endphp
    @if (isset($field['view']))
        @include($field['view'], ['field' => $field, 'name' => $fieldName, 'value' => $fieldValue, 'id' => $fieldId])
    @elseif ($fieldType === 'checkbox')
        <input type="hidden" name="{{ $fieldName }}" value="0">
        <div class="field-heading">
            <label class="checkbox-label" for="{{ $fieldId }}"><input id="{{ $fieldId }}" name="{{ $fieldName }}" type="checkbox" value="1" {{ $fieldValidationAttributes }} @if ($livewire ?? false) wire:model="extensionFields.{{ $fieldName }}" @endif @checked($fieldValue)> {{ $fieldLabel }}</label>
            @if (filled($fieldHelp)) @include('aeris::guides.trigger', ['guide' => 'forms.field', 'title' => $fieldLabel]) @endif
        </div>
    @else
        <div class="field-heading">
            <label for="{{ $fieldId }}">{{ $fieldLabel }}</label>
            @if (filled($fieldHelp)) @include('aeris::guides.trigger', ['guide' => 'forms.field', 'title' => $fieldLabel]) @endif
        </div>
        @if ($fieldType === 'textarea')
            <textarea id="{{ $fieldId }}" name="{{ $fieldName }}" rows="4" {{ $fieldValidationAttributes }} @if ($livewire ?? false) wire:model="extensionFields.{{ $fieldName }}" @endif>{{ $fieldValue }}</textarea>
        @elseif ($fieldType === 'select')
            <select id="{{ $fieldId }}" name="{{ $fieldName }}" {{ $fieldValidationAttributes }} @if ($livewire ?? false) wire:model="extensionFields.{{ $fieldName }}" @endif>
                @foreach ($field['options'] ?? [] as $option => $label)
                    <option value="{{ $option }}" @selected((string) $fieldValue === (string) $option)>{{ $label }}</option>
                @endforeach
            </select>
        @else
            <input id="{{ $fieldId }}" name="{{ $fieldName }}" type="{{ $fieldType }}" value="{{ $fieldValue }}" {{ $fieldValidationAttributes }} @if ($livewire ?? false) wire:model="extensionFields.{{ $fieldName }}" @endif>
        @endif
    @endif
    @error($fieldName)<p class="field-error" id="{{ $fieldId }}-error">{{ $message }}</p>@enderror
@endforeach
