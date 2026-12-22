<div class="form-grid">
    @foreach (['name' => [100, 'Katapult (customised)'], 'repository' => [200, 'example-org/aeris-katapult-connector'], 'workflow' => [255, 'provision-worker.yml'], 'ref' => [255, '1.x'], 'environment' => [255, 'aeris-provisioning'], 'installation_id' => [20, '']] as $field => [$max, $placeholder])
        <label for="{{ $prefix }}-{{ $field }}">@copy('pages.integrations.github.connectors.fields.'.$field)
            <input id="{{ $prefix }}-{{ $field }}" name="{{ $field }}" value="{{ $values->{$field} ?? ($field === 'workflow' ? 'provision-worker.yml' : '') }}" maxlength="{{ $max }}" placeholder="{{ $placeholder }}" autocomplete="off" @if ($field !== 'installation_id') required @else inputmode="numeric" @endif>
        </label>
    @endforeach
    <label for="{{ $prefix }}-location">@copy('pages.integrations.github.connectors.fields.location_id')
        <select id="{{ $prefix }}-location" name="location_id" required>
            <option value="">@copy('pages.provisioning-profiles.choose')</option>
            @foreach ($locations as $location)
                <option value="{{ $location->id }}" @selected((string) ($values->location_id ?? '') === (string) $location->id)>{{ $location->name }}</option>
            @endforeach
        </select>
    </label>
</div>
<p class="field-help">@copy('pages.integrations.github.connectors.installation-help')</p>
