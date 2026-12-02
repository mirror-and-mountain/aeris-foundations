@extends('aeris::sites.layout')
@section('title', 'Organization members')
@section('content')
    <nav aria-label="Breadcrumb"><a href="{{ route('user.organizations.show', $organization->id) }}">{{ $organization->name }}</a> / <span aria-current="page">People and security</span></nav>
    <h1>People and security</h1>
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
    <h2>Users</h2>
    @if ($organization->pivot->role === \MM\Aeris\Enums\OrganizationRole::Owner)
        <p><a class="button" href="{{ route('user.organizations.members.add', $organization->id) }}">Add people</a></p>
    @endif
    @include('aeris::user.member-filter')
    <div class="card table-scroll">
    <table>
        <thead><tr><th scope="col">Name</th><th scope="col">Email</th><th scope="col">Role</th><th scope="col">Actions</th></tr></thead>
        <tbody>
        @forelse ($members as $member)
            <tr><td>{{ $member->name }}</td><td>{{ $member->email }}</td><td>{{ ucfirst($member->pivot->role->value) }}</td><td>
            @if ($organization->pivot->role === \MM\Aeris\Enums\OrganizationRole::Owner)
                <details><summary>Manage membership</summary>
                <p>Removing a person ends their access to this organization but does not delete their account. Your organization must keep an owner.</p>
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
