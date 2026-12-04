@extends('aeris::sites.layout')
@section('title', \MM\Aeris\Support\Copy::text('user.organization-add-member.add-people'))
@section('content')
    <nav aria-label="@copy('user.organization-add-member.breadcrumb')"><a href="{{ route('user.organizations.show', $organization->id) }}">{{ $organization->name }}</a> / <a href="{{ route('user.organizations.members', $organization->id) }}">@copy('user.organization-add-member.people')</a> / <span aria-current="page">@copy('user.organization-add-member.add-people')</span></nav>
    <h1>@copy('user.organization-add-member.add-people') @include('aeris::guides.trigger', ['guide' => 'user.organization-add-member.add-people', 'title' => \MM\Aeris\Support\Copy::text('user.organization-add-member.add-people')])</h1>

    <form class="card" method="post" action="{{ route('user.organizations.invitations.send', $organization->id) }}">
        @csrf
        <h2>@copy('user.organization-add-member.invite-a-user') @include('aeris::guides.trigger', ['guide' => 'user.organization-add-member.invite-a-user', 'title' => \MM\Aeris\Support\Copy::text('user.organization-add-member.invite-a-user')])</h2>

        <label for="email">@copy('user.organization-add-member.email')</label>
        <input id="email" name="email" type="email" maxlength="255" value="{{ old('email') }}" required>
        <label for="role">@copy('user.organization-add-member.role')</label>
        <select id="role" name="role">
            @foreach (\MM\Aeris\Enums\OrganizationRole::cases() as $role)
                <option value="{{ $role->value }}" @selected(old('role', 'viewer') === $role->value)>{{ \MM\Aeris\Support\Copy::text('user.organization-add-member.roles.'.$role->value) }}</option>
            @endforeach
        </select>
        <button class="button" type="submit">@copy('user.organization-add-member.send-invitation')</button>
    </form>
    @include('aeris::user.create-account-form', ['action' => route('user.organizations.members.create', $organization->id)])
@endsection
