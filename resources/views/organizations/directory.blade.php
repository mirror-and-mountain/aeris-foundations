@extends('aeris::sites.layout')
@section('title', \MM\Aeris\Support\Copy::text('organizations.directory.organizations'))
@section('content')
    <h1>@copy('organizations.directory.organizations')</h1>
    <form method="get" class="card directory-filters">
        <div>
        <label for="organization-search">@copy('organizations.directory.search-organizations')</label>
        <input id="organization-search" type="search" name="q" maxlength="100" value="{{ request('q') }}">
        </div><div>
        <label for="site-filter">@copy('organizations.directory.filter-by-sites')</label>
        <select id="site-filter" name="sites">
            <option value="">@copy('organizations.directory.all-organizations')</option>
            <option value="with" @selected(request('sites') === 'with')>@copy('organizations.directory.with-sites')</option>
            <option value="without" @selected(request('sites') === 'without')>@copy('organizations.directory.without-sites')</option>
        </select>
        </div>
        <button class="button" type="submit">@copy('organizations.directory.filter-organizations')</button>
    </form>
    <div class="card table-scroll"><table>
        <thead><tr><th scope="col">@copy('organizations.directory.organization')</th><th scope="col">@copy('organizations.directory.slug')</th><th scope="col">@copy('organizations.directory.sites')</th><th scope="col">@copy('organizations.directory.actions')</th></tr></thead>
        <tbody>
        @forelse ($organizations as $organization)
            <tr><td><a href="{{ route('organizations.show', $organization) }}">{{ $organization->name }}</a></td><td>{{ $organization->slug }}</td><td>{{ $organization->sites_count }}</td>
                <td><a href="{{ route('organizations.show', $organization) }}">@copy('organizations.directory.view-organization')</a></td></tr>
        @empty
            <tr><td colspan="4">@copy('organizations.directory.no-organizations-found')</td></tr>
        @endforelse
        </tbody>
    </table></div>
    @if ($organizations->hasPages())
        <nav aria-label="@copy('organizations.directory.organization-pages')">
            @if ($organizations->previousPageUrl()) <a href="{{ $organizations->previousPageUrl() }}">@copy('organizations.directory.previous')</a> @endif
            <span>@copy('organizations.directory.page') {{ $organizations->currentPage() }} @copy('organizations.directory.of') {{ $organizations->lastPage() }}</span>
            @if ($organizations->nextPageUrl()) <a href="{{ $organizations->nextPageUrl() }}">@copy('organizations.directory.next')</a> @endif
        </nav>
    @endif
@endsection
