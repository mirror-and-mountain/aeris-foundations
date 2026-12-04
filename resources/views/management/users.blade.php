@extends('aeris::sites.layout')

@section('title', \MM\Aeris\Support\Copy::text('management.users.users'))

@section('content')
    <h1>@copy('management.users.users') @include('aeris::guides.trigger', ['guide' => 'management.users.users', 'title' => \MM\Aeris\Support\Copy::text('management.users.users')])</h1>

    @if (auth('management')->user()->role === \MM\Aeris\Enums\PortalRole::SuperAdmin)
        <p>@copy('management.users.to-add-an-existing-user-open-an') <a href="{{ route('organizations.index') }}">@copy('management.users.organization')</a>.</p>
    @endif
    @if (auth('management')->user()->role === \MM\Aeris\Enums\PortalRole::SuperAdmin)
    <p><a class="button" href="{{ route('management.users.create') }}">@copy('management.users.create-a-user')</a></p>
    @endif
    <form method="get" class="card directory-filters">
        <div>
        <label for="user-search">@copy('management.users.search-users-by-name-or-email')</label>
        <input id="user-search" type="search" name="q" maxlength="100" value="{{ request('q') }}">
        </div><div>
        <label for="user-organization">@copy('management.users.filter-by-organization')</label>
        <select id="user-organization" name="organization">
            <option value="">@copy('management.users.all-organizations')</option>
            @foreach ($organizations as $organization)
                <option value="{{ $organization->id }}" @selected((string) request('organization') === (string) $organization->id)>{{ $organization->name }}</option>
            @endforeach
        </select>
        </div>
        <button class="button" type="submit">@copy('management.users.filter-users')</button>
    </form>
    <div class="card table-scroll">
    <table>
        <thead><tr><th scope="col">@copy('management.users.name')</th><th scope="col">@copy('management.users.email')</th><th scope="col">@copy('management.users.organizations')</th></tr></thead>
        <tbody>
    @forelse ($users as $user)
        <tr>
            <td>{{ $user->name }}</td><td>{{ $user->email }}</td><td>
            @forelse ($user->organizations as $organization)
                <p><a href="{{ route('organizations.show', $organization) }}">{{ $organization->name }}</a> — {{ \MM\Aeris\Support\Copy::text('management.users.roles.'.$organization->pivot->role->value) }}</p>
            @empty
                <p>@copy('management.users.this-account-has-no-organization')</p>
                @if (auth('management')->user()->role === \MM\Aeris\Enums\PortalRole::SuperAdmin)
                <form method="post" action="{{ route('management.users.destroy', $user->id) }}">
                    @csrf @method('DELETE')
                    <p>@copy('management.users.permanently-delete-this-account-and-its-linked')</p>
                    <label for="delete-user-{{ $user->id }}">@copy('management.users.type') {{ $user->email }} @copy('management.users.to-confirm')</label>
                    <input id="delete-user-{{ $user->id }}" name="confirmation" required>
                    <button class="button button-danger" type="submit">@copy('management.users.delete-unattached-account')</button>
                </form>
                @endif
            @endforelse
            </td>
        </tr>
    @empty
        <tr><td colspan="3">@copy('management.users.no-users-found')</td></tr>
    @endforelse
        </tbody>
    </table>
    </div>
    @if ($users->hasPages())
        <nav aria-label="@copy('management.users.user-pages')">
            @if ($users->previousPageUrl()) <a href="{{ $users->previousPageUrl() }}">@copy('management.users.previous')</a> @endif
            <span>@copy('management.users.page') {{ $users->currentPage() }} @copy('management.users.of') {{ $users->lastPage() }}</span>
            @if ($users->nextPageUrl()) <a href="{{ $users->nextPageUrl() }}">@copy('management.users.next')</a> @endif
        </nav>
    @endif
@endsection
