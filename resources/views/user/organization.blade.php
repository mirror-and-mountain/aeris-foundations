@extends('aeris::sites.layout')
@section('title', $organization->name)
@section('content')
    <h1>{{ $organization->name }}</h1>
    <p><a href="{{ route('user.home') }}">Your organizations</a></p>
    @if (session('status')) <p class="notice" role="status">{{ session('status') }}</p> @endif
    @if ($errors->any()) <div class="notice error" role="alert"><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div> @endif
    @if (in_array($organization->pivot->role, [\MM\Aeris\Enums\OrganizationRole::Owner, \MM\Aeris\Enums\OrganizationRole::Admin], true))
        <p><a href="{{ route('user.organizations.members', $organization->id) }}">Members and security</a></p>
        <p><a href="{{ route('user.organizations.domains', $organization->id) }}">Domains</a></p>
    @endif
    @if ($organization->pivot->role === \MM\Aeris\Enums\OrganizationRole::Owner)
        <p><a href="{{ route('user.organizations.settings', $organization->id) }}">Organization settings</a></p>
    @endif
    <h2>Sites and environments</h2>
    @if (config('aeris.user_site_provisioning_enabled'))
        <p>Worker status does not verify public DNS, TLS or site routing.</p>
    @endif
    @if (config('aeris.user_site_provisioning_enabled') && in_array($organization->pivot->role, [\MM\Aeris\Enums\OrganizationRole::Owner, \MM\Aeris\Enums\OrganizationRole::Admin], true))
        <p><a href="{{ route('user.organizations.sites.create', $organization->id) }}">Create a site</a></p>
    @endif
    @include('aeris::sites.organization-table', ['siteTableMode' => 'user', 'canManageInfrastructure' => false])
@endsection
