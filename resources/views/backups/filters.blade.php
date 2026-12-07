<div>
    <label for="backup-search-{{ $tableId }}">@copy('pages.backups.filters.label-search-backups')</label>
    <input id="backup-search-{{ $tableId }}" type="search" name="q" maxlength="100" placeholder="{{ \MM\Aeris\Support\Copy::text('pages.backups.filters.placeholder-site-environment-or-organization') }}" @if ($localFilters) x-model.debounce.200ms="search" @else value="{{ request('q') }}" @endif>
</div>
<div>
    <label for="backup-environment-{{ $tableId }}">@copy('pages.backups.filters.label-environment')</label>
    <select id="backup-environment-{{ $tableId }}" name="environment" @if ($localFilters) x-model="environment" @endif>
        <option value="">@copy('pages.backups.filters.option-all-environments')</option>
        @foreach (['development', 'staging', 'production'] as $name)
            <option value="{{ $name }}" @selected(! $localFilters && request('environment') === $name)>{{ \MM\Aeris\Support\Copy::text('pages.backups.filters.environments.'.$name) }}</option>
        @endforeach
    </select>
</div>
<div>
    <label for="backup-state-{{ $tableId }}">@copy('pages.backups.filters.label-status')</label>
    <select id="backup-state-{{ $tableId }}" name="state" @if ($localFilters) x-model="state" @endif>
        <option value="">@copy('pages.backups.filters.option-all-statuses')</option>
        @foreach (['queued', 'running', 'transferring', 'ready', 'failed', 'unknown'] as $value)
            <option value="{{ $value }}" @selected(! $localFilters && request('state') === $value)>{{ \MM\Aeris\Support\Copy::text('pages.backups.filters.states.'.$value) }}</option>
        @endforeach
    </select>
</div>
@if ($localFilters)
    <button type="button" class="button-secondary" x-on:click="search = ''; environment = ''; state = ''">@copy('pages.backups.filters.button-clear-filters')</button>
@endif
