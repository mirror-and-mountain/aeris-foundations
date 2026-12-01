@extends('aeris::sites.layout')
@section('title', 'Portal users')
@section('content')
    <h1>Portal users</h1>
    <p>Super admins manage the whole portal. Organization managers manage assigned organizations, including their sites and domains. View-only users can inspect organizations and users without making changes.</p>
    @if ($errors->any()) <div class="notice error" role="alert"><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div> @endif
    <details class="card" @if ($errors->any()) open @endif>
    <summary>Create a portal user</summary>
    <form method="post" action="{{ route('management.portal-users.store') }}">
        @csrf
        <label for="portal-name">Name</label><input id="portal-name" name="name" maxlength="255" required>
        <label for="portal-email">Email</label><input id="portal-email" name="email" type="email" maxlength="255" required>
        <label for="portal-password">Initial password (12 characters minimum, 72 bytes maximum)</label>
        <input id="portal-password" name="password" type="password" minlength="12" maxlength="72" autocomplete="new-password" required>
        <label for="portal-confirm">Confirm password</label><input id="portal-confirm" name="password_confirmation" type="password" minlength="12" maxlength="72" autocomplete="new-password" required>
        <label for="portal-role">Role</label>
        <select id="portal-role" name="role">
            <option value="view_only">View only</option><option value="organization_manager">Organization manager</option><option value="super_admin">Super admin</option>
        </select>
        @include('aeris::forms.fields', ['form' => 'portal_user', 'operation' => 'create', 'record' => null])
        <button class="button" type="submit">Create portal user</button>
    </form>
    </details>
    <form method="get" class="card directory-filters">
        <div><label for="portal-user-search">Search portal users</label>
        <input id="portal-user-search" name="q" type="search" maxlength="100" value="{{ request('q') }}"></div>
        <div><label for="portal-user-role">Filter by role</label>
        <select id="portal-user-role" name="role">
            <option value="">All roles</option>
            <option value="super_admin" @selected(request('role') === 'super_admin')>Super admin</option>
            <option value="organization_manager" @selected(request('role') === 'organization_manager')>Organization manager</option>
            <option value="view_only" @selected(request('role') === 'view_only')>View only</option>
        </select></div>
        <button type="submit">Filter</button>
    </form>
    <div class="card table-scroll"><table>
        <thead><tr><th scope="col">Name</th><th scope="col">Email</th><th scope="col">Role</th><th scope="col">Actions</th></tr></thead>
        <tbody>
        @forelse ($portalUsers as $portalUser)
        <tr><td>{{ $portalUser->name }}</td><td>{{ $portalUser->email }}</td><td>{{ match ($portalUser->role) {
            \MM\Aeris\Enums\PortalRole::SuperAdmin => 'Super admin',
            \MM\Aeris\Enums\PortalRole::OrganizationManager => 'Organization manager',
            \MM\Aeris\Enums\PortalRole::ViewOnly => 'View only',
        } }}</td><td>
        <details><summary>Manage portal user</summary>
            <form method="post" action="{{ route('management.portal-users.update', $portalUser->id) }}">
                @csrf @method('PUT')
                <label for="role-{{ $portalUser->id }}">Portal role</label>
                <select id="role-{{ $portalUser->id }}" name="role">
                    <option value="view_only" @selected($portalUser->role === \MM\Aeris\Enums\PortalRole::ViewOnly)>View only</option>
                    <option value="organization_manager" @selected($portalUser->role === \MM\Aeris\Enums\PortalRole::OrganizationManager)>Organization manager</option>
                    <option value="super_admin" @selected($portalUser->role === \MM\Aeris\Enums\PortalRole::SuperAdmin)>Super admin</option>
                </select>
                @include('aeris::forms.fields', ['form' => 'portal_user', 'operation' => 'update', 'record' => $portalUser])
                <button type="submit">Update portal user</button>
            </form>
            @if ($portalUser->role === \MM\Aeris\Enums\PortalRole::OrganizationManager)
                <h3>Assigned organizations</h3>
                @forelse ($portalUser->organizationAssignments as $assignment)
                    @php($assignedOrganization = $organizations->firstWhere('id', $assignment->organization_id))
                    <form method="post" action="{{ route('management.portal-users.unassign', [$portalUser->id, $assignment->id]) }}">
                        @csrf @method('DELETE')
                        {{ $assignedOrganization?->name ?? 'Missing organization '.$assignment->organization_id }}
                        <button type="submit">Remove assignment</button>
                    </form>
                @empty
                    <p>No organizations assigned.</p>
                @endforelse
                <form method="post" action="{{ route('management.portal-users.assign', $portalUser->id) }}">
                    @csrf
                    <label for="assign-{{ $portalUser->id }}">Assign organization</label>
                    <select id="assign-{{ $portalUser->id }}" name="organization_id" required>
                        <option value="">Select an organization</option>
                        @foreach ($organizations as $organization)<option value="{{ $organization->id }}">{{ $organization->name }}</option>@endforeach
                    </select>
                    <button type="submit">Assign</button>
                </form>
            @endif
        </details>
        </td></tr>
        @empty
        <tr><td colspan="4">No portal users found.</td></tr>
        @endforelse
        </tbody>
    </table></div>
    @if ($portalUsers->hasPages())
        <nav aria-label="Portal user pages">
            @if ($portalUsers->previousPageUrl()) <a href="{{ $portalUsers->previousPageUrl() }}">Previous</a> @endif
            <span>Page {{ $portalUsers->currentPage() }} of {{ $portalUsers->lastPage() }}</span>
            @if ($portalUsers->nextPageUrl()) <a href="{{ $portalUsers->nextPageUrl() }}">Next</a> @endif
        </nav>
    @endif
@endsection
