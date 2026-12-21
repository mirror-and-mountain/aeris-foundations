@extends('aeris::layouts.app')
@section('title', \MM\Aeris\Support\Copy::text($pool->exists ? 'pages.worker-pools.edit' : 'pages.worker-pools.create'))
@section('content')
    @include('aeris::workers.infrastructure-navigation', ['activeTab' => 'pools'])
    <h2>@copy($pool->exists ? 'pages.worker-pools.edit' : 'pages.worker-pools.create') @include('aeris::guides.trigger', ['guide' => 'workers.pools.overview', 'title' => \MM\Aeris\Support\Copy::text('pages.worker-pools.title')])</h2>
    @if ($pool->exists)
        <p><a href="{{ route('infrastructure.runs.index', $pool) }}" wire:navigate>@copy('pages.infrastructure-runs.title')</a></p>
    @endif
    <form method="POST" action="{{ $pool->exists ? route('infrastructure.pools.update', $pool) : route('infrastructure.pools.store') }}"
        x-data="workerPoolForm(@js($providerSizes->map(fn ($size) => ['id' => $size->id, 'usage' => $size->usage])->values()), @js($pool->exists ? $pool->mode : old('mode', $pool->mode)), @js($pool->exists ? '' : old('provider_size_id', '')))"
        @unless ($pool->exists) x-init="changeProvider(providerId)" @endunless>
        @csrf
        @if ($pool->exists) @method('PUT') @endif
        <label for="pool-name">@copy('pages.worker-pools.name')</label>
        <input id="pool-name" name="name" value="{{ old('name', $pool->name) }}" maxlength="100" required>
        <label for="pool-provider-size">@copy('pages.provider-sizes.pool-label')</label>
        @if ($pool->exists)
            <input id="pool-provider-size" value="{{ $pool->providerSize ? $pool->providerSize->provider.' — '.$pool->providerSize->name : \MM\Aeris\Support\Copy::text('pages.provider-sizes.plan-none') }}" readonly>
        @else
            <select id="pool-provider-size" name="provider_size_id" x-model="providerId" x-on:change="changeProvider($event.target.value)">
                <option value="">@copy('pages.provider-sizes.plan-none')</option>
                @foreach ($providerSizes as $providerSize)
                    <option value="{{ $providerSize->id }}" @selected((string) old('provider_size_id') === (string) $providerSize->id)>{{ $providerSize->provider }} — {{ $providerSize->name }} (@copy('pages.worker-pools.modes.'.$providerSize->usage))</option>
                @endforeach
            </select>
            <p class="field-help">@copy('pages.provider-sizes.pool-unsized-help') <a href="{{ route('infrastructure.provider-sizes') }}">@copy('pages.provider-sizes.title')</a></p>
        @endif
        <p class="field-help">@copy('pages.provider-sizes.pool-help')</p>
        <label for="pool-mode">@copy('pages.worker-pools.mode')</label>
        @if ($pool->exists)
            <input id="pool-mode" value="{{ $pool->modeLabel() }}" readonly>
        @else
            <select id="pool-mode" name="mode" x-model="mode">
                @foreach (\MM\Aeris\Workers\Models\WorkerPool::MODES as $mode)
                    <option value="{{ $mode }}" @selected(old('mode', $pool->mode) === $mode)
                        :hidden="!allowsMode(@js($mode))" :disabled="!allowsMode(@js($mode))">@copy('pages.worker-pools.modes.'.$mode)</option>
                @endforeach
            </select>
        @endif
        <p class="field-help">@copy('pages.worker-pools.mode-help')</p>
        <label for="pool-enabled">@copy('pages.worker-pools.enabled')</label>
        <select id="pool-enabled" name="enabled">
            <option value="1" @selected((string) old('enabled', $pool->enabled ? '1' : '0') === '1')>@copy('pages.settings.edit.label-enabled')</option>
            <option value="0" @selected((string) old('enabled', $pool->enabled ? '1' : '0') === '0')>@copy('pages.settings.edit.label-disabled')</option>
        </select>
        @foreach (['minimum_spare_workers', 'maximum_workers'] as $field)
            <label for="pool-{{ $field }}">@copy('pages.worker-pools.fields.'.$field)</label>
            <input type="number" id="pool-{{ $field }}" name="{{ $field }}" value="{{ old($field, $pool->$field) }}" min="{{ $field === 'maximum_workers' ? 1 : 0 }}" max="1000" required>
        @endforeach
        <p class="field-help">@copy('pages.worker-pools.worker-threshold-help')</p>
        <div x-cloak x-show="mode === 'shared'">
            @foreach (['spare_cpu_millis', 'spare_memory_mb', 'spare_disk_mb'] as $field)
                <label for="pool-{{ $field }}">@copy('pages.worker-pools.fields.'.$field)</label>
                <input type="number" id="pool-{{ $field }}" name="{{ $field }}" value="{{ old($field, $pool->$field) }}" min="0" max="1000000000" required
                    @disabled(($pool->exists ? $pool->mode : old('mode', $pool->mode)) !== 'shared') :disabled="mode !== 'shared'">
            @endforeach
            <p class="field-help">@copy('pages.worker-pools.threshold-help')</p>
        </div>
        @foreach (['spare_cpu_millis', 'spare_memory_mb', 'spare_disk_mb'] as $field)
            <input type="hidden" name="{{ $field }}" value="0"
                @disabled(($pool->exists ? $pool->mode : old('mode', $pool->mode)) === 'shared') :disabled="mode === 'shared'">
        @endforeach
        <fieldset>
            <legend>@copy('pages.worker-pools.members')</legend>
            <p class="field-help">@copy('pages.worker-pools.members-help')</p>
            @forelse ($workers as $worker)
                <label class="checkbox-label"><input type="checkbox" name="workers[]" value="{{ $worker->id }}" @checked(in_array((string) $worker->id, array_map('strval', old('workers', session()->hasOldInput() ? [] : $selectedWorkers)), true))> {{ $worker->name }}</label>
            @empty
                <p>@copy('pages.worker-pools.no-workers')</p>
            @endforelse
        </fieldset>
        <div class="form-actions"><button type="submit">@copy('pages.worker-pools.save')</button>
            <a class="button-secondary" href="{{ route('infrastructure.pools.index') }}" wire:navigate>@copy('pages.worker-pools.cancel')</a>
        </div>
    </form>
    @if ($pool->exists)
        <details class="card">
            <summary>@copy('pages.worker-pools.delete')</summary>
            <p>@copy('pages.worker-pools.delete-help')</p>
            <form method="POST" action="{{ route('infrastructure.pools.destroy', $pool) }}">
                @csrf
                @method('DELETE')
                <label for="delete-pool-confirmation">@copy('pages.worker-pools.delete-confirm', ['name' => $pool->name])</label>
                <input id="delete-pool-confirmation" name="confirmation" required autocomplete="off">
                <label class="checkbox-label"><input type="checkbox" name="inspected" value="1" required> @copy('pages.worker-pools.delete-inspected')</label>
                <button type="submit" class="danger">@copy('pages.worker-pools.delete')</button>
            </form>
        </details>
    @endif
@endsection
