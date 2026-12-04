@extends('aeris::sites.layout')
@section('title', $portalUser ? \MM\Aeris\Support\Copy::text('management.portal-user-form.edit-portal-user') : \MM\Aeris\Support\Copy::text('management.portal-user-form.create-a-portal-user'))
@section('content')
    <nav aria-label="@copy('management.portal-user-form.breadcrumb')"><a href="{{ route('management.portal-users.index') }}">@copy('management.portal-user-form.portal-users')</a> / <span aria-current="page">{{ $portalUser ? $portalUser->name : \MM\Aeris\Support\Copy::text('management.portal-user-form.create') }}</span></nav>
    <h1>{{ $portalUser ? \MM\Aeris\Support\Copy::text('management.portal-user-form.edit-portal-user') : \MM\Aeris\Support\Copy::text('management.portal-user-form.create-a-portal-user') }}</h1>
    <form class="card" method="post" action="{{ $portalUser ? route('management.portal-users.update', $portalUser->id) : route('management.portal-users.store') }}">
        @csrf
        @if ($portalUser) @method('PUT') @endif
        @unless ($portalUser)<p>@copy('management.portal-user-form.no-invitation-is-sent-share-the-initial')</p>@endunless
        <label for="portal-name">@copy('management.portal-user-form.name')</label>
        <input id="portal-name" name="name" maxlength="255" value="{{ old('name', $portalUser?->name) }}" required>
        <label for="portal-email">@copy('management.portal-user-form.email')</label>
        <input id="portal-email" name="email" type="email" maxlength="255" value="{{ old('email', $portalUser?->email) }}" required>
        @unless ($portalUser)
            <label for="portal-password">@copy('management.portal-user-form.initial-password')</label>
            <input id="portal-password" name="password" type="password" minlength="12" maxlength="72" autocomplete="new-password" required aria-describedby="portal-password-help">
            <small id="portal-password-help">@copy('management.portal-user-form.use-at-least-12-characters-and-no')</small>
            <label for="portal-confirm">@copy('management.portal-user-form.confirm-password')</label>
            <input id="portal-confirm" name="password_confirmation" type="password" minlength="12" maxlength="72" autocomplete="new-password" required>
        @endunless
        <h2><label for="portal-role">@copy('management.portal-user-form.role')</label> @include('aeris::guides.trigger', ['guide' => 'management.portal-user-form.role', 'title' => \MM\Aeris\Support\Copy::text('management.portal-user-form.role')])</h2>
        <select id="portal-role" name="role">
            <option value="view_only" @selected(old('role', $portalUser?->role->value ?? 'view_only') === 'view_only') @disabled($portalUser?->id === auth('management')->id())>@copy('management.portal-user-form.view-only')</option>
            <option value="organization_manager" @selected(old('role', $portalUser?->role->value) === 'organization_manager') @disabled($portalUser?->id === auth('management')->id())>@copy('management.portal-user-form.organization-manager')</option>
            <option value="super_admin" @selected(old('role', $portalUser?->role->value) === 'super_admin')>@copy('management.portal-user-form.super-admin')</option>
        </select>

        @if ($portalUser?->id === auth('management')->id()) <p class="muted">@copy('management.portal-user-form.you-cannot-remove-your-own-super-admin')</p> @endif
        @include('aeris::forms.fields', ['form' => 'portal_user', 'operation' => $portalUser ? 'update' : 'create', 'record' => $portalUser])
        <button class="button" type="submit">{{ $portalUser ? \MM\Aeris\Support\Copy::text('management.portal-user-form.save-changes') : \MM\Aeris\Support\Copy::text('management.portal-user-form.create-portal-user') }}</button>
    </form>
    @if ($portalUser?->role === \MM\Aeris\Enums\PortalRole::OrganizationManager)
        <section class="card">
            <h2>@copy('management.portal-user-form.assigned-organizations')</h2>
            @forelse ($portalUser->organizationAssignments as $assignment)
                @php($assignedOrganization = $organizations->firstWhere('id', $assignment->organization_id))
                <form method="post" action="{{ route('management.portal-users.unassign', [$portalUser->id, $assignment->id]) }}">
                    @csrf @method('DELETE')
                    {{ $assignedOrganization?->name ?? \MM\Aeris\Support\Copy::text('management.portal-user-form.missing-organization').$assignment->organization_id }}
                    <button type="submit">@copy('management.portal-user-form.remove-assignment')</button>
                </form>
            @empty
                <p>@copy('management.portal-user-form.no-organizations-assigned-yet')</p>
            @endforelse
            <form method="post" action="{{ route('management.portal-users.assign', $portalUser->id) }}">
                @csrf
                <label for="assign-organization">@copy('management.portal-user-form.assign-an-organization')</label>
                <select id="assign-organization" name="organization_id" required>
                    <option value="">@copy('management.portal-user-form.select-an-organization')</option>
                    @foreach ($organizations as $organization)<option value="{{ $organization->id }}">{{ $organization->name }}</option>@endforeach
                </select>
                <button type="submit">@copy('management.portal-user-form.assign-organization')</button>
            </form>
        </section>
    @endif
    @if ($portalUser && $portalUser->id !== auth('management')->id())
        <p><a href="{{ route('management.portal-users.delete', $portalUser->id) }}">@copy('management.portal-user-form.delete-this-portal-user')</a></p>
    @endif
@endsection
