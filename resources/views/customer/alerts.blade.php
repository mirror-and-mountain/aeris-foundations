@extends('aeris::layouts.customer')
@section('title', \MM\Aeris\Support\Copy::text('pages.alerts.billing-title'))
@section('content')
    <nav class="mb-4" aria-label="@copy('pages.customer-portals.organizations')">
        <a href="{{ route('customer.organizations.show', $organization->id) }}">@copy('pages.alerts.customer-back')</a>
    </nav>
    <h1>{{ $organization->name }} — @copy('pages.alerts.billing-title')</h1>
    @include('aeris::customer.organization.navigation')
    @php($selectedEvents = old('events', $selectedEvents))
    <form class="card" method="post" action="{{ route('customer.alerts.update', $organization->id) }}">
        @csrf @method('PUT')
        <h2>@copy('pages.alerts.billing-title')</h2>
        <p>@copy('pages.alerts.explicit-recipient-description')</p>
        <p class="muted">@copy('pages.alerts.billing-description')</p>
        <label for="alert-recipients">@copy('forms.alerts.recipients')</label>
        <textarea id="alert-recipients" name="recipients" rows="3">{{ old('recipients', implode("\n", $recipients)) }}</textarea>
        <p class="muted">@copy('forms.alerts.recipients-help')</p>
        <fieldset>
            <legend>@copy('forms.alerts.billing')</legend>
            <div class="form-grid items-start">
                @foreach (\MM\Aeris\Alerts\AlertType::billingEvents() as $type)
                    <label class="checkbox-label">
                        <input type="checkbox" name="events[]" value="{{ $type->value }}" @checked(is_array($selectedEvents) && in_array($type->value, $selectedEvents, true))>
                        {{ $type->label() }}
                    </label>
                @endforeach
            </div>
        </fieldset>
        <button type="submit">@copy('forms.alerts.save')</button>
    </form>
    <p class="muted">@copy('pages.alerts.billing-site-alerts-note')</p>
@endsection
