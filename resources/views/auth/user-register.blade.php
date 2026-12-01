@extends('aeris::sites.layout')
@section('title', 'Create an account')
@section('content')
    <h1>Create an account</h1>
    @if ($errors->any()) <div class="notice error" role="alert"><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div> @endif
    <form class="card" method="post" action="{{ route('user.register.submit') }}">
        @csrf
        <label for="name">Name</label>
        <input id="name" name="name" maxlength="255" value="{{ old('name') }}" required>
        <label for="email">Email</label>
        <input id="email" name="email" type="email" maxlength="255" value="{{ old('email') }}" required>
        <label for="password">Password (12 characters minimum, 72 bytes maximum)</label>
        <input id="password" name="password" type="password" minlength="12" maxlength="72" autocomplete="new-password" required>
        <label for="password-confirmation">Confirm password</label>
        <input id="password-confirmation" name="password_confirmation" type="password" minlength="12" maxlength="72" autocomplete="new-password" required>
        @include('aeris::forms.fields', ['form' => 'user', 'operation' => 'create', 'record' => null])
        <button class="button" type="submit">Create account</button>
    </form>
@endsection
