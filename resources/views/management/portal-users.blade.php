@extends('aeris::sites.layout')
@section('title', \MM\Aeris\Support\Copy::text('management.portal-users.portal-users'))
@section('content')
    <h1>@copy('management.portal-users.portal-users') @include('aeris::guides.trigger', ['guide' => 'management.portal-users.portal-users', 'title' => \MM\Aeris\Support\Copy::text('management.portal-users.portal-users')])</h1>

    <p><a class="button" href="{{ route('management.portal-users.create') }}">@copy('management.portal-users.create-a-portal-user')</a></p>
    <form method="get" class="card directory-filters">
        <div><label for="portal-user-search">@copy('management.portal-users.search-portal-users')</label>
        <input id="portal-user-search" name="q" type="search" maxlength="100" value="{{ request('q') }}"></div>
        <div><label for="portal-user-role">@copy('management.portal-users.filter-by-role')</label>
        <select id="portal-user-role" name="role">
            <option value="">@copy('management.portal-users.all-roles')</option>
            <option value="super_admin" @selected(request('role') === 'super_admin')>@copy('management.portal-users.super-admin')</option>
            <option value="organization_manager" @selected(request('role') === 'organization_manager')>@copy('management.portal-users.organization-manager')</option>
            <option value="view_only" @selected(request('role') === 'view_only')>@copy('management.portal-users.view-only')</option>
        </select></div>
        <button type="submit">@copy('management.portal-users.filter')</button>
    </form>
    <div class="card table-scroll"><table>
        <thead><tr><th scope="col">@copy('management.portal-users.name')</th><th scope="col">@copy('management.portal-users.email')</th><th scope="col">@copy('management.portal-users.role')</th><th scope="col">@copy('management.portal-users.actions')</th></tr></thead>
        <tbody>
        @forelse ($portalUsers as $portalUser)
        <tr><td><a href="{{ route('management.portal-users.edit', $portalUser->id) }}">{{ $portalUser->name }}</a></td><td>{{ $portalUser->email }}</td><td>{{ match ($portalUser->role) {
            \MM\Aeris\Enums\PortalRole::SuperAdmin => \MM\Aeris\Support\Copy::text('management.portal-users.super-admin'),
            \MM\Aeris\Enums\PortalRole::OrganizationManager => \MM\Aeris\Support\Copy::text('management.portal-users.organization-manager'),
            \MM\Aeris\Enums\PortalRole::ViewOnly => \MM\Aeris\Support\Copy::text('management.portal-users.view-only'),
        } }}</td><td>
        <div class="site-action-bar"><a class="icon-action" href="{{ route('management.portal-users.edit', $portalUser->id) }}" title="@copy('management.portal-users.manage-value1', ['value1' => $portalUser->name])" aria-label="@copy('management.portal-users.manage-value1', ['value1' => $portalUser->name])"><svg class="site-action-icon" aria-hidden="true"><use href="#icon-edit"></use></svg></a></div>
        </td></tr>
        @empty
        <tr><td colspan="4">@copy('management.portal-users.no-portal-users-found')</td></tr>
        @endforelse
        </tbody>
    </table></div>
    @if ($portalUsers->hasPages())
        <nav aria-label="@copy('management.portal-users.portal-user-pages')">
            @if ($portalUsers->previousPageUrl()) <a href="{{ $portalUsers->previousPageUrl() }}">@copy('management.portal-users.previous')</a> @endif
            <span>@copy('management.portal-users.page') {{ $portalUsers->currentPage() }} @copy('management.portal-users.of') {{ $portalUsers->lastPage() }}</span>
            @if ($portalUsers->nextPageUrl()) <a href="{{ $portalUsers->nextPageUrl() }}">@copy('management.portal-users.next')</a> @endif
        </nav>
    @endif
@endsection
