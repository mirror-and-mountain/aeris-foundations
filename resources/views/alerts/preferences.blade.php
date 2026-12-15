@php
    $alertOrganizationId = $alertOrganizationId ?? null;
    $scope = $alertOrganizationId === null ? 'operator:portal' : 'operator:'.$alertOrganizationId;
    $group = \MM\Aeris\Alerts\Models\AlertRecipientGroup::where('scope', $scope)->first();
    $selection = old('events', $group?->events ?? []);
    $types = $alertOrganizationId === null ? \MM\Aeris\Alerts\AlertType::operator() : \MM\Aeris\Alerts\AlertType::environments();
@endphp
<form class="card" method="post" action="{{ $alertAction }}">
    @csrf @method('PUT')
    <h2>@copy('pages.alerts.title')</h2>
    <p>@copy('pages.alerts.explicit-recipient-description')</p>
    <p class="muted">{{ \MM\Aeris\Support\Copy::text($alertOrganizationId === null ? 'pages.alerts.global-description' : 'pages.alerts.organization-description') }}</p>
    <label for="alert-recipients">@copy('forms.alerts.recipients')</label>
    <textarea id="alert-recipients" name="recipients" rows="3">{{ old('recipients', implode("\n", $group?->recipients ?? [])) }}</textarea>
    <p class="muted">@copy('forms.alerts.recipients-help')</p>
    @foreach ([true, false] as $administration)
        @php($groupTypes = array_filter($types, fn ($type) => $type->administration() === $administration))
        @if (count($groupTypes))
            <fieldset>
                <legend>{{ \MM\Aeris\Support\Copy::text($administration ? 'forms.alerts.administration' : 'forms.alerts.environments') }}</legend>
                <div class="form-grid items-start">
                    @foreach ($groupTypes as $type)
                        <label class="checkbox-label">
                            <input type="checkbox" name="events[]" value="{{ $type->value }}" @checked(is_array($selection) && in_array($type->value, $selection, true))>
                            {{ $type->label() }}
                        </label>
                    @endforeach
                </div>
            </fieldset>
        @endif
    @endforeach
    <button type="submit">@copy('forms.alerts.save')</button>
</form>
