@extends('aeris::sites.layout')
@section('title', $organization ? \MM\Aeris\Support\Copy::text('user.organization-settings.organization-settings') : \MM\Aeris\Support\Copy::text('user.organization-settings.create-an-organization'))
@section('content')
    <nav aria-label="@copy('user.organization-settings.breadcrumb')"><a href="{{ $organization ? route('user.organizations.show', $organization->id) : route('user.home') }}">{{ $organization ? $organization->name : \MM\Aeris\Support\Copy::text('user.organization-settings.your-organizations') }}</a> / <span aria-current="page">{{ $organization ? \MM\Aeris\Support\Copy::text('user.organization-settings.settings') : \MM\Aeris\Support\Copy::text('user.organization-settings.create') }}</span></nav>
    <h1>{{ $organization ? \MM\Aeris\Support\Copy::text('user.organization-settings.organization-settings') : \MM\Aeris\Support\Copy::text('user.organization-settings.create-an-organization') }} @include('aeris::guides.trigger', ['guide' => 'user.organization-settings.overview', 'title' => \MM\Aeris\Support\Copy::text($organization ? 'user.organization-settings.organization-settings' : 'user.organization-settings.create-an-organization')])</h1>
    <form class="card" method="post" action="{{ $organization ? route('user.organizations.settings.update', $organization->id) : route('user.organizations.store') }}" x-data="{ edited: {{ $organization || old('slug') ? 'true' : 'false' }} }">
        @csrf
        @if ($organization) @method('PUT') @endif
        <label for="name">@copy('user.organization-settings.name')</label>
        <input id="name" name="name" maxlength="255" value="{{ old('name', $organization?->name) }}" required x-on:input="if (!edited) $refs.slug.value = $event.target.value.toLowerCase().trim().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 63).replace(/-+$/, '')">
        <label for="slug">@copy('user.organization-settings.short-name')</label>
        <input id="slug" name="slug" x-ref="slug" x-on:input="edited = true" maxlength="63" pattern="[a-z0-9]+(-[a-z0-9]+)*" value="{{ old('slug', $organization?->slug) }}" required>
        @include('aeris::forms.fields', ['form' => 'organization', 'operation' => $organization ? 'update' : 'create', 'record' => $organization])
        <button class="button" type="submit">{{ $organization ? \MM\Aeris\Support\Copy::text('user.organization-settings.save-organization') : \MM\Aeris\Support\Copy::text('user.organization-settings.create-organization') }}</button>
    </form>
    @if ($organization)
        <form class="card" method="post" action="{{ route('user.organizations.settings.destroy', $organization->id) }}">
            @csrf @method('DELETE')
            <h2>@copy('user.organization-settings.delete-organization')</h2>
            <p>@copy('user.organization-settings.sites-domain-claims-and-worker-assignments-must')</p>
            <label for="confirmation">@copy('user.organization-settings.type') {{ $organization->slug }} @copy('user.organization-settings.to-confirm')</label>
            <input id="confirmation" name="confirmation" required>
            <button type="submit">@copy('user.organization-settings.delete-organization')</button>
        </form>
    @endif
@endsection
