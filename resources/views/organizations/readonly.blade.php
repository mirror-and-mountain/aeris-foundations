@extends('aeris::sites.layout')
@section('title', $organization->name)
@section('content')
    <h1>{{ $organization->name }}</h1>
    <p><a href="{{ route('organizations.index') }}">@copy('organizations.readonly.all-organizations')</a></p>
    <p>@copy('organizations.readonly.read-only-access')</p>
    <h2>@copy('organizations.readonly.sites-and-environments')</h2>
    @include('aeris::sites.organization-table', ['siteTableMode' => 'readonly', 'canManageInfrastructure' => false])
    @if ($usersEnabled)
        <h2>@copy('organizations.readonly.users')</h2>
        @include('aeris::user.member-filter')
        <div class="card table-scroll"><table>
            <thead><tr><th scope="col">@copy('organizations.readonly.name')</th><th scope="col">@copy('organizations.readonly.email')</th><th scope="col">@copy('organizations.readonly.role')</th></tr></thead>
            <tbody>
            @forelse ($members as $member)
                <tr><td>{{ $member->name }}</td><td>{{ $member->email }}</td><td>{{ \MM\Aeris\Support\Copy::text('organizations.readonly.roles.'.$member->pivot->role->value) }}</td></tr>
            @empty
                <tr><td colspan="3">@copy('organizations.readonly.no-users-found')</td></tr>
            @endforelse
            </tbody>
        </table></div>
        @include('aeris::user.member-pagination')
    @endif
    <h2>@copy('organizations.readonly.domains')</h2>
    <div class="card">
        @forelse ($domains as $domain)
            <p>{{ $domain->hostname }} — {{ $domain->verified_at ? \MM\Aeris\Support\Copy::text('organizations.readonly.verified') : \MM\Aeris\Support\Copy::text('organizations.readonly.unverified') }}</p>
        @empty
            <p>@copy('organizations.readonly.no-domains-yet')</p>
        @endforelse
    </div>
@endsection
