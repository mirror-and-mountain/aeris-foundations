@extends('aeris::sites.layout')
@section('title', \MM\Aeris\Support\Copy::text('user.organization-mfa.mfa-required'))
@section('content')
    <h1>@copy('user.organization-mfa.two-factor-authentication-required')</h1>
    <p>{{ $organization->name }} @copy('user.organization-mfa.requires-two-factor-authentication-before-you-can')</p>
    <p><a href="{{ route('user.security') }}">@copy('user.organization-mfa.set-up-two-factor-authentication')</a></p>
@endsection
