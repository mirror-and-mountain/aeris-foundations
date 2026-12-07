@extends('aeris::layouts.app')
@section('title', \MM\Aeris\Support\Copy::text('pages.organizations.directory.organizations'))
@section('content')
    <h1>@copy('pages.organizations.directory.organizations')</h1>
    <form method="get" class="card filter-bar">
        <div>
        <label for="organization-search">@copy('pages.organizations.directory.search-organizations')</label>
        <input id="organization-search" type="search" name="q" maxlength="100" value="{{ request('q') }}">
        </div><div>
        <label for="site-filter">@copy('pages.organizations.directory.filter-by-sites')</label>
        <select id="site-filter" name="sites">
            <option value="">@copy('pages.organizations.directory.all-organizations')</option>
            <option value="with" @selected(request('sites') === 'with')>@copy('pages.organizations.directory.with-sites')</option>
            <option value="without" @selected(request('sites') === 'without')>@copy('pages.organizations.directory.without-sites')</option>
        </select>
        </div>
        <button class="button" type="submit">@copy('pages.organizations.directory.filter-organizations')</button>
    </form>
    <div class="card table-scroll"><table>
        <thead><tr><th scope="col">@copy('pages.organizations.directory.organization')</th><th scope="col">@copy('pages.organizations.directory.slug')</th><th scope="col">@copy('pages.organizations.directory.sites')</th><th scope="col">@copy('pages.organizations.directory.actions')</th></tr></thead>
        <tbody>
        @forelse ($organizations as $organization)
            <tr><td><a href="{{ route('organizations.show', $organization) }}">{{ $organization->name }}</a></td><td>{{ $organization->slug }}</td><td>{{ $organization->sites_count }}</td>
                <td><a href="{{ route('organizations.show', $organization) }}">@copy('pages.organizations.directory.view-organization')</a></td></tr>
        @empty
            <tr><td colspan="4">@copy('pages.organizations.directory.no-organizations-found')</td></tr>
        @endforelse
        </tbody>
    </table></div>
    @if ($organizations->hasPages())
        <nav aria-label="@copy('pages.organizations.directory.organization-pages')">
            @if ($organizations->previousPageUrl()) <a href="{{ $organizations->previousPageUrl() }}">@copy('pages.organizations.directory.previous')</a> @endif
            <span>@copy('pages.organizations.directory.page') {{ $organizations->currentPage() }} @copy('pages.organizations.directory.of') {{ $organizations->lastPage() }}</span>
            @if ($organizations->nextPageUrl()) <a href="{{ $organizations->nextPageUrl() }}">@copy('pages.organizations.directory.next')</a> @endif
        </nav>
    @endif
@endsection
