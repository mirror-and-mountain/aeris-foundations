@extends('aeris::sites.layout')

@section('title', \MM\Aeris\Support\Copy::text('user.home.your-dashboard'))

@section('content')
    <h1>@copy('user.home.your-dashboard')</h1>
    @if (auth('web')->user()->email_verified_at === null)
        <form class="card" method="post" action="{{ route('user.verification.send') }}">
            @csrf
            <p>@copy('user.home.verify-your-email-address-before-creating-an')</p>
            <button type="submit">@copy('user.home.send-verification-email')</button>
        </form>
    @endif
    @if (config('aeris.user_organization_creation_enabled'))
        <p><a href="{{ route('user.organizations.create') }}">@copy('user.home.create-an-organization')</a></p>
    @endif
    <h2>@copy('user.home.your-organizations')</h2>
    @forelse ($organizations as $organization)
        <div class="card">
            <a href="{{ route('user.organizations.show', $organization->id) }}">{{ $organization->name }}</a>
            <p class="muted">@copy('user.home.role') {{ $organization->pivot->role->value }}</p>
        </div>
    @empty
        <p>@copy('user.home.you-are-not-a-member-of-any')</p>
    @endforelse
@endsection
