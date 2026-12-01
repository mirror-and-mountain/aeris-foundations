@extends('aeris::sites.layout')

@section('title', 'User sign in')

@section('content')
    <h1>User sign in</h1>
    @if ($errors->any())
        <div class="notice error" role="alert"><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
    @endif
    <form class="card" method="post" action="{{ route('user.login.submit') }}">
        @csrf
        <label for="email">Email</label>
        <input id="email" name="email" type="email" value="{{ old('email') }}" autocomplete="username" required>
        <label for="password">Password</label>
        <input id="password" name="password" type="password" autocomplete="current-password" required>
        <button class="button" type="submit">Sign in</button>
    </form>
    @if (config('aeris.user_organization_creation_enabled'))
        <p><a href="{{ route('user.register') }}">Create an account</a></p>
    @endif
    @if (config('aeris.social_login_enabled'))
        <div class="card">
            <h2>Social sign in</h2>
            @foreach (['google' => 'Google', 'microsoft' => 'Microsoft', 'github' => 'GitHub'] as $provider => $label)
                @if (config('aeris.social_providers.'.$provider))
                    <p><a href="{{ route('user.social.login', $provider) }}">Continue with {{ $label }}</a></p>
                @endif
            @endforeach
        </div>
    @endif
@endsection
