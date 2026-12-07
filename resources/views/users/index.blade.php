@extends('aeris::layouts.app')
@section('title', \MM\Aeris\Support\Copy::text('pages.users.index.portal-users'))
@section('content')
    <h1>@copy('pages.users.index.portal-users') @include('aeris::guides.trigger', ['guide' => 'users.index.portal-users', 'title' => \MM\Aeris\Support\Copy::text('pages.users.index.portal-users')])</h1>

    <p><a class="button" href="{{ route('management.users.create') }}">@copy('pages.users.index.create-a-portal-user')</a></p>
    <form method="get" class="card filter-bar">
        <div><label for="portal-user-search">@copy('pages.users.index.search-portal-users')</label>
        <input id="portal-user-search" name="q" type="search" maxlength="100" value="{{ request('q') }}"></div>
        <div><label for="portal-user-role">@copy('pages.users.index.filter-by-role')</label>
        <select id="portal-user-role" name="role">
            <option value="">@copy('pages.users.index.all-roles')</option>
            <option value="super_admin" @selected(request('role') === 'super_admin')>@copy('pages.users.index.super-admin')</option>
            <option value="organization_manager" @selected(request('role') === 'organization_manager')>@copy('pages.users.index.organization-manager')</option>
            <option value="view_only" @selected(request('role') === 'view_only')>@copy('pages.users.index.view-only')</option>
        </select></div>
        <button type="submit">@copy('pages.users.index.filter')</button>
    </form>
    <div class="card table-scroll"><table>
        <thead><tr><th scope="col">@copy('pages.users.index.name')</th><th scope="col">@copy('pages.users.index.email')</th><th scope="col">@copy('pages.users.index.role')</th><th scope="col">@copy('pages.users.index.actions')</th></tr></thead>
        <tbody>
        @forelse ($portalUsers as $portalUser)
        <tr><td><a href="{{ route('management.users.edit', $portalUser->id) }}">{{ $portalUser->name }}</a></td><td>{{ $portalUser->email }}</td><td>{{ match ($portalUser->role) {
            \MM\Aeris\Enums\PortalRole::SuperAdmin => \MM\Aeris\Support\Copy::text('pages.users.index.super-admin'),
            \MM\Aeris\Enums\PortalRole::OrganizationManager => \MM\Aeris\Support\Copy::text('pages.users.index.organization-manager'),
            \MM\Aeris\Enums\PortalRole::ViewOnly => \MM\Aeris\Support\Copy::text('pages.users.index.view-only'),
        } }}</td><td>
        <div class="action-bar"><a class="icon-action" href="{{ route('management.users.edit', $portalUser->id) }}" title="@copy('pages.users.index.manage-value1', ['value1' => $portalUser->name])" aria-label="@copy('pages.users.index.manage-value1', ['value1' => $portalUser->name])"><svg class="action-icon" aria-hidden="true"><use href="#icon-edit"></use></svg></a></div>
        </td></tr>
        @empty
        <tr><td colspan="4">@copy('pages.users.index.no-portal-users-found')</td></tr>
        @endforelse
        </tbody>
    </table></div>
    @if ($portalUsers->hasPages())
        <nav aria-label="@copy('pages.users.index.portal-user-pages')">
            @if ($portalUsers->previousPageUrl()) <a href="{{ $portalUsers->previousPageUrl() }}">@copy('pages.users.index.previous')</a> @endif
            <span>@copy('pages.users.index.page') {{ $portalUsers->currentPage() }} @copy('pages.users.index.of') {{ $portalUsers->lastPage() }}</span>
            @if ($portalUsers->nextPageUrl()) <a href="{{ $portalUsers->nextPageUrl() }}">@copy('pages.users.index.next')</a> @endif
        </nav>
    @endif
@endsection
