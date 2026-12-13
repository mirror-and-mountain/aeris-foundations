@extends('aeris::layouts.customer')
@section('title', 'Organization invitation')
@section('content')
    <h1>@copy('pages.customer-portals.invitation')</h1>
    <p>Invitation for {{ $invitation->email }}.</p>
    @if (auth('customer')->check() && auth('customer')->user()->email !== $invitation->email)
        <p>Sign out and sign in with the invited account.</p>
    @elseif ($existing && ! auth('customer')->check())
        <p><a href="{{ route('customer.login') }}">Sign in</a>, then open this invitation again.</p>
    @else
        <form class="card" method="post" action="{{ route('customer.invitations.accept', $token) }}">
            @csrf
            @unless (auth('customer')->check())
                <label for="name">Name</label><input id="name" name="name" maxlength="80" required>
                <label for="password">Password</label><input id="password" name="password" type="password" minlength="12" maxlength="256" autocomplete="new-password" required>
                <label for="password_confirmation">Confirm password</label><input id="password_confirmation" name="password_confirmation" type="password" minlength="12" maxlength="256" autocomplete="new-password" required>
            @endunless
            <button type="submit">@copy('pages.customer-portals.accept-invitation')</button>
        </form>
    @endif
@endsection
