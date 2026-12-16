<div>
    <h1>@copy('pages.organizations.manager.organizations') @include('aeris::guides.trigger', ['guide' => 'livewire.organization-manager.organizations', 'title' => \MM\Aeris\Support\Copy::text('pages.organizations.manager.organizations')])</h1>


    @if (session('organization_created'))
        <p class="notice" role="status">{{ session('organization_created') }}</p>
    @endif

    <p><a class="button" href="{{ route('organizations.create') }}">@copy('pages.organizations.manager.create-an-organization')</a></p>

    <h2>@copy('pages.organizations.manager.existing-organizations')</h2>
    <div class="card filter-bar">
        <div>
        <label for="organization-search">@copy('pages.organizations.manager.search-organizations')</label>
        <input id="organization-search" type="search" wire:model.live.debounce.300ms="search" maxlength="100">
        </div><div>
        <label for="organization-site-filter">@copy('pages.organizations.manager.filter-by-sites')</label>
        <select id="organization-site-filter" wire:model.live="siteFilter">
            <option value="">@copy('pages.organizations.manager.all-organizations')</option>
            <option value="with">@copy('pages.organizations.manager.with-sites')</option>
            <option value="without">@copy('pages.organizations.manager.without-sites')</option>
        </select>
        </div>
    </div>
    <div class="card table-scroll">
    <table>
        <thead><tr><th scope="col">@copy('pages.organizations.manager.organization')</th><th scope="col">@copy('pages.organizations.manager.slug')</th><th scope="col">@copy('pages.organizations.manager.sites')</th><th scope="col">@copy('pages.organizations.manager.actions')</th></tr></thead>
        <tbody>
    @forelse ($organizations as $organization)
        <tr wire:key="organization-{{ $organization->id }}">
            <td><a href="{{ route('organizations.show', $organization) }}">{{ $organization->name }}</a></td><td>{{ $organization->slug }}</td><td>{{ $organization->sites_count }}</td>
            <td><a href="{{ route('organizations.show', $organization) }}" aria-label="{{ \MM\Aeris\Support\Copy::text('pages.organizations.manager.manage-organization-label', ['organization' => $organization->name]) }}">@copy('pages.organizations.manager.manage-organization')</a></td>
        </tr>
    @empty
        <tr><td colspan="4">@copy('pages.organizations.manager.no-organizations-found')</td></tr>
    @endforelse
        </tbody>
    </table>
    </div>
    @if ($organizations->hasPages())
        <nav aria-label="@copy('pages.organizations.manager.organization-pages')">
            @if ($organizations->onFirstPage() === false) <button type="button" wire:click="previousPage">@copy('pages.organizations.manager.previous')</button> @endif
            <span>@copy('pages.organizations.manager.page') {{ $organizations->currentPage() }} @copy('pages.organizations.manager.of') {{ $organizations->lastPage() }}</span>
            @if ($organizations->hasMorePages()) <button type="button" wire:click="nextPage">@copy('pages.organizations.manager.next')</button> @endif
        </nav>
    @endif
</div>
