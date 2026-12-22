@extends('aeris::layouts.app')
@section('title', \MM\Aeris\Support\Copy::text('pages.provisioning-profiles.title'))
@section('content')
    @include('aeris::workers.infrastructure-navigation', ['activeTab' => 'profiles'])
    <h2>@copy('pages.provisioning-profiles.title') @include('aeris::guides.trigger', ['guide' => 'workers.profiles.overview', 'title' => \MM\Aeris\Support\Copy::text('pages.provisioning-profiles.guide')])</h2>
    @php
        $inputProfiles = old('profiles', $profiles->toArray());
        $inputProfiles = is_array($inputProfiles) ? array_values(array_filter($inputProfiles, fn ($profile) => is_array($profile) || is_object($profile))) : [];
    @endphp
    @if ($sizes->isEmpty())
        <p class="notice">@copy('pages.provisioning-profiles.no-sizes') <a href="{{ route('infrastructure.provider-sizes') }}" wire:navigate>@copy('pages.provider-sizes.title')</a></p>
    @endif
    @if ($connectors->isEmpty())
        <p class="notice">@copy('pages.provisioning-profiles.no-connectors') <a href="{{ route('settings.integrations.github') }}">@copy('pages.provisioning-profiles.connector-manage')</a></p>
    @endif
    <form class="card" method="post" action="{{ route('infrastructure.profiles.update') }}"
        x-data="provisioningProfiles(@js($inputProfiles), @js($sizes->map(fn ($size) => ['id' => $size->id, 'cpu_cores' => (int) $size->cpu_cores, 'memory_gb' => (int) $size->memory_gb, 'storage_gb' => (int) $size->storage_gb])->values()))">
        @csrf
        @method('PUT')
        <input type="hidden" name="catalog_ready" value="" :value="1">
        <input type="hidden" name="version" value="{{ old('version', $catalog->version) }}">
        <p x-show="profiles.length === 0" @if ($inputProfiles !== []) x-cloak @endif>@copy('pages.provisioning-profiles.empty')</p>
        <template x-for="(profile, index) in profiles" :key="index">
            <section class="form-section border-t border-line pt-5 first-of-type:mt-0 first-of-type:border-t-0 first-of-type:pt-0">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h3 x-text="profile.name || @js(\MM\Aeris\Support\Copy::text('pages.provisioning-profiles.add'))"></h3>
                    <button type="button" class="button button-secondary" x-on:click="profiles.splice(index, 1)">@copy('pages.provisioning-profiles.remove')</button>
                </div>
                <input type="hidden" :name="'profiles[' + index + '][id]'" x-model="profile.id">
                <div class="form-grid">
                    <label class="form-grid-full">@copy('pages.provisioning-profiles.name')<input :name="'profiles[' + index + '][name]'" x-model="profile.name" maxlength="100" required></label>
                    <label class="form-grid-full">@copy('pages.provisioning-profiles.provider')
                        <select :name="'profiles[' + index + '][provider_size_id]'" x-model="profile.provider_size_id" x-on:change="changeSize(profile)" required>
                            <option value="">@copy('pages.provisioning-profiles.choose')</option>
                            @foreach ($sizes as $size)
                                <option value="{{ $size->id }}">{{ $size->provider }} — {{ $size->name }} ({{ \MM\Aeris\Support\Copy::text('pages.worker-pools.modes.'.$size->usage) }}{{ filled($size->package_id) ? '' : ', '.\MM\Aeris\Support\Copy::text('pages.provisioning-profiles.no-package') }})</option>
                            @endforeach
                        </select>
                        <span class="field-help">@copy('pages.provisioning-profiles.provider-help')</span>
                    </label>
                    <label class="form-grid-full">@copy('pages.provisioning-profiles.connector')
                        <select :name="'profiles[' + index + '][provisioning_connector_id]'" x-model="profile.provisioning_connector_id" required>
                            <option value="">@copy('pages.provisioning-profiles.choose')</option>
                            @foreach ($connectors as $connector)
                                <option value="{{ $connector->id }}">{{ $connector->location_name }} — {{ $connector->name }} ({{ $connector->environment }})</option>
                            @endforeach
                        </select>
                        <span class="field-help">@copy('pages.provisioning-profiles.connector-help') <a href="{{ route('settings.integrations.github') }}">@copy('pages.provisioning-profiles.connector-manage')</a></span>
                    </label>
                    @foreach (['system_disk_gb' => ['disk', 10, 1000000], 'api_port' => ['port', 1024, 65535], 'site_cpu_millis' => ['cpu', 1, 1000000000], 'site_memory_mb' => ['memory', 1, 1000000000], 'site_disk_mb' => ['site-disk', 1, 1000000000]] as $field => [$label, $min, $max])
                        <label>@copy('pages.provisioning-profiles.'.$label)<input type="number" :name="'profiles[' + index + '][{{ $field }}]'" x-model="profile.{{ $field }}" min="{{ $min }}" max="{{ $max }}" required></label>
                    @endforeach
                </div>
                <h4>@copy('pages.provisioning-profiles.releases')</h4>
                <p class="field-help">@copy('pages.provisioning-profiles.releases-help')</p>
                <div class="form-grid">
                    @foreach (['worker_version' => 'worker-version', 'runtime_version' => 'runtime-version', 'runtime_reference' => 'runtime-reference'] as $field => $label)
                        <label>@copy('pages.provisioning-profiles.'.$label)<input :name="'profiles[' + index + '][{{ $field }}]'" x-model="profile.{{ $field }}" maxlength="{{ $field === 'runtime_reference' ? 160 : 100 }}" autocomplete="off"></label>
                    @endforeach
                </div>
            </section>
        </template>
        <div class="form-actions">
            <button type="button" class="button button-secondary" x-on:click="add()" @disabled($sizes->isEmpty() || $connectors->isEmpty())>@copy('pages.provisioning-profiles.add')</button>
            <button type="submit">@copy('pages.provisioning-profiles.save')</button>
        </div>
    </form>
@endsection
