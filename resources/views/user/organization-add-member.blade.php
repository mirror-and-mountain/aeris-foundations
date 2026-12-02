@extends('aeris::sites.layout')
@section('title', 'Add people')
@section('content')
    <nav aria-label="Breadcrumb"><a href="{{ route('user.organizations.show', $organization->id) }}">{{ $organization->name }}</a> / <a href="{{ route('user.organizations.members', $organization->id) }}">People</a> / <span aria-current="page">Add people</span></nav>
    <h1>Add people</h1>
    <p>Invite someone by email, or create an account for them yourself.</p>
    @if ($errors->any()) <div class="notice error" role="alert"><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div> @endif
    <form class="card" method="post" action="{{ route('user.organizations.invitations.send', $organization->id) }}">
        @csrf
        <h2>Invite a user</h2>
        <p>We'll email them a link to join. Invitations expire after 48 hours.</p>
        <label for="email">Email</label>
        <input id="email" name="email" type="email" maxlength="255" value="{{ old('email') }}" required>
        <label for="role">Role</label>
        <select id="role" name="role">
            @foreach (\MM\Aeris\Enums\OrganizationRole::cases() as $role)
                <option value="{{ $role->value }}" @selected(old('role', 'viewer') === $role->value)>{{ ucfirst($role->value) }}</option>
            @endforeach
        </select>
        <button class="button" type="submit">Send invitation</button>
    </form>
    @include('aeris::user.create-account-form', ['action' => route('user.organizations.members.create', $organization->id)])
@endsection
