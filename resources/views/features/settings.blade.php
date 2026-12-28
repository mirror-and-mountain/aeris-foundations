@extends('aeris::layouts.app')
@section('title', $feature->title)
@section('content')
    @if ($organization !== null)
        <nav class="breadcrumb" aria-label="@copy('pages.organizations.show.breadcrumb')"><a href="{{ route('organizations.show', $organization) }}">{{ $organization->name }}</a> / <span aria-current="page">{{ $feature->title }}</span></nav>
        @include('aeris::organizations.navigation')
    @else
        @include('aeris::settings.navigation', ['activeTab' => null])
    @endif
    <h2>{{ $feature->title }}</h2>
    @if (($tabs ?? []) !== [])
        <nav class="{{ $feature->id === 'aeris.customer-services' ? 'section-nav' : 'section-subnav' }}" aria-label="@copy('pages.features.settings-tabs', ['feature' => $feature->title])">
            @foreach ($tabs as $tab)
                <a href="{{ $tab['href'] }}" @if ($tab['current']) aria-current="page" @endif>{{ $tab['label'] }}</a>
            @endforeach
        </nav>
    @endif
    @php
        $action = match (true) {
            ($serviceType ?? null) !== null => route('settings.extensions.services.update', [$feature->id, $serviceType->id]),
            $organization !== null => route('organizations.extensions.update', ['organization' => $organization, 'feature' => $feature->id]),
            default => route('settings.extensions.update', $feature->id),
        };
        $hostingServiceSettings = ($serviceType ?? null)?->id === 'web-hosting';
        $hostingFeatureEnabled = app(\MM\Aeris\Features\Features::class)->enabled('aeris.web-hosting');
        $offeredApplications = [];
        if ($hostingServiceSettings) {
            foreach (app(\MM\Aeris\Applications\ApplicationRegistry::class)->ids() as $application) {
                $setting = \MM\Aeris\CustomerPortal\ServiceTypes\WebHosting::applicationSetting($application);
                $offeredApplications[$setting] = $hostingFeatureEnabled && (bool) old('feature_settings.'.$setting, $values[$setting] ?? false);
            }
        }
    @endphp
    <form class="card" method="post" action="{{ $action }}"
        @if ($hostingServiceSettings) x-data="{ offered: @js((object) $offeredApplications), get hostingEnabled() { return Object.values(this.offered).some(Boolean) } }" @endif>
        @csrf
        @method('PUT')
        @if ($hostingServiceSettings && ! $hostingFeatureEnabled)
            <p class="configuration-notice">@copy('pages.services.web-hosting.portal-required') <a href="{{ route('settings.features') }}">@copy('pages.settings.navigation.features')</a></p>
        @endif
        @if ($hostingServiceSettings && $offeredApplications !== [])
            <h3>@copy('pages.services.web-hosting.applications')</h3>
            <p class="muted">@copy('pages.services.web-hosting.applications-help')</p>
        @endif
        @foreach ($fields as $key => $field)
            @php
                $offerToggle = array_key_exists($key, $offeredApplications);
                $id = 'feature-'.$key;
                $name = 'feature_settings['.$key.']';
                $errorKey = 'feature_settings.'.$key;
                $value = $field->secret ? '' : old($errorKey, $values[$key]);
            @endphp
            <div class="form-field" @if ($hostingServiceSettings && $key === 'retention_days') x-cloak x-show="hostingEnabled" @endif>
                @if ($field->type === 'checkbox' && ! $field->secret)
                    <input type="hidden" name="{{ $name }}" value="0">
                    <label class="checkbox-label" for="{{ $id }}"><input id="{{ $id }}" name="{{ $name }}" type="checkbox" value="1" @checked($value && (! $offerToggle || $hostingFeatureEnabled)) @if ($offerToggle) x-model="offered[@js($key)]" @disabled(! $hostingFeatureEnabled) @endif> {{ $field->label }}</label>
                @else
                    <label for="{{ $id }}">{{ $field->label }}</label>
                    @if ($field->type === 'textarea' && ! $field->secret)
                        <textarea id="{{ $id }}" name="{{ $name }}" rows="4" @if ($errors->has($errorKey)) aria-invalid="true" @endif>{{ $value }}</textarea>
                    @elseif ($field->type === 'select')
                        <select id="{{ $id }}" name="{{ $name }}" @if ($errors->has($errorKey)) aria-invalid="true" @endif>
                            @foreach ($field->options as $option => $label)
                                <option value="{{ $option }}" @selected($value === $option)>{{ $label }}</option>
                            @endforeach
                        </select>
                    @else
                        <input id="{{ $id }}" name="{{ $name }}" type="{{ $field->secret ? 'password' : $field->type }}" value="{{ $value }}" @if ($field->secret) autocomplete="new-password" @endif @if ($errors->has($errorKey)) aria-invalid="true" @endif>
                    @endif
                @endif
                @if ($field->help !== '') <p class="muted">{{ $field->help }}</p> @endif
                @error($errorKey)<p class="field-error">{{ $message }}</p>@enderror
            </div>
        @endforeach
        <div class="card-footer">
            <button class="button" type="submit">@copy('pages.settings.edit.button-save-settings')</button>
        </div>
    </form>
@endsection
