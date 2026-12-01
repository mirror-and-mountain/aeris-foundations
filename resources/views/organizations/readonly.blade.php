@extends('aeris::sites.layout')
@section('title', $organization->name)
@section('content')
    <h1>{{ $organization->name }}</h1>
    <p><a href="{{ route('organizations.index') }}">All organizations</a></p>
    <p>Read-only access</p>
    <h2>Sites and environments</h2>
    @include('aeris::sites.organization-table', ['siteTableMode' => 'readonly', 'canManageInfrastructure' => false])
    @if ($usersEnabled)
        <h2>Users</h2>
        @include('aeris::user.member-filter')
        <div class="card table-scroll"><table>
            <thead><tr><th scope="col">Name</th><th scope="col">Email</th><th scope="col">Role</th></tr></thead>
            <tbody>
            @forelse ($members as $member)
                <tr><td>{{ $member->name }}</td><td>{{ $member->email }}</td><td>{{ ucfirst($member->pivot->role->value) }}</td></tr>
            @empty
                <tr><td colspan="3">No users found.</td></tr>
            @endforelse
            </tbody>
        </table></div>
        @include('aeris::user.member-pagination')
    @endif
    <h2>Domains</h2>
    <div class="card">
        @forelse ($domains as $domain)
            <p>{{ $domain->hostname }} — {{ $domain->verified_at ? 'verified' : 'unverified' }}</p>
        @empty
            <p>No domains yet.</p>
        @endforelse
    </div>
@endsection
