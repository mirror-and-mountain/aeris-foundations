@extends('aeris::sites.layout')
@section('title', 'Organization members')
@section('content')
    <h1>{{ $organization->name }}: members and security</h1>
    <p><a href="{{ route('user.organizations.show', $organization->id) }}">Back to organization</a></p>
    @if (session('status')) <p class="notice" role="status">{{ session('status') }}</p> @endif
    @if ($errors->any()) <div class="notice error" role="alert"><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div> @endif
    <form class="card" method="post" action="{{ route('user.organizations.security', $organization->id) }}">
        @csrf @method('PUT')
        <h2>Organization security</h2>
        <label for="require_mfa">Require MFA to access organization sites</label>
        <select id="require_mfa" name="require_mfa">
            <option value="0" @selected(! $organization->require_mfa)>No</option>
            <option value="1" @selected($organization->require_mfa)>Yes</option>
        </select>
        <button class="button" type="submit">Save policy</button>
    </form>
    @if ($organization->pivot->role === \MM\Aeris\Enums\OrganizationRole::Owner)
        @include('aeris::user.create-account-form', ['action' => route('user.organizations.members.create', $organization->id)])
    @endif
    @if ($organization->pivot->role === \MM\Aeris\Enums\OrganizationRole::Owner)
    <form class="card" method="post" action="{{ route('user.organizations.invitations.send', $organization->id) }}">
        @csrf
        <h2>Invite a user</h2>
        <label for="email">Email</label>
        <input id="email" name="email" type="email" maxlength="255" required>
        <label for="role">Role</label>
        <select id="role" name="role">
            <option value="viewer">Viewer</option>
            <option value="member">Member</option>
            @if ($organization->pivot->role === \MM\Aeris\Enums\OrganizationRole::Owner)
                <option value="admin">Admin</option>
                <option value="owner">Owner</option>
            @endif
        </select>
        <button class="button" type="submit">Send invitation</button>
    </form>
    @endif
    <h2>Users</h2>
    @include('aeris::user.member-filter')
    <div class="card table-scroll">
    <table>
        <thead><tr><th scope="col">Name</th><th scope="col">Email</th><th scope="col">Role</th><th scope="col">Actions</th></tr></thead>
        <tbody>
        @forelse ($members as $member)
            <tr><td>{{ $member->name }}</td><td>{{ $member->email }}</td><td>{{ ucfirst($member->pivot->role->value) }}</td><td>
            @if ($organization->pivot->role === \MM\Aeris\Enums\OrganizationRole::Owner)
                <details><summary>Manage membership</summary>
                <form method="post" action="{{ route('user.organizations.members.update', [$organization->id, $member->id]) }}">
                    @csrf @method('PUT')
                    <label for="member-{{ $member->id }}">Change membership</label>
                    <select id="member-{{ $member->id }}" name="role">
                        @foreach (\MM\Aeris\Enums\OrganizationRole::cases() as $role)
                            @if ($organization->pivot->role === \MM\Aeris\Enums\OrganizationRole::Owner || in_array($role, [\MM\Aeris\Enums\OrganizationRole::Member, \MM\Aeris\Enums\OrganizationRole::Viewer], true))
                                <option value="{{ $role->value }}" @selected($member->pivot->role === $role)>{{ ucfirst($role->value) }}</option>
                            @endif
                        @endforeach
                        <option value="remove">Remove member</option>
                    </select>
                    <button class="button" type="submit">Update membership</button>
                </form>
                </details>
            @endif
            </td></tr>
        @empty
            <tr><td colspan="4">No users found.</td></tr>
        @endforelse
        </tbody>
    </table>
    </div>
    @include('aeris::user.member-pagination')
    <h2>Pending invitations</h2>
    <div class="card">
        @forelse ($invitations as $invitation)
            <p>{{ $invitation->email }} — {{ $invitation->role->value }} (expires {{ $invitation->expires_at->toDateTimeString() }})</p>
            @if ($organization->pivot->role === \MM\Aeris\Enums\OrganizationRole::Owner || in_array($invitation->role, [\MM\Aeris\Enums\OrganizationRole::Member, \MM\Aeris\Enums\OrganizationRole::Viewer], true))
                <form method="post" action="{{ route('user.organizations.invitations.revoke', [$organization->id, $invitation]) }}">
                    @csrf @method('DELETE')
                    <button class="button" type="submit">Revoke</button>
                </form>
            @endif
        @empty
            <p>No pending invitations.</p>
        @endforelse
    </div>
@endsection
