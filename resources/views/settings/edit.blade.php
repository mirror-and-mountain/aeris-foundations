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

        <label for="logo">@copy('pages.settings.edit.label-header-logo')</label>
        <input id="logo" name="logo" type="file" accept="image/png,image/jpeg,image/webp">
        @if ($settings->logo_path)
            <label class="checkbox-label"><input type="checkbox" name="remove_logo" value="1" @checked(old('remove_logo'))> @copy('pages.settings.edit.label-remove-current-logo')</label>
        @endif

        <button class="button" type="submit">@copy('pages.settings.edit.button-save-settings')</button>
    </form>

    @else
    <h2>@copy('pages.settings.edit.text-portal-features') @include('aeris::guides.trigger', ['guide' => 'settings.edit.features', 'title' => \MM\Aeris\Support\Copy::text('pages.settings.edit.text-portal-features')])</h2>
    <form class="card" method="post" action="{{ route('settings.features.update') }}">
        @csrf
        @method('PUT')
        <fieldset>
            <legend>@copy('pages.settings.edit.legend-organization-management')</legend>
            @php($organizationChoice = $settings->organizations_enabled === null ? 'default' : ($settings->organizations_enabled ? 'enabled' : 'disabled'))
            <label class="checkbox-label"><input type="radio" name="organizations_enabled" value="default" @checked(old('organizations_enabled', $organizationChoice) === 'default')> @copy('pages.settings.edit.label-use-environment-default'){{ \MM\Aeris\Support\Copy::text('pages.settings.edit.'.(config('aeris.organizations_enabled') ? 'on' : 'off')) }})</label>
            <label class="checkbox-label"><input type="radio" name="organizations_enabled" value="enabled" @checked(old('organizations_enabled', $organizationChoice) === 'enabled')> @copy('pages.settings.edit.label-enabled')</label>
            <label class="checkbox-label"><input type="radio" name="organizations_enabled" value="disabled" @checked(old('organizations_enabled', $organizationChoice) === 'disabled')> @copy('pages.settings.edit.label-disabled')</label>
        </fieldset>
        <fieldset>
            <legend>@copy('pages.settings.edit.legend-local-site-creation')</legend>
            @php($localCreationChoice = $settings->local_site_creation_enabled === null ? 'default' : ($settings->local_site_creation_enabled ? 'enabled' : 'disabled'))
            <label class="checkbox-label"><input type="radio" name="local_site_creation_enabled" value="default" @checked(old('local_site_creation_enabled', $localCreationChoice) === 'default')> @copy('pages.settings.edit.label-use-environment-default'){{ \MM\Aeris\Support\Copy::text('pages.settings.edit.'.(config('aeris.local_site_creation_enabled') ? 'on' : 'off')) }})</label>
            <label class="checkbox-label"><input type="radio" name="local_site_creation_enabled" value="enabled" @checked(old('local_site_creation_enabled', $localCreationChoice) === 'enabled')> @copy('pages.settings.edit.label-enabled')</label>
            <label class="checkbox-label"><input type="radio" name="local_site_creation_enabled" value="disabled" @checked(old('local_site_creation_enabled', $localCreationChoice) === 'disabled')> @copy('pages.settings.edit.label-disabled')</label>
        </fieldset>
        <fieldset>
            <legend>@copy('pages.settings.edit.legend-demo-site')</legend>
            <p class="muted">@copy('pages.settings.edit.demo-site-requirements')</p>
            <p class="configuration-notice">@copy('pages.settings.edit.demo-site-incomplete')</p>
            <label class="checkbox-label"><input type="radio" name="demo_site_enabled" value="enabled" @checked(old('demo_site_enabled', $settings->demo_site_enabled ? 'enabled' : 'disabled') === 'enabled')> @copy('pages.settings.edit.label-enabled')</label>
            <label class="checkbox-label"><input type="radio" name="demo_site_enabled" value="disabled" @checked(old('demo_site_enabled', $settings->demo_site_enabled ? 'enabled' : 'disabled') === 'disabled')> @copy('pages.settings.edit.label-disabled')</label>
        </fieldset>
        <fieldset>
            <legend>@copy('pages.customer-portals.feature-title')</legend>
            <label class="checkbox-label"><input type="radio" name="customer_portals_enabled" value="enabled" @checked(old('customer_portals_enabled', $settings->customer_portals_enabled ? 'enabled' : 'disabled') === 'enabled')> @copy('pages.settings.edit.label-enabled')</label>
            <label class="checkbox-label"><input type="radio" name="customer_portals_enabled" value="disabled" @checked(old('customer_portals_enabled', $settings->customer_portals_enabled ? 'enabled' : 'disabled') === 'disabled')> @copy('pages.settings.edit.label-disabled')</label>
        </fieldset>
        <button class="button" type="submit">@copy('pages.settings.edit.button-save-feature-settings')</button>
    </form>
    @endif
@endsection
