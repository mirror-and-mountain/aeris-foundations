@extends('aeris::sites.layout')

@section('title', \MM\Aeris\Support\Copy::text('settings.edit.text-portal-settings'))

@section('content')
    @php($activeTab = $activeTab ?? 'general')
    @include('aeris::settings.navigation', ['activeTab' => $activeTab])
    @if ($activeTab === 'general')
    <form class="card" method="post" action="{{ route('settings.update') }}" enctype="multipart/form-data">
        @csrf
        @method('PUT')
        <h2>@copy('settings.edit.text-appearance-and-support') @include('aeris::guides.trigger', ['guide' => 'settings.edit.branding', 'title' => \MM\Aeris\Support\Copy::text('settings.edit.text-appearance-and-support')])</h2>

        <label for="portal_name">@copy('settings.edit.label-portal-name')</label>
        <input id="portal_name" name="portal_name" value="{{ old('portal_name', $settings->portal_name) }}" maxlength="80" required>

        <label for="support_email">@copy('settings.edit.label-portal-support-email')</label>
        <input id="support_email" name="support_email" type="email" value="{{ old('support_email', $settings->support_email) }}" maxlength="254">

        <label for="support_url">@copy('settings.edit.label-portal-support-link')</label>
        <input id="support_url" name="support_url" type="url" value="{{ old('support_url', $settings->support_url) }}" maxlength="2048">

        <fieldset>
            <legend>@copy('settings.edit.legend-colour-scheme')</legend>
            <div class="palette-options">
                @foreach ($palettes as $key => $name)
                    <label>
                        <input type="radio" name="palette" value="{{ $key }}" @checked(old('palette', $settings->palette) === $key)>
                        <span class="swatch swatch-{{ $key }}" aria-hidden="true"></span>
                        {{ \MM\Aeris\Support\Copy::text('settings.edit.palettes.'.$key) }}
                    </label>
                @endforeach
            </div>
        </fieldset>

        <label for="logo">@copy('settings.edit.label-header-logo')</label>
        <input id="logo" name="logo" type="file" accept="image/png,image/jpeg,image/webp">
        @if ($settings->logo_path)
            <label class="checkbox-label"><input type="checkbox" name="remove_logo" value="1" @checked(old('remove_logo'))> @copy('settings.edit.label-remove-current-logo')</label>
        @endif

        <button class="button" type="submit">@copy('settings.edit.button-save-settings')</button>
    </form>

    @else
    <h2>@copy('settings.edit.text-portal-features') @include('aeris::guides.trigger', ['guide' => 'settings.edit.features', 'title' => \MM\Aeris\Support\Copy::text('settings.edit.text-portal-features')])</h2>
    <form class="card" method="post" action="{{ route('settings.features.update') }}">
        @csrf
        @method('PUT')
        <fieldset>
            <legend>@copy('settings.edit.legend-organization-management')</legend>
            @php($organizationChoice = $settings->organizations_enabled === null ? 'default' : ($settings->organizations_enabled ? 'enabled' : 'disabled'))
            <label class="checkbox-label"><input type="radio" name="organizations_enabled" value="default" @checked(old('organizations_enabled', $organizationChoice) === 'default')> @copy('settings.edit.label-use-environment-default'){{ \MM\Aeris\Support\Copy::text('settings.edit.'.(config('aeris.organizations_enabled') ? 'on' : 'off')) }})</label>
            <label class="checkbox-label"><input type="radio" name="organizations_enabled" value="enabled" @checked(old('organizations_enabled', $organizationChoice) === 'enabled')> @copy('settings.edit.label-enabled')</label>
            <label class="checkbox-label"><input type="radio" name="organizations_enabled" value="disabled" @checked(old('organizations_enabled', $organizationChoice) === 'disabled')> @copy('settings.edit.label-disabled')</label>
        </fieldset>
        <fieldset>
            <legend>@copy('settings.edit.legend-user-sign-in')</legend>
            @php($userChoice = $settings->users_enabled === null ? 'default' : ($settings->users_enabled ? 'enabled' : 'disabled'))
            <label class="checkbox-label"><input type="radio" name="users_enabled" value="default" @checked(old('users_enabled', $userChoice) === 'default')> @copy('settings.edit.label-use-environment-default'){{ \MM\Aeris\Support\Copy::text('settings.edit.'.(config('aeris.users_enabled') ? 'on' : 'off')) }})</label>
            <label class="checkbox-label"><input type="radio" name="users_enabled" value="enabled" @checked(old('users_enabled', $userChoice) === 'enabled')> @copy('settings.edit.label-enabled')</label>
            <label class="checkbox-label"><input type="radio" name="users_enabled" value="disabled" @checked(old('users_enabled', $userChoice) === 'disabled')> @copy('settings.edit.label-disabled')</label>
        </fieldset>
        <fieldset>
            <legend>@copy('settings.edit.legend-local-site-creation')</legend>
            @php($localCreationChoice = $settings->local_site_creation_enabled === null ? 'default' : ($settings->local_site_creation_enabled ? 'enabled' : 'disabled'))
            <label class="checkbox-label"><input type="radio" name="local_site_creation_enabled" value="default" @checked(old('local_site_creation_enabled', $localCreationChoice) === 'default')> @copy('settings.edit.label-use-environment-default'){{ \MM\Aeris\Support\Copy::text('settings.edit.'.(config('aeris.local_site_creation_enabled') ? 'on' : 'off')) }})</label>
            <label class="checkbox-label"><input type="radio" name="local_site_creation_enabled" value="enabled" @checked(old('local_site_creation_enabled', $localCreationChoice) === 'enabled')> @copy('settings.edit.label-enabled')</label>
            <label class="checkbox-label"><input type="radio" name="local_site_creation_enabled" value="disabled" @checked(old('local_site_creation_enabled', $localCreationChoice) === 'disabled')> @copy('settings.edit.label-disabled')</label>
        </fieldset>
        <button class="button" type="submit">@copy('settings.edit.button-save-feature-settings')</button>
    </form>
    @endif
@endsection
