@extends('aeris::sites.layout')
@section('title', 'Portal users')
@section('content')
    <h1>Portal users</h1>
    <p>Super admins manage the whole portal. Organization managers manage assigned organizations, including their sites and domains. View-only users can inspect organizations and users without making changes.</p>
    @if ($errors->any()) <div class="notice error" role="alert"><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div> @endif
    <p><a class="button" href="{{ route('management.portal-users.create') }}">Create a portal user</a></p>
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
        <tr><td><a href="{{ route('management.portal-users.edit', $portalUser->id) }}">{{ $portalUser->name }}</a></td><td>{{ $portalUser->email }}</td><td>{{ match ($portalUser->role) {
            \MM\Aeris\Enums\PortalRole::SuperAdmin => 'Super admin',
            \MM\Aeris\Enums\PortalRole::OrganizationManager => 'Organization manager',
            \MM\Aeris\Enums\PortalRole::ViewOnly => 'View only',
        } }}</td><td>
        <div class="site-action-bar"><a class="icon-action" href="{{ route('management.portal-users.edit', $portalUser->id) }}" title="Manage {{ $portalUser->name }}" aria-label="Manage {{ $portalUser->name }}"><svg class="site-action-icon" aria-hidden="true"><use href="#icon-edit"></use></svg></a></div>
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
