@php
    $sizingPools = $workerPools->map(fn ($pool) => $pool->only(['id', 'name', 'enabled', 'provider_size_id', 'location_id']))->values();
    $selectedApplications = old('applications', $plan->exists ? $plan->allowedApplications() : (count($applications) === 1 ? array_keys($applications) : []));
    $selectedLocations = array_map('strval', old('location_ids', $plan->exists ? $plan->locations->pluck('id')->all() : ($locations->count() === 1 ? [$locations->first()->id] : [])));
    $sizingServiceLabels = collect(['app', 'database', 'setup', 'ssh', 'editor', 'test_db'])
        ->mapWithKeys(fn ($service) => [$service => \MM\Aeris\Support\Copy::text('forms.sites.resource-plan.services.'.$service)]);
@endphp
<div x-data="hostingPlanSizing(@js($sizes), @js($providerSizes), @js($sizingPools), @js(old('environments', $plan->environments ?? [])), @js(old('provider_size_id', $plan->provider_size_id)))">
@if ($providerSizes->isEmpty() || $locations->isEmpty())
    <p class="notice configuration-notice mt-5">@copy('pages.worker-pools.prerequisites')
        <a href="{{ route('infrastructure.locations.index') }}" wire:navigate>@copy('pages.locations.title')</a> ·
        <a href="{{ route('infrastructure.provider-sizes') }}" wire:navigate>@copy('pages.provider-sizes.title')</a></p>
@endif
<label for="provider-size">@copy('pages.provider-sizes.plan-label')</label>
<select id="provider-size" name="provider_size_id" x-model="providerId" required>
    <option value="" disabled @selected(blank(old('provider_size_id', $plan->provider_size_id)))>@copy('pages.provider-sizes.plan-none')</option>
    @foreach ($providerSizes as $providerSize)
        <option value="{{ $providerSize->id }}" @selected((string) old('provider_size_id', $plan->provider_size_id) === (string) $providerSize->id)>{{ $providerSize->name }} — @copy('pages.worker-pools.server-types.'.$providerSize->usage) ({{ $providerSize->cpu_cores }} vCPU, {{ $providerSize->memory_gb }} GB, {{ $providerSize->storage_gb }} GB)</option>
    @endforeach
</select>
<fieldset>
    <legend>@copy('pages.services.web-hosting-plan.applications')</legend>
    <p class="field-help">@copy('pages.services.web-hosting-plan.applications-help')</p>
    @foreach ($applications as $application)
        <div class="flex flex-wrap items-center gap-2">
            <label class="checkbox-label"><input type="checkbox" name="applications[]" value="{{ $application->id() }}" @checked(in_array($application->id(), $selectedApplications, true))> {{ $application->label() }}</label>
            @unless (in_array($application->id(), $offeredApplications, true))
                <span class="tag">@copy('pages.services.web-hosting-plan.application-not-offered')</span>
            @endunless
        </div>
    @endforeach
</fieldset>
<fieldset>
    <legend>@copy('pages.services.web-hosting-plan.analytics')</legend>
    <input type="hidden" name="includes_analytics" value="0">
    <label class="checkbox-label"><input type="checkbox" name="includes_analytics" value="1" @checked((bool) old('includes_analytics', $plan->includes_analytics))> @copy('pages.services.web-hosting-plan.analytics-label')</label>
    <p class="field-help">@copy('pages.services.web-hosting-plan.analytics-help')</p>
</fieldset>
<fieldset>
    <legend>@copy('pages.services.web-hosting-plan.locations')</legend>
    @foreach ($locations as $location)
        <div class="flex flex-wrap items-center gap-2">
            <label class="checkbox-label"><input type="checkbox" name="location_ids[]" value="{{ $location->id }}" @checked(in_array((string) $location->id, $selectedLocations, true))> {{ $location->name }}</label>
            <template x-if="providerId && poolIn(@js($location->id))">
                <a class="tag" :href="@js(url('/infrastructure/pools')) + '/' + poolIn(@js($location->id)).id + '/edit'" x-text="poolIn(@js($location->id)).name + (poolIn(@js($location->id)).enabled ? '' : ' — ' + @js(\MM\Aeris\Support\Copy::text('pages.settings.edit.label-disabled')))"></a>
            </template>
            <template x-if="providerId && !poolIn(@js($location->id))">
                <a class="tag" :href="@js(route('infrastructure.pools.create')) + '?provider_size_id=' + providerId + '&location_id=' + @js($location->id)">@copy('pages.services.web-hosting-plan.no-pool')</a>
            </template>
        </div>
    @endforeach
</fieldset>
@foreach ($environments as $environment)
    @php($selectedSize = old('environments.'.$environment, $plan->environments[$environment] ?? ''))
    <div x-data="{ domainEnabled: @js((string) old('domain_enabled.'.$environment, in_array($environment, $plan->included_domains ?? [], true) ? '1' : '0')) }">
    <label for="size-{{ $environment }}">@copy('pages.services.web-hosting-plan.size', ['environment' => ucfirst($environment)])</label>
    <select id="size-{{ $environment }}" name="environments[{{ $environment }}]" x-model="selections.{{ $environment }}" x-on:change="if (!selections.{{ $environment }}) domainEnabled = '0'" @if ($environment === 'production') required @endif>
        @if ($environment === 'production')
            <option value="" disabled @selected(blank($selectedSize))>@copy('pages.services.web-hosting-plan.choose-size')</option>
        @else
        <option value="">@copy('pages.services.web-hosting-plan.not-included')</option>
        @endif
        @foreach ($sizes[$environment] as $size)
            <option value="{{ $size['id'] }}" @selected($selectedSize === $size['id'])>@copy('pages.services.web-hosting-plan.size-option', ['name' => $size['name'], 'cpu' => $size['cpu_millis'], 'memory' => $size['memory_mb'], 'disk' => $size['disk_mb']])</option>
        @endforeach
    </select>
    <div x-cloak x-show="selections.{{ $environment }}">
        <label for="domain-enabled-{{ $environment }}">@copy('pages.customer-portals.plan-domain-included', ['environment' => $environment])</label>
        <select id="domain-enabled-{{ $environment }}" name="domain_enabled[{{ $environment }}]" x-model="domainEnabled" :disabled="!selections.{{ $environment }}">
            <option value="0">@copy('pages.services.web-hosting-plan.no')</option>
            <option value="1">@copy('pages.services.web-hosting-plan.yes')</option>
        </select>
    </div>
    </div>
@endforeach
<section class="form-section" aria-live="polite">
    <h3>@copy('pages.provider-sizes.mapping-title')</h3>
    <div class="rounded-card border border-line bg-surface-muted p-5">
    <p>@copy('pages.provider-sizes.mapping-intro')</p>
    <template x-if="provider">
        <p><strong>@copy('pages.provider-sizes.mapping-machine'):</strong>
            <span x-text="provider.provider + ' — ' + provider.name"></span> ·
            <span x-text="provider.cpu_cores"></span> @copy('pages.provider-sizes.mapping-cores') ·
            <span x-text="provider.memory_gb"></span> GB @copy('pages.provider-sizes.mapping-memory') ·
            <span x-text="provider.storage_gb"></span> GB @copy('pages.provider-sizes.mapping-storage')
        </p>
    </template>
    <template x-if="usable">
        <p><strong>@copy('pages.provider-sizes.mapping-usable'):</strong>
            <span x-text="usable.cpu_millis"></span> mCPU ·
            <span x-text="usable.memory_mb"></span> MiB @copy('pages.provider-sizes.mapping-memory')
        </p>
    </template>
    <template x-if="provider && (provider.max_development_environments || provider.max_staging_environments || provider.max_production_environments)">
        <p><strong>@copy('pages.provider-sizes.type-limits'):</strong>
            @foreach (['development', 'staging', 'production'] as $environment)
                {{ \MM\Aeris\Support\Copy::text('forms.sites.organization-creation.environments.'.$environment) }}:
                <span x-text="provider.max_{{ $environment }}_environments || @js(\MM\Aeris\Support\Copy::text('pages.provider-sizes.type-unlimited'))"></span>@if (! $loop->last) · @endif
            @endforeach
        </p>
    </template>
    <p x-show="!provider">@copy('pages.provider-sizes.mapping-no-machine')</p>
    <template x-if="totals">
        <p><strong>@copy('pages.provider-sizes.mapping-plan'):</strong>
            <span x-text="totals.environments"></span> @copy('pages.provider-sizes.mapping-environments') ·
            <span x-text="totals.cpu_millis"></span> mCPU ·
            <span x-text="totals.memory_mb"></span> MiB @copy('pages.provider-sizes.mapping-memory') ·
            <span x-text="totals.disk_mb"></span> MiB @copy('pages.provider-sizes.mapping-disk-quota')
        </p>
    </template>
    <p x-show="!totals">@copy('pages.provider-sizes.mapping-unknown')</p>
    <p x-show="exceedsMachine">@copy('pages.provider-sizes.mapping-too-large')</p>
    <p class="field-help">@copy('pages.provider-sizes.mapping-caveat')</p>
    <details>
        <summary>@copy('pages.provider-sizes.mapping-services')</summary>
        <p>@copy('pages.provider-sizes.mapping-services-help')</p>
        <template x-for="entry in selectedSizes ?? []" :key="entry.environment">
            <section>
                <h4 x-text="entry.environment + ' — ' + entry.size.name"></h4>
                <table class="data-table">
                    <thead><tr><th>@copy('pages.provider-sizes.mapping-service')</th><th>@copy('pages.infrastructure.cpu')</th><th>@copy('pages.infrastructure.memory')</th></tr></thead>
                    <tbody>
                        <template x-for="row in serviceRows(entry.size)" :key="row.service">
                            <tr><th scope="row" x-text="@js($sizingServiceLabels)[row.service]"></th><td x-text="row.cpu_millis"></td><td x-text="row.memory_mb"></td></tr>
                        </template>
                    </tbody>
                </table>
                <p class="field-help" x-show="applicationRuntime(entry.size)">
                    <strong>@copy('forms.sites.resource-plan.application-runtime'):</strong>
                    <span x-text="applicationRuntime(entry.size)?.cpu_millis"></span> mCPU ·
                    <span x-text="applicationRuntime(entry.size)?.memory_mb"></span> MiB
                </p>
            </section>
        </template>
        <p class="field-help">@copy('forms.sites.resource-plan.application-runtime-help')</p>
        <p class="field-help">@copy('pages.provider-sizes.mapping-development-help')</p>
    </details>
    </div>
</section>
</div>
