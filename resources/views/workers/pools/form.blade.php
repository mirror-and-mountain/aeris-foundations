@extends('aeris::layouts.app')
@section('title', \MM\Aeris\Support\Copy::text($pool->exists ? 'pages.worker-pools.edit' : 'pages.worker-pools.create'))
@section('content')
    @include('aeris::workers.infrastructure-navigation', ['activeTab' => 'pools'])
    <h2>@copy($pool->exists ? 'pages.worker-pools.edit' : 'pages.worker-pools.create') @include('aeris::guides.trigger', ['guide' => 'workers.pools.overview', 'title' => \MM\Aeris\Support\Copy::text('pages.worker-pools.title')])</h2>
    @if ($pool->exists)
        <p><a href="{{ route('infrastructure.runs.index', $pool) }}" wire:navigate>@copy('pages.infrastructure-runs.title')</a></p>
    @endif
    @php
        $sizeOptions = $providerSizes->map(fn ($size) => ['id' => $size->id, 'usage' => $size->usage, 'label' => $size->name])->values();
        $sizeLabel = fn ($size) => $size->provider.' — '.$size->name.' ('.\MM\Aeris\Support\Copy::text('pages.worker-pools.server-types.'.$size->usage).', '.$size->cpu_cores.' vCPU, '.$size->memory_gb.' GB, '.$size->storage_gb.' GB)';
    @endphp
    @if (! $pool->exists && ($providerSizes->isEmpty() || $locations->isEmpty()))
        <p class="notice">@copy('pages.worker-pools.prerequisites')
            <a href="{{ route('infrastructure.locations.index') }}" wire:navigate>@copy('pages.locations.title')</a> ·
            <a href="{{ route('infrastructure.provider-sizes') }}" wire:navigate>@copy('pages.provider-sizes.title')</a></p>
    @endif
    <form method="POST" action="{{ $pool->exists ? route('infrastructure.pools.update', $pool) : route('infrastructure.pools.store') }}"
        x-data="workerPoolForm({sizes: @js($sizeOptions), locations: @js($locations->map->only(['id', 'name'])->values()), profiles: @js($automaticProfiles), taken: @js($taken),
            sizeId: @js(old('provider_size_id', $pool->provider_size_id)), locationId: @js(old('location_id', $pool->location_id)), name: @js(old('name', $pool->name ?? ''))})"
        @unless ($pool->exists) x-init="select()" @endunless>
        @csrf
        @if ($pool->exists) @method('PUT') @endif
        <div>
            <label for="pool-provider-size">@copy('pages.worker-pools.machine-size')
                @if ($pool->exists)
                    <input id="pool-provider-size" value="{{ $sizeLabel($pool->providerSize) }}" readonly>
                @else
                    <select id="pool-provider-size" name="provider_size_id" x-model="sizeId" x-on:change="select()" required>
                        <option value="">@copy('pages.provisioning-profiles.choose')</option>
                        @foreach ($providerSizes as $providerSize)
                            <option value="{{ $providerSize->id }}">{{ $sizeLabel($providerSize) }}</option>
                        @endforeach
                    </select>
                @endif
            </label>
            <label for="pool-location">@copy('pages.worker-pools.location')
                @if ($pool->exists)
                    <input id="pool-location" value="{{ $pool->location?->name }}" readonly>
                @else
                    <select id="pool-location" name="location_id" x-model="locationId" x-on:change="select()" required>
                        <option value="">@copy('pages.provisioning-profiles.choose')</option>
                        @foreach ($locations as $location)
                            <option value="{{ $location->id }}" :disabled="locationTaken(@js((string) $location->id))">{{ $location->name }}</option>
                        @endforeach
                    </select>
                @endif
            </label>
            <label for="pool-name">@copy('pages.worker-pools.name')
                <input id="pool-name" name="name" x-model="name" x-on:input="nameEdited = true" value="{{ old('name', $pool->name) }}" maxlength="100" required>
            </label>
        </div>
        <p class="field-help">@copy('pages.worker-pools.fixed-help')</p>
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
                    @disabled($pool->exists && $pool->mode !== 'shared') :disabled="mode !== 'shared'">
            @endforeach
            <p class="field-help">@copy('pages.worker-pools.threshold-help')</p>
        </div>
        @foreach (['spare_cpu_millis', 'spare_memory_mb', 'spare_disk_mb'] as $field)
            <input type="hidden" name="{{ $field }}" value="0"
                @disabled($pool->exists && $pool->mode === 'shared') :disabled="mode === 'shared'">
        @endforeach
        <fieldset>
            <legend>@copy('pages.worker-pools.automatic-title')</legend>
            <p class="field-help">@copy('pages.worker-pools.automatic-help')</p>
            <p class="field-help" x-show="matchingProfiles.length === 0" x-cloak>@copy('pages.worker-pools.automatic-profile-required') <a href="{{ route('infrastructure.profiles') }}" wire:navigate>@copy('pages.provisioning-profiles.title')</a></p>
            <label for="pool-automatic-profile">@copy('pages.worker-pools.automatic-profile')</label>
            <select id="pool-automatic-profile" name="automatic_profile_id" x-init="$nextTick(() => $el.value = @js((string) old('automatic_profile_id', $pool->automatic_profile_id)))">
                <option value="">@copy('pages.settings.edit.label-disabled')</option>
                <template x-for="profile in matchingProfiles" :key="profile.id">
                    <option :value="profile.id" x-text="profile.name"></option>
                </template>
            </select>
            <label for="pool-automatic-addresses">@copy('pages.worker-pools.automatic-addresses')</label>
            <textarea id="pool-automatic-addresses" name="automatic_addresses" rows="4" maxlength="19000" placeholder="10.20.30.40-10.20.30.59/24">{{ old('automatic_addresses', implode("\n", $pool->automatic_addresses ?? [])) }}</textarea>
            <p class="field-help">@copy('pages.worker-pools.automatic-addresses-help')</p>
        </fieldset>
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
                <button type="submit" class="button-danger">@copy('pages.worker-pools.delete')</button>
            </form>
        </details>
    @endif
@endsection
