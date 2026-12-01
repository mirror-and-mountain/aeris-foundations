@extends('aeris::sites.layout')

@section('title', 'Users')

@section('content')
    <h1>Users</h1>
    <p>Manage memberships and invitations within each organization.</p>
    @if (auth('management')->user()->role === \MM\Aeris\Enums\PortalRole::SuperAdmin)
        <p>To add an existing user, open an <a href="{{ route('organizations.index') }}">organization</a>.</p>
    @endif
    @if ($errors->any()) <div class="notice error" role="alert"><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div> @endif
    @if (auth('management')->user()->role === \MM\Aeris\Enums\PortalRole::SuperAdmin)
    <details class="card" @if ($errors->any()) open @endif>
        <summary>Create a user</summary>
        <form method="post" action="{{ route('management.users.store') }}">
            @csrf
            <p>This creates an independent account without an organization. No invitation or email is sent; share the initial password securely. The user must verify their email before creating an organization.</p>
            <label for="new-user-name">Name</label>
            <input id="new-user-name" name="name" maxlength="255" value="{{ old('name') }}" required>
            <label for="new-user-email">Email</label>
            <input id="new-user-email" name="email" type="email" maxlength="255" value="{{ old('email') }}" required>
            <label for="new-user-password">Initial password (12 characters minimum, 72 bytes maximum)</label>
            <input id="new-user-password" name="password" type="password" minlength="12" maxlength="72" autocomplete="new-password" required>
            <label for="new-user-confirm">Confirm password</label>
            <input id="new-user-confirm" name="password_confirmation" type="password" minlength="12" maxlength="72" autocomplete="new-password" required>
            @include('aeris::forms.fields', ['form' => 'user', 'operation' => 'create', 'record' => null])
            <button type="submit">Create user</button>
        </form>
    </details>
    @endif
    <form method="get" class="card directory-filters">
        <div>
        <label for="user-search">Search users by name or email</label>
        <input id="user-search" type="search" name="q" maxlength="100" value="{{ request('q') }}">
        </div><div>
        <label for="user-organization">Filter by organization</label>
        <select id="user-organization" name="organization">
            <option value="">All organizations</option>
            @foreach ($organizations as $organization)
                <option value="{{ $organization->id }}" @selected((string) request('organization') === (string) $organization->id)>{{ $organization->name }}</option>
            @endforeach
        </select>
        </div>
        <button class="button" type="submit">Filter users</button>
    </form>
    <div class="card table-scroll">
    <table>
        <thead><tr><th scope="col">Name</th><th scope="col">Email</th><th scope="col">Organizations</th></tr></thead>
        <tbody>
    @forelse ($users as $user)
        <tr>
            <td>{{ $user->name }}</td><td>{{ $user->email }}</td><td>
            @forelse ($user->organizations as $organization)
                <p><a href="{{ route('organizations.show', $organization) }}">{{ $organization->name }}</a> — {{ ucfirst($organization->pivot->role->value) }}</p>
            @empty
                <p>This account has no organization.</p>
                @if (auth('management')->user()->role === \MM\Aeris\Enums\PortalRole::SuperAdmin)
                <form method="post" action="{{ route('management.users.destroy', $user->id) }}">
                    @csrf @method('DELETE')
                    <p>Permanently delete this account and its linked identities. This cannot be undone.</p>
                    <label for="delete-user-{{ $user->id }}">Type {{ $user->email }} to confirm</label>
                    <input id="delete-user-{{ $user->id }}" name="confirmation" required>
                    <button class="button button-danger" type="submit">Delete unattached account</button>
                </form>
                @endif
            @endforelse
            </td>
        </tr>
    @empty
        <tr><td colspan="3">No users found.</td></tr>
    @endforelse
        </tbody>
    </table>
    </div>
    @if ($users->hasPages())
        <nav aria-label="User pages">
            @if ($users->previousPageUrl()) <a href="{{ $users->previousPageUrl() }}">Previous</a> @endif
            <span>Page {{ $users->currentPage() }} of {{ $users->lastPage() }}</span>
            @if ($users->nextPageUrl()) <a href="{{ $users->nextPageUrl() }}">Next</a> @endif
        </nav>
    @endif
@endsection
