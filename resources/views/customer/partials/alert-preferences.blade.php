@php
    $selectedEvents = old('events', $selectedEvents);
    $selectedSites = old('site_ids', $selectedSites);
@endphp
<form class="card" method="post" action="{{ route('customer.alerts.update', $organization->id) }}">
    @csrf @method('PUT')
    <h2>@copy('pages.alerts.title')</h2>
    <p>@copy('pages.alerts.explicit-recipient-description')</p>
    <p class="muted">{{ \MM\Aeris\Support\Copy::text($membership->role === 'owner' ? 'pages.alerts.customer-owner-description' : 'pages.alerts.customer-admin-description') }}</p>
    <label for="alert-recipients">@copy('forms.alerts.recipients')</label>
    <textarea id="alert-recipients" name="recipients" rows="3">{{ old('recipients', implode("\n", $recipients)) }}</textarea>
    <p class="muted">@copy('forms.alerts.recipients-help')</p>
    <fieldset>
        <legend>@copy('forms.alerts.customer-sites')</legend>
        <div class="form-grid items-start">
            @forelse ($sites as $site)
                <label class="checkbox-label">
                    <input type="checkbox" name="site_ids[]" value="{{ $site->id }}" @checked(is_array($selectedSites) && in_array((string) $site->id, array_map('strval', $selectedSites), true))>
                    {{ $site->title }}
                </label>
            @empty
                <p class="muted">@copy('pages.alerts.customer-sites-empty')</p>
            @endforelse
        </div>
    </fieldset>
    <fieldset>
        <legend>@copy('forms.alerts.environments')</legend>
        <div class="form-grid items-start">
            @foreach (\MM\Aeris\Alerts\AlertType::environments() as $type)
                <label class="checkbox-label">
                    <input type="checkbox" name="events[]" value="{{ $type->value }}" @checked(is_array($selectedEvents) && in_array($type->value, $selectedEvents, true))>
                    {{ $type->label() }}
                </label>
            @endforeach
        </div>
    </fieldset>
    <button type="submit">@copy('forms.alerts.save')</button>
</form>
