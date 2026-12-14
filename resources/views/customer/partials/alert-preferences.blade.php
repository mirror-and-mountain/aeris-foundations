@php
    $selectedEvents = old('events', $selectedEvents);
    $selectedSites = old('site_ids', $selectedSites);
@endphp
<form class="card" method="post" action="{{ route('customer.alerts.update', $organization->id) }}">
    @csrf @method('PUT')
    <h2>@copy('pages.alerts.title')</h2>
    <p>@copy('pages.alerts.recipient-description', ['email' => $customer->email])</p>
    <p class="muted">@copy('pages.alerts.customer-description')</p>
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
