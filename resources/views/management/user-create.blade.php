@extends('aeris::sites.layout')
@section('title', 'Create a user')
@section('content')
    <nav aria-label="Breadcrumb"><a href="{{ route('management.users.index') }}">Users</a> / <span aria-current="page">Create</span></nav>
    <h1>Create a user</h1>
    <p>This creates an account without an organization. To add someone directly to an organization, open its People page instead.</p>
    @if ($errors->any()) <div class="notice error" role="alert"><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div> @endif
    <form class="card" method="post" action="{{ route('management.users.store') }}">
        @csrf
        <p>No email is sent. Share the initial password securely and ask the user to change it after signing in. They must verify their email before creating an organization.</p>
        <label for="new-user-name">Name</label>
        <input id="new-user-name" name="name" maxlength="255" value="{{ old('name') }}" required>
        <label for="new-user-email">Email</label>
        <input id="new-user-email" name="email" type="email" maxlength="255" value="{{ old('email') }}" required>
        <label for="new-user-password">Initial password</label>
        <input id="new-user-password" name="password" type="password" minlength="12" maxlength="72" autocomplete="new-password" required aria-describedby="new-user-password-help">
        <small id="new-user-password-help">Use at least 12 characters and no more than 72 bytes.</small>
        <label for="new-user-confirm">Confirm password</label>
        <input id="new-user-confirm" name="password_confirmation" type="password" minlength="12" maxlength="72" autocomplete="new-password" required>
        @include('aeris::forms.fields', ['form' => 'user', 'operation' => 'create', 'record' => null])
        <button type="submit">Create user</button>
    </form>
@endsection
