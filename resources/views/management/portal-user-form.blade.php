@extends('aeris::sites.layout')
@section('title', $portalUser ? 'Edit portal user' : 'Create a portal user')
@section('content')
    <nav aria-label="Breadcrumb"><a href="{{ route('management.portal-users.index') }}">Portal users</a> / <span aria-current="page">{{ $portalUser ? $portalUser->name : 'Create' }}</span></nav>
    <h1>{{ $portalUser ? 'Edit portal user' : 'Create a portal user' }}</h1>
    @if ($errors->any()) <div class="notice error" role="alert"><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div> @endif
    <form class="card" method="post" action="{{ $portalUser ? route('management.portal-users.update', $portalUser->id) : route('management.portal-users.store') }}">
        @csrf
        @if ($portalUser) @method('PUT') @endif
        @unless ($portalUser)<p>No invitation is sent. Share the initial password securely and ask the person to change it after signing in.</p>@endunless
        <label for="portal-name">Name</label>
        <input id="portal-name" name="name" maxlength="255" value="{{ old('name', $portalUser?->name) }}" required>
        <label for="portal-email">Email</label>
        <input id="portal-email" name="email" type="email" maxlength="255" value="{{ old('email', $portalUser?->email) }}" required>
        @unless ($portalUser)
            <label for="portal-password">Initial password</label>
            <input id="portal-password" name="password" type="password" minlength="12" maxlength="72" autocomplete="new-password" required aria-describedby="portal-password-help">
            <small id="portal-password-help">Use at least 12 characters and no more than 72 bytes.</small>
            <label for="portal-confirm">Confirm password</label>
            <input id="portal-confirm" name="password_confirmation" type="password" minlength="12" maxlength="72" autocomplete="new-password" required>
        @endunless
        <label for="portal-role">Role</label>
        <select id="portal-role" name="role">
            <option value="view_only" @selected(old('role', $portalUser?->role->value ?? 'view_only') === 'view_only') @disabled($portalUser?->id === auth('management')->id())>View only</option>
            <option value="organization_manager" @selected(old('role', $portalUser?->role->value) === 'organization_manager') @disabled($portalUser?->id === auth('management')->id())>Organization manager</option>
            <option value="super_admin" @selected(old('role', $portalUser?->role->value) === 'super_admin')>Super admin</option>
        </select>
        <small>Super admins manage the whole portal. Organization managers manage assigned organizations. View-only users cannot make changes.</small>
        @if ($portalUser?->id === auth('management')->id()) <p class="muted">You cannot remove your own super admin access.</p> @endif
        @include('aeris::forms.fields', ['form' => 'portal_user', 'operation' => $portalUser ? 'update' : 'create', 'record' => $portalUser])
        <button class="button" type="submit">{{ $portalUser ? 'Save changes' : 'Create portal user' }}</button>
    </form>
    @if ($portalUser?->role === \MM\Aeris\Enums\PortalRole::OrganizationManager)
        <section class="card">
            <h2>Assigned organizations</h2>
            @forelse ($portalUser->organizationAssignments as $assignment)
                @php($assignedOrganization = $organizations->firstWhere('id', $assignment->organization_id))
                <form method="post" action="{{ route('management.portal-users.unassign', [$portalUser->id, $assignment->id]) }}">
                    @csrf @method('DELETE')
                    {{ $assignedOrganization?->name ?? 'Missing organization '.$assignment->organization_id }}
                    <button type="submit">Remove assignment</button>
                </form>
            @empty
                <p>No organizations assigned yet.</p>
            @endforelse
            <form method="post" action="{{ route('management.portal-users.assign', $portalUser->id) }}">
                @csrf
                <label for="assign-organization">Assign an organization</label>
                <select id="assign-organization" name="organization_id" required>
                    <option value="">Select an organization</option>
                    @foreach ($organizations as $organization)<option value="{{ $organization->id }}">{{ $organization->name }}</option>@endforeach
                </select>
                <button type="submit">Assign organization</button>
            </form>
        </section>
    @endif
    @if ($portalUser && $portalUser->id !== auth('management')->id())
        <p><a href="{{ route('management.portal-users.delete', $portalUser->id) }}">Delete this portal user</a></p>
    @endif
@endsection
