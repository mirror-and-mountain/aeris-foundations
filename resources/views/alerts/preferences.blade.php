@php
    $alertOrganizationId = $alertOrganizationId ?? null;
    $scope = \MM\Aeris\Alerts\Services\AlertSubscriptions::scope($alertOrganizationId);
    $selection = \MM\Aeris\Alerts\Models\AlertSubscription::where('user_id', $alertUser->id)->where('scope', $scope)->first()?->events ?? [];
    $selection = old('events', $selection);
    $types = $alertOrganizationId === null && $alertUser->role === \MM\Aeris\Enums\PortalRole::SuperAdmin
        ? \MM\Aeris\Alerts\AlertType::cases() : \MM\Aeris\Alerts\AlertType::environments();
@endphp
<form class="card" method="post" action="{{ $alertAction }}">
    @csrf @method('PUT')
    <h2>@copy('pages.alerts.title')</h2>
    <p>@copy('pages.alerts.recipient-description', ['email' => $alertUser->email])</p>
    <p class="muted">{{ \MM\Aeris\Support\Copy::text($alertOrganizationId === null ? 'pages.alerts.global-description' : 'pages.alerts.organization-description') }}</p>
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
