@extends('aeris::sites.layout')

@section('title', \MM\Aeris\Support\Copy::text('auth.user-login.user-sign-in'))

@section('content')
    <h1>@copy('auth.user-login.user-sign-in')</h1>
    <form class="card" method="post" action="{{ route('user.login.submit') }}">
        @csrf
        <label for="email">@copy('auth.user-login.email')</label>
        <input id="email" name="email" type="email" value="{{ old('email') }}" autocomplete="username" required>
        <label for="password">@copy('auth.user-login.password')</label>
        <input id="password" name="password" type="password" autocomplete="current-password" required>
        <button class="button" type="submit">@copy('auth.user-login.sign-in')</button>
    </form>
    @if (config('aeris.user_organization_creation_enabled'))
        <p><a href="{{ route('user.register') }}">@copy('auth.user-login.create-an-account')</a></p>
    @endif
    @if (config('aeris.social_login_enabled'))
        <div class="card">
            <h2>@copy('auth.user-login.social-sign-in')</h2>
            @foreach (['google' => \MM\Aeris\Support\Copy::text('auth.user-login.providers.google'), 'microsoft' => \MM\Aeris\Support\Copy::text('auth.user-login.providers.microsoft'), 'github' => \MM\Aeris\Support\Copy::text('auth.user-login.providers.github')] as $provider => $label)
                @if (config('aeris.social_providers.'.$provider))
                    <p><a href="{{ route('user.social.login', $provider) }}">@copy('auth.user-login.continue-with', ['provider' => $label])</a></p>
                @endif
            @endforeach
        </div>
    @endif
@endsection
