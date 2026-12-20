@php
    $sizingPools = $workerPools->map(fn ($pool) => $pool->only(['id', 'name', 'mode', 'provider_size_id']));
    if ($plan->worker_pool_id !== null && ! $workerPools->contains('id', $plan->worker_pool_id) && $plan->workerPool !== null) {
        $sizingPools->push($plan->workerPool->only(['id', 'name', 'mode', 'provider_size_id']));
    }
    $sizingServiceLabels = collect(['wordpress', 'database', 'setup', 'ssh', 'dev_tools', 'editor', 'test_db'])
        ->mapWithKeys(fn ($service) => [$service => \MM\Aeris\Support\Copy::text('forms.sites.resource-plan.services.'.$service)]);
@endphp
<div x-data="hostingPlanSizing(@js($sizes), @js($providerSizes), @js($sizingPools), @js(old('environments', $plan->environments ?? [])), @js(old('provider_size_id', $plan->provider_size_id)), @js(old('worker_pool_id', $plan->worker_pool_id)))">
<p>@copy('pages.services.wordpress-hosting-plan.intro')</p>
<label for="provider-size">@copy('pages.provider-sizes.plan-label')</label>
<select id="provider-size" name="provider_size_id" aria-describedby="provider-size-help" x-model="providerId" x-on:change="changeProvider($event.target.value, @js($workerPoolsEnabled))">
    <option value="">@copy('pages.provider-sizes.plan-none')</option>
    @foreach ($providerSizes as $providerSize)
        <option value="{{ $providerSize->id }}" @selected((string) old('provider_size_id', $plan->provider_size_id) === (string) $providerSize->id)>{{ $providerSize->provider }} — {{ $providerSize->name }}</option>
    @endforeach
</select>
<p id="provider-size-help" class="field-help">@copy('pages.provider-sizes.plan-help')</p>
@if ($workerPoolsEnabled)
    <label for="plan-worker-pool">@copy('pages.worker-pools.plan-label')</label>
    <select id="plan-worker-pool" name="worker_pool_id" x-model="poolId">
        <option value="">@copy('pages.worker-pools.unpooled')</option>
        @foreach ($workerPools as $workerPool)
            <option value="{{ $workerPool->id }}" @selected((string) old('worker_pool_id', $plan->worker_pool_id) === (string) $workerPool->id)
                :hidden="!poolMatches(@js($workerPool->id)) && poolId !== @js((string) $workerPool->id)"
                :disabled="!poolMatches(@js($workerPool->id)) && poolId !== @js((string) $workerPool->id)">{{ $workerPool->name }} — {{ $workerPool->modeLabel() }}</option>
        @endforeach
        @if ($plan->worker_pool_id !== null && !$workerPools->contains('id', $plan->worker_pool_id))
            <option value="{{ $plan->worker_pool_id }}" @selected((string) old('worker_pool_id', $plan->worker_pool_id) === (string) $plan->worker_pool_id)
                :hidden="poolId !== @js((string) $plan->worker_pool_id)" :disabled="poolId !== @js((string) $plan->worker_pool_id)">{{ $plan->workerPool->name }} — @copy('pages.settings.edit.label-disabled')</option>
        @endif
    </select>
    <p class="field-help">@copy('pages.worker-pools.plan-help')</p>
@elseif ($plan->worker_pool_id !== null)
    <p class="notice">@copy('pages.worker-pools.plan-paused')</p>
@endif
@foreach ($environments as $environment)
    <div x-data="{ domainEnabled: @js((string) old('domain_enabled.'.$environment, in_array($environment, $plan->included_domains ?? [], true) ? '1' : '0')) }">
    <label for="size-{{ $environment }}">@copy('pages.services.wordpress-hosting-plan.size', ['environment' => ucfirst($environment)])</label>
    <select id="size-{{ $environment }}" name="environments[{{ $environment }}]" x-model="selections.{{ $environment }}" x-on:change="if (!selections.{{ $environment }}) domainEnabled = '0'">
        <option value="">@copy('pages.services.wordpress-hosting-plan.not-included')</option>
        @foreach ($sizes[$environment] as $size)
            <option value="{{ $size['id'] }}" @selected(old('environments.'.$environment, $plan->environments[$environment] ?? '') === $size['id'])>@copy('pages.services.wordpress-hosting-plan.size-option', ['name' => $size['name'], 'cpu' => $size['cpu_millis'], 'memory' => $size['memory_mb'], 'disk' => $size['disk_mb']])</option>
        @endforeach
    </select>
    <div x-cloak x-show="selections.{{ $environment }}">
        <label for="domain-enabled-{{ $environment }}">@copy('pages.customer-portals.plan-domain-included', ['environment' => $environment])</label>
        <select id="domain-enabled-{{ $environment }}" name="domain_enabled[{{ $environment }}]" x-model="domainEnabled" :disabled="!selections.{{ $environment }}">
            <option value="0">@copy('pages.services.wordpress-hosting-plan.no')</option>
            <option value="1">@copy('pages.services.wordpress-hosting-plan.yes')</option>
        </select>
    </div>
    </div>
@endforeach
<p class="field-help">@copy('pages.customer-portals.plan-domain-pricing-help')</p>
<section class="form-section" aria-live="polite">
    <h3>@copy('pages.provider-sizes.mapping-title')</h3>
    <p>@copy('pages.provider-sizes.mapping-intro')</p>
    <template x-if="provider">
        <p><strong>@copy('pages.provider-sizes.mapping-machine'):</strong>
            <span x-text="provider.provider + ' — ' + provider.name"></span> ·
            <span x-text="provider.cpu_cores"></span> @copy('pages.provider-sizes.mapping-cores') ·
            <span x-text="provider.memory_gb"></span> GB @copy('pages.provider-sizes.mapping-memory') ·
            <span x-text="provider.storage_gb"></span> GB @copy('pages.provider-sizes.mapping-storage') ·
            <span x-text="provider.max_environments"></span> @copy('pages.provider-sizes.mapping-slots')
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
    <p x-show="(provider && !matchingPool) || (poolId && !poolMatches(poolId))">@copy('pages.provider-sizes.plan-inactive')</p>
    <p x-show="provider && matchingPool"><strong>@copy('pages.provider-sizes.mapping-pool'):</strong> <span x-text="pool?.name"></span></p>
    <template x-if="totals">
        <p><strong>@copy('pages.provider-sizes.mapping-plan'):</strong>
            <span x-text="totals.environments"></span> @copy('pages.provider-sizes.mapping-environments') ·
            <span x-text="totals.cpu_millis"></span> mCPU ·
            <span x-text="totals.memory_mb"></span> MiB @copy('pages.provider-sizes.mapping-memory') ·
            <span x-text="totals.disk_mb"></span> MiB @copy('pages.provider-sizes.mapping-disk-quota')
        </p>
    </template>
    <p x-show="!totals">@copy('pages.provider-sizes.mapping-unknown')</p>
    <p x-show="provider && totals && totals.environments > provider.max_environments">@copy('pages.provider-sizes.mapping-too-many')</p>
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
            </section>
        </template>
        <p class="field-help">@copy('pages.provider-sizes.mapping-development-help')</p>
    </details>
</section>
</div>
