@extends('aeris::sites.layout')
@section('title', \MM\Aeris\Support\Copy::text('management.user-create.create-a-user'))
@section('content')
    <nav aria-label="@copy('management.user-create.breadcrumb')"><a href="{{ route('management.users.index') }}">@copy('management.user-create.users')</a> / <span aria-current="page">@copy('management.user-create.create')</span></nav>
    <h1>@copy('management.user-create.create-a-user') @include('aeris::guides.trigger', ['guide' => 'management.user-create.create-a-user', 'title' => \MM\Aeris\Support\Copy::text('management.user-create.create-a-user')])</h1>

    <form class="card" method="post" action="{{ route('management.users.store') }}">
        @csrf
        <p>@copy('management.user-create.no-email-is-sent-share-the-initial')</p>
        <label for="new-user-name">@copy('management.user-create.name')</label>
        <input id="new-user-name" name="name" maxlength="255" value="{{ old('name') }}" required>
        <label for="new-user-email">@copy('management.user-create.email')</label>
        <input id="new-user-email" name="email" type="email" maxlength="255" value="{{ old('email') }}" required>
        <label for="new-user-password">@copy('management.user-create.initial-password')</label>
        <input id="new-user-password" name="password" type="password" minlength="12" maxlength="72" autocomplete="new-password" required aria-describedby="new-user-password-help">
        <small id="new-user-password-help">@copy('management.user-create.use-at-least-12-characters-and-no')</small>
        <label for="new-user-confirm">@copy('management.user-create.confirm-password')</label>
        <input id="new-user-confirm" name="password_confirmation" type="password" minlength="12" maxlength="72" autocomplete="new-password" required>
        @include('aeris::forms.fields', ['form' => 'user', 'operation' => 'create', 'record' => null])
        <button type="submit">@copy('management.user-create.create-user')</button>
    </form>
@endsection
