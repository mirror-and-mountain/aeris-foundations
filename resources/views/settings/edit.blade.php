@extends('aeris::sites.layout')

@section('title', 'Portal settings')

@section('content')
    <h1>Portal settings</h1>
    <p class="muted">Personalize the name, colours and logo shown in your portal.</p>
    <p><a href="{{ route('management.setup') }}">Open the portal setup guide</a></p>

    @if ($errors->any())
        <div class="notice error" role="alert">
            <strong>Could not save your settings.</strong>
            <ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        </div>
    @endif

    <form class="card" method="post" action="{{ route('settings.update') }}" enctype="multipart/form-data">
        @csrf
        @method('PUT')

        <label for="portal_name">Portal name</label>
        <input id="portal_name" name="portal_name" value="{{ old('portal_name', $settings->portal_name) }}" maxlength="80" required>

        <label for="support_email">Portal support email</label>
        <input id="support_email" name="support_email" type="email" value="{{ old('support_email', $settings->support_email) }}" maxlength="254" aria-describedby="support-email-help">
        <small id="support-email-help">Shown when users need help with an error. Leave blank to hide the contact link.</small>

        <label for="support_url">Portal support link</label>
        <input id="support_url" name="support_url" type="url" value="{{ old('support_url', $settings->support_url) }}" maxlength="2048" aria-describedby="support-link-help">
        <small id="support-link-help">A help desk or support page, starting with https:// or http://. Supply either contact, both, or neither.</small>

        <fieldset>
            <legend>Colour scheme</legend>
            <div class="palette-options">
                @foreach ($palettes as $key => $name)
                    <label>
                        <input type="radio" name="palette" value="{{ $key }}" @checked(old('palette', $settings->palette) === $key)>
                        <span class="swatch swatch-{{ $key }}" aria-hidden="true"></span>
                        {{ $name }}
                    </label>
                @endforeach
            </div>
        </fieldset>

        <label for="logo">Header logo</label>
        <input id="logo" name="logo" type="file" accept="image/png,image/jpeg,image/webp">
        <small>PNG, JPEG or WebP, up to 2 MB and 4096 × 4096 pixels.</small>
        @if ($settings->logo_path)
            <label class="checkbox-label"><input type="checkbox" name="remove_logo" value="1" @checked(old('remove_logo'))> Remove current logo</label>
        @endif

        <button class="button" type="submit">Save settings</button>
    </form>

    <h2>Portal features</h2>
    <form class="card" method="post" action="{{ route('settings.features.update') }}">
        @csrf
        @method('PUT')
        <fieldset>
            <legend>Organization management</legend>
            <p class="muted">Allows management users to create organization records.</p>
            @php($organizationChoice = $settings->organizations_enabled === null ? 'default' : ($settings->organizations_enabled ? 'enabled' : 'disabled'))
            <label class="checkbox-label"><input type="radio" name="organizations_enabled" value="default" @checked(old('organizations_enabled', $organizationChoice) === 'default')> Use environment default ({{ config('aeris.organizations_enabled') ? 'on' : 'off' }})</label>
            <label class="checkbox-label"><input type="radio" name="organizations_enabled" value="enabled" @checked(old('organizations_enabled', $organizationChoice) === 'enabled')> Enabled</label>
            <label class="checkbox-label"><input type="radio" name="organizations_enabled" value="disabled" @checked(old('organizations_enabled', $organizationChoice) === 'disabled')> Disabled</label>
        </fieldset>
        <fieldset>
            <legend>User sign-in</legend>
            <p class="muted">Requires organization management. Users can access their organizations; site management is separately gated.</p>
            @php($userChoice = $settings->users_enabled === null ? 'default' : ($settings->users_enabled ? 'enabled' : 'disabled'))
            <label class="checkbox-label"><input type="radio" name="users_enabled" value="default" @checked(old('users_enabled', $userChoice) === 'default')> Use environment default ({{ config('aeris.users_enabled') ? 'on' : 'off' }})</label>
            <label class="checkbox-label"><input type="radio" name="users_enabled" value="enabled" @checked(old('users_enabled', $userChoice) === 'enabled')> Enabled</label>
            <label class="checkbox-label"><input type="radio" name="users_enabled" value="disabled" @checked(old('users_enabled', $userChoice) === 'disabled')> Disabled</label>
        </fieldset>
        <fieldset>
            <legend>Local site creation</legend>
            <p class="muted">Allow portal users to create sites outside organizations. Disabling this hides creation controls and unused local-site navigation; existing local sites remain manageable. Organization site creation is unchanged.</p>
            @php($localCreationChoice = $settings->local_site_creation_enabled === null ? 'default' : ($settings->local_site_creation_enabled ? 'enabled' : 'disabled'))
            <label class="checkbox-label"><input type="radio" name="local_site_creation_enabled" value="default" @checked(old('local_site_creation_enabled', $localCreationChoice) === 'default')> Use environment default ({{ config('aeris.local_site_creation_enabled') ? 'on' : 'off' }})</label>
            <label class="checkbox-label"><input type="radio" name="local_site_creation_enabled" value="enabled" @checked(old('local_site_creation_enabled', $localCreationChoice) === 'enabled')> Enabled</label>
            <label class="checkbox-label"><input type="radio" name="local_site_creation_enabled" value="disabled" @checked(old('local_site_creation_enabled', $localCreationChoice) === 'disabled')> Disabled</label>
        </fieldset>
        <button class="button" type="submit">Save feature settings</button>
    </form>

@endsection
