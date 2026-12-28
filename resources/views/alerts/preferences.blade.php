{{--
    Categorised notification preferences shared by operator and customer settings.

    Expects: $alertId, $alertAction, $alertTitle, $alertDescription, $alertRecipients (array), $alertSelection (array),
    $alertOptional (array<AlertType>). Optional: $alertRequired (array<AlertType>), $alertRequiredNote, $alertNotes
    (category value => note), $alertReadonly.
--}}
@php
    $alertRequired = $alertRequired ?? [];
    $alertNotes = $alertNotes ?? [];
    $alertReadonly = $alertReadonly ?? false;
    $selection = old('events', $alertSelection);
    $selection = is_array($selection) ? $selection : [];
    $grouped = \MM\Aeris\Alerts\AlertType::byCategory(array_merge($alertOptional, $alertRequired));
    $categories = [];
    foreach (\MM\Aeris\Alerts\AlertCategory::cases() as $category) {
        if (isset($grouped[$category->value]) || isset($alertNotes[$category->value])) {
            $categories[$category->value] = $grouped[$category->value] ?? ['category' => $category, 'types' => []];
        }
    }
@endphp
<form class="card notification-preferences" id="{{ $alertId }}" method="post" action="{{ $alertAction }}">
    @csrf @method('PUT')
    <h2>{{ $alertTitle }}</h2>
    <p>{{ $alertDescription }}</p>
    @if (! empty($alertRequiredNote))
        <p class="muted">{{ $alertRequiredNote }}</p>
    @endif
    <label for="{{ $alertId }}-recipients">@copy('forms.alerts.recipients')</label>
    <textarea id="{{ $alertId }}-recipients" name="recipients" rows="3" @disabled($alertReadonly)>{{ old('recipients', implode("\n", $alertRecipients)) }}</textarea>
    <p class="muted">@copy('forms.alerts.recipients-help')</p>
    @error('recipients')<p class="error" role="alert">{{ $message }}</p>@enderror
    @error('recipients.*')<p class="error" role="alert">{{ $message }}</p>@enderror
    @error('events')<p class="error" role="alert">{{ $message }}</p>@enderror
    @foreach ($categories as $key => $group)
        <fieldset class="notification-category">
            <legend>{{ $group['category']->label() }}</legend>
            <p>{{ $alertNotes[$key] ?? $group['category']->description() }}</p>
            @if ($group['types'] !== [])
                <div class="form-grid items-start">
                    @foreach ($group['types'] as $type)
                        @if (in_array($type, $alertRequired, true))
                            <label class="checkbox-label">
                                <input type="checkbox" checked disabled>
                                {{ $type->label() }} <span class="tag">@copy('forms.alerts.always-sent')</span>
                            </label>
                        @else
                            <label class="checkbox-label">
                                <input type="checkbox" name="events[]" value="{{ $type->value }}" @checked(in_array($type->value, $selection, true)) @disabled($alertReadonly)>
                                {{ $type->label() }}
                            </label>
                        @endif
                    @endforeach
                </div>
            @endif
        </fieldset>
    @endforeach
    @unless ($alertReadonly)
        <button type="submit">@copy('forms.alerts.save')</button>
    @endunless
</form>
