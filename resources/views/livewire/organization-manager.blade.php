<div>
    <h1>Organizations</h1>
    <p class="muted">Create organization records for your portal.</p>

    @if (session('organization_created'))
        <p class="notice" role="status">{{ session('organization_created') }}</p>
    @endif

    <details class="card" @if ($errors->any()) open @endif>
    <summary>Create an organization</summary>
    <form wire:submit="create">
        <label for="organization-name">Name</label>
        <input id="organization-name" wire:model="name" maxlength="255" required>
        @error('name') <p class="error" role="alert">{{ $message }}</p> @enderror

        <label for="organization-slug">Slug</label>
        <input id="organization-slug" wire:model="slug" maxlength="63" pattern="[a-z0-9]+(-[a-z0-9]+)*" required>
        <small>Lowercase letters and numbers, separated by single hyphens.</small>
        @error('slug') <p class="error" role="alert">{{ $message }}</p> @enderror

        @include('aeris::forms.fields', ['form' => 'organization', 'operation' => 'create', 'record' => null, 'livewire' => true])
        <button class="button" type="submit" wire:loading.attr="disabled">Create organization</button>
    </form>
    </details>

    <h2>Existing organizations</h2>
    <div class="card directory-filters">
        <div>
        <label for="organization-search">Search organizations</label>
        <input id="organization-search" type="search" wire:model.live.debounce.300ms="search" maxlength="100">
        </div><div>
        <label for="organization-site-filter">Filter by sites</label>
        <select id="organization-site-filter" wire:model.live="siteFilter">
            <option value="">All organizations</option>
            <option value="with">With sites</option>
            <option value="without">Without sites</option>
        </select>
        </div>
    </div>
    <div class="card table-scroll">
    <table>
        <thead><tr><th scope="col">Organization</th><th scope="col">Slug</th><th scope="col">Sites</th><th scope="col">Actions</th></tr></thead>
        <tbody>
    @forelse ($organizations as $organization)
        <tr wire:key="organization-{{ $organization->id }}">
            <td>{{ $organization->name }}</td><td>{{ $organization->slug }}</td><td>{{ $organization->sites_count }}</td>
            <td><a href="{{ route('organizations.show', $organization) }}">Manage organization</a></td>
        </tr>
    @empty
        <tr><td colspan="4">No organizations found.</td></tr>
    @endforelse
        </tbody>
    </table>
    </div>
    @if ($organizations->hasPages())
        <nav aria-label="Organization pages">
            @if ($organizations->onFirstPage() === false) <button type="button" wire:click="previousPage">Previous</button> @endif
            <span>Page {{ $organizations->currentPage() }} of {{ $organizations->lastPage() }}</span>
            @if ($organizations->hasMorePages()) <button type="button" wire:click="nextPage">Next</button> @endif
        </nav>
    @endif
</div>
