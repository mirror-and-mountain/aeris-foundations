@extends('aeris::sites.layout')
@section('title', 'MFA required')
@section('content')
    <h1>Two-factor authentication required</h1>
    <p>{{ $organization->name }} requires two-factor authentication before you can access its sites.</p>
    <p><a href="{{ route('user.security') }}">Set up two-factor authentication</a></p>
@endsection
