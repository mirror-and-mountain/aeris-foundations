<div>
    <label for="backup-search-{{ $tableId }}">Search backups</label>
    <input id="backup-search-{{ $tableId }}" type="search" name="q" maxlength="100" placeholder="Site, environment or organization" @if ($localFilters) x-model.debounce.200ms="search" @else value="{{ request('q') }}" @endif>
</div>
<div>
    <label for="backup-environment-{{ $tableId }}">Environment</label>
    <select id="backup-environment-{{ $tableId }}" name="environment" @if ($localFilters) x-model="environment" @endif>
        <option value="">All environments</option>
        @foreach (['development', 'staging', 'production'] as $name)
            <option value="{{ $name }}" @selected(! $localFilters && request('environment') === $name)>{{ ucfirst($name) }}</option>
        @endforeach
    </select>
</div>
<div>
    <label for="backup-state-{{ $tableId }}">Status</label>
    <select id="backup-state-{{ $tableId }}" name="state" @if ($localFilters) x-model="state" @endif>
        <option value="">All statuses</option>
        @foreach (['queued' => 'Waiting', 'running' => 'Creating', 'transferring' => 'Saving', 'ready' => 'Complete', 'failed' => 'Failed', 'unknown' => 'Needs attention'] as $value => $label)
            <option value="{{ $value }}" @selected(! $localFilters && request('state') === $value)>{{ $label }}</option>
        @endforeach
    </select>
</div>
@if ($localFilters)
    <button type="button" class="button-secondary" x-on:click="search = ''; environment = ''; state = ''">Clear filters</button>
@endif
