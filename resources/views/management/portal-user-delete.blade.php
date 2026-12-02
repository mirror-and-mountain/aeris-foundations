@extends('aeris::sites.layout')
@section('title', 'Delete portal user')
@section('content')
    <nav aria-label="Breadcrumb"><a href="{{ route('management.portal-users.index') }}">Portal users</a> / <a href="{{ route('management.portal-users.edit', $portalUser->id) }}">{{ $portalUser->name }}</a> / <span aria-current="page">Delete</span></nav>
    <h1>Delete portal user</h1>
    @if ($errors->any()) <div class="notice error" role="alert"><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div> @endif
    <div class="card">
        @if ($portalUser->id === auth('management')->id())
            <p>You cannot delete the account you are signed in with.</p>
        @else
            <p>Deleting {{ $portalUser->name }} removes their access to the portal and their organization assignments. Organizations, sites and their users will not be deleted. This cannot be undone.</p>
            <form method="post" action="{{ route('management.portal-users.destroy', $portalUser->id) }}">
                @csrf @method('DELETE')
                <label for="confirmation">Type {{ $portalUser->email }} to confirm</label>
                <input id="confirmation" name="confirmation" required>
                <button class="button button-danger" type="submit">Delete portal user</button>
                <a href="{{ route('management.portal-users.edit', $portalUser->id) }}">Cancel</a>
            </form>
        @endif
    </div>
@endsection
