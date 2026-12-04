@extends('aeris::sites.layout')
@section('title', \MM\Aeris\Support\Copy::text('user.invitation.accept-invitation'))
@section('head')
    <meta name="referrer" content="no-referrer">
@endsection
@section('content')
    <h1>@copy('user.invitation.accept-your-invitation')</h1>
    <p>@copy('user.invitation.existing-users-must') <a href="{{ route('user.login') }}">@copy('user.invitation.sign-in')</a> @copy('user.invitation.first-then-reopen-the-invitation-link')</p>
    @if ($errors->any())
        <p class="muted">@copy('user.invitation.reopen-your-invitation-link-to-try-again')</p>
    @endif
    <form class="card" method="post" action="{{ route('user.invitations.submit') }}" id="invitation-form">
        @csrf
        <input type="hidden" name="token" id="invitation-token">
        @guest('web')
            <label for="name">@copy('user.invitation.name')</label>
            <input id="name" name="name" maxlength="255" required>
            <label for="password">@copy('user.invitation.create-a-password')</label>
            <input id="password" name="password" type="password" minlength="12" autocomplete="new-password" required>
            <label for="password_confirmation">@copy('user.invitation.confirm-password')</label>
            <input id="password_confirmation" name="password_confirmation" type="password" minlength="12" autocomplete="new-password" required>
            @include('aeris::forms.fields', ['form' => 'user', 'operation' => 'create', 'record' => null])
        @endguest
        <p id="missing-token" class="error" hidden>@copy('user.invitation.open-the-complete-invitation-link-from-your')</p>
        <button class="button" type="submit" id="accept-invitation" disabled>@copy('user.invitation.accept-invitation')</button>
    </form>
    <script>
        const token = window.location.hash.slice(1);
        if (/^[a-f0-9]{64}$/.test(token)) {
            document.getElementById('invitation-token').value = token;
            document.getElementById('accept-invitation').disabled = false;
        } else {
            document.getElementById('missing-token').hidden = false;
        }
    </script>
@endsection
