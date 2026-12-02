@extends('aeris::sites.layout')
@section('title', $organization ? 'Organization settings' : 'Create an organization')
@section('content')
    <nav aria-label="Breadcrumb"><a href="{{ $organization ? route('user.organizations.show', $organization->id) : route('user.home') }}">{{ $organization ? $organization->name : 'Your organizations' }}</a> / <span aria-current="page">{{ $organization ? 'Settings' : 'Create' }}</span></nav>
    <h1>{{ $organization ? 'Organization settings' : 'Create an organization' }}</h1>
    @unless ($organization)<p>Start with a name. You can add people, sites and domains afterwards.</p>@endunless
    @if ($errors->any()) <div class="notice error" role="alert"><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div> @endif
    <form class="card" method="post" action="{{ $organization ? route('user.organizations.settings.update', $organization->id) : route('user.organizations.store') }}" x-data="{ edited: {{ $organization || old('slug') ? 'true' : 'false' }} }">
        @csrf
        @if ($organization) @method('PUT') @endif
        <label for="name">Name</label>
        <input id="name" name="name" maxlength="255" value="{{ old('name', $organization?->name) }}" required x-on:input="if (!edited) $refs.slug.value = $event.target.value.toLowerCase().trim().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 63).replace(/-+$/, '')">
        <label for="slug">Short name</label>
        <input id="slug" name="slug" x-ref="slug" x-on:input="edited = true" maxlength="63" pattern="[a-z0-9]+(-[a-z0-9]+)*" value="{{ old('slug', $organization?->slug) }}" required aria-describedby="slug-help">
        <small id="slug-help">A unique identifier for your organization. Use lowercase letters and numbers, separated by hyphens.</small>
        @include('aeris::forms.fields', ['form' => 'organization', 'operation' => $organization ? 'update' : 'create', 'record' => $organization])
        <button class="button" type="submit">{{ $organization ? 'Save organization' : 'Create organization' }}</button>
    </form>
    @if ($organization)
        <form class="card" method="post" action="{{ route('user.organizations.settings.destroy', $organization->id) }}">
            @csrf @method('DELETE')
            <h2>Delete organization</h2>
            <p>Sites, domain claims and worker assignments must be removed or transferred first. Contact management about worker assignments. Memberships and invitations will be removed; user accounts remain.</p>
            <label for="confirmation">Type {{ $organization->slug }} to confirm</label>
            <input id="confirmation" name="confirmation" required>
            <button type="submit">Delete organization</button>
        </form>
    @endif
@endsection
