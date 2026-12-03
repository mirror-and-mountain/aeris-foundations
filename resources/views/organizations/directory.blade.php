@extends('aeris::sites.layout')
@section('title', 'Organizations')
@section('content')
    <h1>Organizations</h1>
    <form method="get" class="card directory-filters">
        <div>
        <label for="organization-search">Search organizations</label>
        <input id="organization-search" type="search" name="q" maxlength="100" value="{{ request('q') }}">
        </div><div>
        <label for="site-filter">Filter by sites</label>
        <select id="site-filter" name="sites">
            <option value="">All organizations</option>
            <option value="with" @selected(request('sites') === 'with')>With sites</option>
            <option value="without" @selected(request('sites') === 'without')>Without sites</option>
        </select>
        </div>
        <button class="button" type="submit">Filter organizations</button>
    </form>
    <div class="card table-scroll"><table>
        <thead><tr><th scope="col">Organization</th><th scope="col">Slug</th><th scope="col">Sites</th><th scope="col">Actions</th></tr></thead>
        <tbody>
        @forelse ($organizations as $organization)
            <tr><td><a href="{{ route('organizations.show', $organization) }}">{{ $organization->name }}</a></td><td>{{ $organization->slug }}</td><td>{{ $organization->sites_count }}</td>
                <td><a href="{{ route('organizations.show', $organization) }}">View organization</a></td></tr>
        @empty
            <tr><td colspan="4">No organizations found.</td></tr>
        @endforelse
        </tbody>
    </table></div>
    @if ($organizations->hasPages())
        <nav aria-label="Organization pages">
            @if ($organizations->previousPageUrl()) <a href="{{ $organizations->previousPageUrl() }}">Previous</a> @endif
            <span>Page {{ $organizations->currentPage() }} of {{ $organizations->lastPage() }}</span>
            @if ($organizations->nextPageUrl()) <a href="{{ $organizations->nextPageUrl() }}">Next</a> @endif
        </nav>
    @endif
@endsection
