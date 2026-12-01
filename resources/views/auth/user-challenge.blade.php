@extends('aeris::sites.layout')

@section('title', 'User two-factor challenge')

@section('content')
    <h1>Two-factor authentication</h1>
    <p class="muted">Enter a code from your authenticator or use a recovery code.</p>
    @if ($errors->any())
        <div class="notice error" role="alert"><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
    @endif
    <form class="card" method="post" action="{{ route('user.two-factor.submit') }}">
        @csrf
        <label for="code">Authenticator code</label>
        <input id="code" name="code" inputmode="numeric" autocomplete="one-time-code">
        <label for="recovery_code">Or recovery code</label>
        <input id="recovery_code" name="recovery_code" autocomplete="off">
        <button class="button" type="submit">Continue</button>
    </form>
@endsection
