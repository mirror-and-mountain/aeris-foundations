@extends('aeris::layouts.app')
@section('title', \MM\Aeris\Support\Copy::text('pages.users.delete.delete-portal-user'))
@section('content')
    <nav class="breadcrumb" aria-label="@copy('pages.users.delete.breadcrumb')"><a href="{{ route('management.users.index') }}">@copy('pages.users.delete.portal-users')</a> / <a href="{{ route('management.users.edit', $portalUser->id) }}">{{ $portalUser->name }}</a> / <span aria-current="page">@copy('pages.users.delete.delete')</span></nav>
    <h1>@copy('pages.users.delete.delete-portal-user')</h1>
    <div class="card">
        @if ($portalUser->id === auth('web')->id())
            <p>@copy('pages.users.delete.you-cannot-delete-the-account-you-are')</p>
        @else
            <p>@copy('pages.users.delete.deleting') {{ $portalUser->name }} @copy('pages.users.delete.removes-their-access-to-the-portal-and')</p>
            <form method="post" action="{{ route('management.users.destroy', $portalUser->id) }}">
                @csrf @method('DELETE')
                <label for="confirmation">@copy('pages.users.delete.type') {{ $portalUser->email }} @copy('pages.users.delete.to-confirm')</label>
                <input id="confirmation" name="confirmation" required>
                <button class="button button-danger" type="submit">@copy('pages.users.delete.delete-portal-user')</button>
                <a href="{{ route('management.users.edit', $portalUser->id) }}">@copy('pages.users.delete.cancel')</a>
            </form>
        @endif
    </div>
@endsection
