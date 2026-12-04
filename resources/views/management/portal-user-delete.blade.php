@extends('aeris::sites.layout')
@section('title', \MM\Aeris\Support\Copy::text('management.portal-user-delete.delete-portal-user'))
@section('content')
    <nav aria-label="@copy('management.portal-user-delete.breadcrumb')"><a href="{{ route('management.portal-users.index') }}">@copy('management.portal-user-delete.portal-users')</a> / <a href="{{ route('management.portal-users.edit', $portalUser->id) }}">{{ $portalUser->name }}</a> / <span aria-current="page">@copy('management.portal-user-delete.delete')</span></nav>
    <h1>@copy('management.portal-user-delete.delete-portal-user')</h1>
    <div class="card">
        @if ($portalUser->id === auth('management')->id())
            <p>@copy('management.portal-user-delete.you-cannot-delete-the-account-you-are')</p>
        @else
            <p>@copy('management.portal-user-delete.deleting') {{ $portalUser->name }} @copy('management.portal-user-delete.removes-their-access-to-the-portal-and')</p>
            <form method="post" action="{{ route('management.portal-users.destroy', $portalUser->id) }}">
                @csrf @method('DELETE')
                <label for="confirmation">@copy('management.portal-user-delete.type') {{ $portalUser->email }} @copy('management.portal-user-delete.to-confirm')</label>
                <input id="confirmation" name="confirmation" required>
                <button class="button button-danger" type="submit">@copy('management.portal-user-delete.delete-portal-user')</button>
                <a href="{{ route('management.portal-users.edit', $portalUser->id) }}">@copy('management.portal-user-delete.cancel')</a>
            </form>
        @endif
    </div>
@endsection
