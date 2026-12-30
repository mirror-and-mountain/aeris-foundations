@extends('aeris::layouts.app')

@section('title', \MM\Aeris\Support\Copy::text('pages.settings.edit.text-portal-settings'))

@section('content')
    @php($activeTab = $activeTab ?? 'general')
    @include('aeris::settings.navigation', ['activeTab' => $activeTab])
    @if ($activeTab === 'general')
    <form class="card" method="post" action="{{ route('settings.update') }}" enctype="multipart/form-data">
        @csrf
        @method('PUT')
        <h2>@copy('pages.settings.edit.text-appearance-and-support') @include('aeris::guides.trigger', ['guide' => 'settings.edit.branding', 'title' => \MM\Aeris\Support\Copy::text('pages.settings.edit.text-appearance-and-support')])</h2>

        <label for="portal_name">@copy('pages.settings.edit.label-portal-name')</label>
        <input id="portal_name" name="portal_name" value="{{ old('portal_name', $settings->portal_name) }}" maxlength="80" required>

        <label for="support_email">@copy('pages.settings.edit.label-portal-support-email')</label>
        <input id="support_email" name="support_email" type="email" value="{{ old('support_email', $settings->support_email) }}" maxlength="254">

        <label for="support_url">@copy('pages.settings.edit.label-portal-support-link')</label>
        <input id="support_url" name="support_url" type="url" value="{{ old('support_url', $settings->support_url) }}" maxlength="2048">

        <label for="locale">@copy('pages.settings.edit.label-portal-locale')</label>
        <select id="locale" name="locale" aria-describedby="portal-locale-help">
            <option value="">@copy('pages.settings.edit.option-default-locale')</option>
            @foreach ($localeOptions as $locale => $label)
                <option value="{{ $locale }}" @selected(old('locale', $settings->locale) === $locale)>{{ __($label) }}</option>
            @endforeach
        </select>
        <p id="portal-locale-help" class="muted">@copy('pages.settings.edit.portal-locale-help')</p>

        <label for="logo">@copy('pages.settings.edit.label-header-logo')</label>
        <input id="logo" name="logo" type="file" accept="image/png,image/jpeg,image/webp">
        @if ($settings->logo_path)
            <label class="checkbox-label"><input type="checkbox" name="remove_logo" value="1" @checked(old('remove_logo'))> @copy('pages.settings.edit.label-remove-current-logo')</label>
        @endif

        <button class="button" type="submit">@copy('pages.settings.edit.button-save-settings')</button>
    </form>

    @if ($instanceCurrency !== null)
    <form class="card" method="post" action="{{ route('settings.currency.update') }}">
        @csrf
        @method('PUT')
        <h2>@copy('pages.instance-currency.title')</h2>
        <input type="hidden" name="expected_currency" value="{{ $instanceCurrency->currency }}">
        <label for="instance-currency">@copy('pages.instance-currency.label')</label>
        <input id="instance-currency" name="currency" maxlength="3" value="{{ old('currency', $instanceCurrency->currency) }}" aria-describedby="instance-currency-help" required>
        <p id="instance-currency-help" class="muted">@copy('pages.instance-currency.help')</p>
        @if ($instanceCurrency->locked_at !== null)<p class="notice">@copy('pages.instance-currency.locked')</p>@endif
        <button class="button" type="submit">@copy('pages.instance-currency.save')</button>
    </form>
    @endif

    <form class="card" method="post" action="{{ route('settings.security.update') }}">
        @csrf
        @method('PUT')
        <h2>@copy('pages.settings.edit.security-title')</h2>
        <input type="hidden" name="management_require_mfa" value="0">
        <label class="checkbox-label"><input type="checkbox" name="management_require_mfa" value="1" @checked(old('management_require_mfa', $settings->management_require_mfa ?? false))> @copy('pages.settings.edit.management-require-mfa')</label>
        <p class="muted">@copy('pages.settings.edit.management-require-mfa-help')</p>
        <button class="button" type="submit">@copy('pages.settings.edit.button-save-security')</button>
    </form>

    @else
    <h2>@copy('pages.settings.edit.text-portal-features') @include('aeris::guides.trigger', ['guide' => 'settings.edit.features', 'title' => \MM\Aeris\Support\Copy::text('pages.settings.edit.text-portal-features')])</h2>
    <form class="card" method="post" action="{{ route('settings.features.update') }}">
        @csrf
        @method('PUT')
        <fieldset>
            <legend>@copy('pages.services.web-hosting.title')</legend>
            <p class="muted">@copy('pages.services.web-hosting.feature-help')</p>
            @unless ($cloudflareConfigured)
                <p class="configuration-notice">@copy('pages.services.web-hosting.cloudflare-required')</p>
            @endunless
            <label class="checkbox-label"><input type="radio" name="web_hosting_enabled" value="enabled" @disabled(! $cloudflareConfigured) @checked(old('web_hosting_enabled', ($settings->web_hosting_enabled ?? true) ? 'enabled' : 'disabled') === 'enabled')> @copy('pages.settings.edit.label-enabled')</label>
            <label class="checkbox-label"><input type="radio" name="web_hosting_enabled" value="disabled" @checked(old('web_hosting_enabled', ($settings->web_hosting_enabled ?? true) ? 'enabled' : 'disabled') === 'disabled')> @copy('pages.settings.edit.label-disabled')</label>
        </fieldset>
        @if ($stripeConfigured)
        <fieldset>
            <legend>@copy('pages.customer-portals.feature-title')</legend>
            <label class="checkbox-label"><input type="radio" name="customer_portals_enabled" value="enabled" @checked(old('customer_portals_enabled', $settings->customer_portals_enabled ? 'enabled' : 'disabled') === 'enabled')> @copy('pages.settings.edit.label-enabled')</label>
            <label class="checkbox-label"><input type="radio" name="customer_portals_enabled" value="disabled" @checked(old('customer_portals_enabled', $settings->customer_portals_enabled ? 'enabled' : 'disabled') === 'disabled')> @copy('pages.settings.edit.label-disabled')</label>
        </fieldset>
        @endif
        <button class="button" type="submit">@copy('pages.settings.edit.button-save-feature-settings')</button>
    </form>
    @endif
@endsection
