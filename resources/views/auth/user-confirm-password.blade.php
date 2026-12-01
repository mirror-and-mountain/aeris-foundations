@extends('aeris::sites.layout')

@section('title', 'Confirm password')

@section('content')
    <h1>Confirm your password</h1>
    <p class="muted">Confirm your password to continue.</p>
    @if ($errors->any())
        <div class="notice error" role="alert"><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
    @endif
    <form class="card" method="post" action="{{ route('user.password.confirm.submit') }}">
        @csrf
        <label for="password">Password</label>
        <input id="password" name="password" type="password" autocomplete="current-password" required>
        <button class="button" type="submit">Confirm</button>
    </form>
@endsection
