@php($selectedEvents = old('events', $siteAlertEvents))
<form class="card" id="site-alerts" method="post" action="{{ route('customer.sites.alerts.update', [$organization->id, $site->id]) }}">
    @csrf @method('PUT')
    <h2>@copy('pages.alerts.site-title')</h2>
    <p>@copy('pages.alerts.explicit-recipient-description')</p>
    <p class="muted">{{ \MM\Aeris\Support\Copy::text($membership->role === 'owner' ? 'pages.alerts.site-owner-description' : 'pages.alerts.site-admin-description') }}</p>
    <label for="site-alert-recipients">@copy('forms.alerts.recipients')</label>
    <textarea id="site-alert-recipients" name="recipients" rows="3">{{ old('recipients', implode("\n", $siteAlertRecipients)) }}</textarea>
    <p class="muted">@copy('forms.alerts.recipients-help')</p>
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
