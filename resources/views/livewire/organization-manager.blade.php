<div>
    <h1>@copy('livewire.organization-manager.organizations') @include('aeris::guides.trigger', ['guide' => 'livewire.organization-manager.organizations', 'title' => \MM\Aeris\Support\Copy::text('livewire.organization-manager.organizations')])</h1>


    @if (session('organization_created'))
        <p class="notice" role="status">{{ session('organization_created') }}</p>
    @endif

    <p><a class="button" href="{{ route('organizations.create') }}">@copy('livewire.organization-manager.create-an-organization')</a></p>

    <h2>@copy('livewire.organization-manager.existing-organizations')</h2>
    <div class="card directory-filters">
        <div>
        <label for="organization-search">@copy('livewire.organization-manager.search-organizations')</label>
        <input id="organization-search" type="search" wire:model.live.debounce.300ms="search" maxlength="100">
        </div><div>
        <label for="organization-site-filter">@copy('livewire.organization-manager.filter-by-sites')</label>
        <select id="organization-site-filter" wire:model.live="siteFilter">
            <option value="">@copy('livewire.organization-manager.all-organizations')</option>
            <option value="with">@copy('livewire.organization-manager.with-sites')</option>
            <option value="without">@copy('livewire.organization-manager.without-sites')</option>
        </select>
        </div>
    </div>
    <div class="card table-scroll">
    <table>
        <thead><tr><th scope="col">@copy('livewire.organization-manager.organization')</th><th scope="col">@copy('livewire.organization-manager.slug')</th><th scope="col">@copy('livewire.organization-manager.sites')</th><th scope="col">@copy('livewire.organization-manager.actions')</th></tr></thead>
        <tbody>
    @forelse ($organizations as $organization)
        <tr wire:key="organization-{{ $organization->id }}">
            <td><a href="{{ route('organizations.show', $organization) }}">{{ $organization->name }}</a></td><td>{{ $organization->slug }}</td><td>{{ $organization->sites_count }}</td>
            <td><a href="{{ route('organizations.show', $organization) }}">@copy('livewire.organization-manager.manage-organization')</a></td>
        </tr>
    @empty
        <tr><td colspan="4">@copy('livewire.organization-manager.no-organizations-found')</td></tr>
    @endforelse
        </tbody>
    </table>
    </div>
    @if ($organizations->hasPages())
        <nav aria-label="@copy('livewire.organization-manager.organization-pages')">
            @if ($organizations->onFirstPage() === false) <button type="button" wire:click="previousPage">@copy('livewire.organization-manager.previous')</button> @endif
            <span>@copy('livewire.organization-manager.page') {{ $organizations->currentPage() }} @copy('livewire.organization-manager.of') {{ $organizations->lastPage() }}</span>
            @if ($organizations->hasMorePages()) <button type="button" wire:click="nextPage">@copy('livewire.organization-manager.next')</button> @endif
        </nav>
    @endif
</div>
