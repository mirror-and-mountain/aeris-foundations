@extends('aeris::sites.layout')

@section('title', 'Your dashboard')

@section('content')
    <h1>Your dashboard</h1>
    @if (session('status')) <p class="notice" role="status">{{ session('status') }}</p> @endif
    @if ($errors->any()) <div class="notice error" role="alert"><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div> @endif
    @if (auth('web')->user()->email_verified_at === null)
        <form class="card" method="post" action="{{ route('user.verification.send') }}">
            @csrf
            <p>Verify your email address before creating an organization or accepting an invitation for an existing account.</p>
            <button type="submit">Send verification email</button>
        </form>
    @endif
    @if (config('aeris.user_organization_creation_enabled'))
        <p><a href="{{ route('user.organizations.create') }}">Create an organization</a></p>
    @endif
    <h2>Your organizations</h2>
    @forelse ($organizations as $organization)
        <div class="card">
            <a href="{{ route('user.organizations.show', $organization->id) }}">{{ $organization->name }}</a>
            <p class="muted">Role: {{ $organization->pivot->role->value }}</p>
        </div>
    @empty
        <p>You are not a member of any organizations yet.</p>
    @endforelse
@endsection
