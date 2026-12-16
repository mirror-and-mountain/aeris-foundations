@extends('aeris::layouts.app')
@section('title', \MM\Aeris\Support\Copy::text($pool->exists ? 'pages.worker-pools.edit' : 'pages.worker-pools.create'))
@section('content')
    @include('aeris::workers.infrastructure-navigation', ['activeTab' => 'pools'])
    <h2>@copy($pool->exists ? 'pages.worker-pools.edit' : 'pages.worker-pools.create') @include('aeris::guides.trigger', ['guide' => 'workers.pools.overview', 'title' => \MM\Aeris\Support\Copy::text('pages.worker-pools.title')])</h2>
    <form method="POST" action="{{ $pool->exists ? route('infrastructure.pools.update', $pool) : route('infrastructure.pools.store') }}">
        @csrf
        @if ($pool->exists) @method('PUT') @endif
        <label for="pool-name">@copy('pages.worker-pools.name')</label>
        <input id="pool-name" name="name" value="{{ old('name', $pool->name) }}" maxlength="100" required>
        <label for="pool-mode">@copy('pages.worker-pools.mode')</label>
        @if ($pool->exists)
            <input id="pool-mode" value="{{ $pool->modeLabel() }}" readonly>
        @else
            <select id="pool-mode" name="mode">
                @foreach (\MM\Aeris\Workers\Models\WorkerPool::MODES as $mode)
                    <option value="{{ $mode }}" @selected(old('mode', $pool->mode) === $mode)>@copy('pages.worker-pools.modes.'.$mode)</option>
                @endforeach
            </select>
        @endif
        <p class="field-help">@copy('pages.worker-pools.mode-help')</p>
        <label for="pool-enabled">@copy('pages.worker-pools.enabled')</label>
        <select id="pool-enabled" name="enabled">
            <option value="1" @selected((string) old('enabled', $pool->enabled ? '1' : '0') === '1')>@copy('pages.settings.edit.label-enabled')</option>
            <option value="0" @selected((string) old('enabled', $pool->enabled ? '1' : '0') === '0')>@copy('pages.settings.edit.label-disabled')</option>
        </select>
        @foreach (['minimum_spare_workers', 'maximum_workers', 'spare_cpu_millis', 'spare_memory_mb', 'spare_disk_mb'] as $field)
            <label for="pool-{{ $field }}">@copy('pages.worker-pools.fields.'.$field)</label>
            <input type="number" id="pool-{{ $field }}" name="{{ $field }}" value="{{ old($field, $pool->$field) }}" min="{{ $field === 'maximum_workers' ? 1 : 0 }}" max="{{ in_array($field, ['minimum_spare_workers', 'maximum_workers'], true) ? 1000 : 1000000000 }}" required>
        @endforeach
        <p class="field-help">@copy('pages.worker-pools.threshold-help')</p>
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
@endsection
