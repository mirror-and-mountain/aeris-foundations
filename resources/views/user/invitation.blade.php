@extends('aeris::sites.layout')
@section('title', 'Accept invitation')
@section('head')
    <meta name="referrer" content="no-referrer">
@endsection
@section('content')
    <h1>Accept your invitation</h1>
    <p>Existing users must <a href="{{ route('user.login') }}">sign in</a> first, then reopen the invitation link.</p>
    @if ($errors->any())
        <div class="notice error" role="alert"><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
            <p>Reopen your invitation link to try again.</p>
        </div>
    @endif
    <form class="card" method="post" action="{{ route('user.invitations.submit') }}" id="invitation-form">
        @csrf
        <input type="hidden" name="token" id="invitation-token">
        @guest('web')
            <label for="name">Name</label>
            <input id="name" name="name" maxlength="255" required>
            <label for="password">Create a password</label>
            <input id="password" name="password" type="password" minlength="12" autocomplete="new-password" required>
            <label for="password_confirmation">Confirm password</label>
            <input id="password_confirmation" name="password_confirmation" type="password" minlength="12" autocomplete="new-password" required>
            @include('aeris::forms.fields', ['form' => 'user', 'operation' => 'create', 'record' => null])
        @endguest
        <p id="missing-token" class="error" hidden>Open the complete invitation link from your email to continue.</p>
        <button class="button" type="submit" id="accept-invitation" disabled>Accept invitation</button>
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
