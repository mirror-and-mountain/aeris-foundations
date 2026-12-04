@extends('aeris::sites.layout')
@section('title', \MM\Aeris\Support\Copy::text('user.organization-members.organization-members'))
@section('content')
    <nav aria-label="@copy('user.organization-members.breadcrumb')"><a href="{{ route('user.organizations.show', $organization->id) }}">{{ $organization->name }}</a> / <span aria-current="page">@copy('user.organization-members.people-and-security')</span></nav>
    <h1>@copy('user.organization-members.people-and-security')</h1>
    <form class="card" method="post" action="{{ route('user.organizations.security', $organization->id) }}">
        @csrf @method('PUT')
        <h2>@copy('user.organization-members.organization-security')</h2>
        <label for="require_mfa">@copy('user.organization-members.require-mfa-to-access-organization-sites')</label>
        <select id="require_mfa" name="require_mfa">
            <option value="0" @selected(! $organization->require_mfa)>@copy('user.organization-members.no')</option>
            <option value="1" @selected($organization->require_mfa)>@copy('user.organization-members.yes')</option>
        </select>
        <button class="button" type="submit">@copy('user.organization-members.save-policy')</button>
    </form>
    <h2>@copy('user.organization-members.users')</h2>
    @if ($organization->pivot->role === \MM\Aeris\Enums\OrganizationRole::Owner)
        <p><a class="button" href="{{ route('user.organizations.members.add', $organization->id) }}">@copy('user.organization-members.add-people')</a></p>
    @endif
    @include('aeris::user.member-filter')
    <div class="card table-scroll">
    <table>
        <thead><tr><th scope="col">@copy('user.organization-members.name')</th><th scope="col">@copy('user.organization-members.email')</th><th scope="col">@copy('user.organization-members.role')</th><th scope="col">@copy('user.organization-members.actions')</th></tr></thead>
        <tbody>
        @forelse ($members as $member)
            <tr><td>{{ $member->name }}</td><td>{{ $member->email }}</td><td>{{ \MM\Aeris\Support\Copy::text('user.organization-members.roles.'.$member->pivot->role->value) }}</td><td>
            @if ($organization->pivot->role === \MM\Aeris\Enums\OrganizationRole::Owner)
                <details><summary>@copy('user.organization-members.manage-membership')</summary>
                <p>@copy('user.organization-members.removing-a-person-ends-their-access-to')</p>
                <form method="post" action="{{ route('user.organizations.members.update', [$organization->id, $member->id]) }}">
                    @csrf @method('PUT')
                    <label for="member-{{ $member->id }}">@copy('user.organization-members.change-membership')</label>
                    <select id="member-{{ $member->id }}" name="role">
                        @foreach (\MM\Aeris\Enums\OrganizationRole::cases() as $role)
                            @if ($organization->pivot->role === \MM\Aeris\Enums\OrganizationRole::Owner || in_array($role, [\MM\Aeris\Enums\OrganizationRole::Member, \MM\Aeris\Enums\OrganizationRole::Viewer], true))
                                <option value="{{ $role->value }}" @selected($member->pivot->role === $role)>{{ \MM\Aeris\Support\Copy::text('user.organization-members.roles.'.$role->value) }}</option>
                            @endif
                        @endforeach
                        <option value="remove">@copy('user.organization-members.remove-member')</option>
                    </select>
                    <button class="button" type="submit">@copy('user.organization-members.update-membership')</button>
                </form>
                </details>
            @endif
            </td></tr>
        @empty
            <tr><td colspan="4">@copy('user.organization-members.no-users-found')</td></tr>
        @endforelse
        </tbody>
    </table>
    </div>
    @include('aeris::user.member-pagination')
    <h2>@copy('user.organization-members.pending-invitations')</h2>
    <div class="card">
        @forelse ($invitations as $invitation)
            <p>{{ $invitation->email }} — {{ $invitation->role->value }} @copy('user.organization-members.expires') {{ $invitation->expires_at->toDateTimeString() }})</p>
            @if ($organization->pivot->role === \MM\Aeris\Enums\OrganizationRole::Owner || in_array($invitation->role, [\MM\Aeris\Enums\OrganizationRole::Member, \MM\Aeris\Enums\OrganizationRole::Viewer], true))
                <form method="post" action="{{ route('user.organizations.invitations.revoke', [$organization->id, $invitation]) }}">
                    @csrf @method('DELETE')
                    <button class="button" type="submit">@copy('user.organization-members.revoke')</button>
                </form>
            @endif
        @empty
            <p>@copy('user.organization-members.no-pending-invitations')</p>
        @endforelse
    </div>
@endsection
