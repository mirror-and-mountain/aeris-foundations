<p>@copy('pages.services.wordpress-hosting-plan.intro')</p>
@if ($workerPoolsEnabled)
    <label for="plan-worker-pool">@copy('pages.worker-pools.plan-label')</label>
    <select id="plan-worker-pool" name="worker_pool_id">
        <option value="">@copy('pages.worker-pools.unpooled')</option>
        @foreach ($workerPools as $workerPool)
            <option value="{{ $workerPool->id }}" @selected((string) old('worker_pool_id', $plan->worker_pool_id) === (string) $workerPool->id)>{{ $workerPool->name }} — {{ $workerPool->modeLabel() }}</option>
        @endforeach
        @if ($plan->worker_pool_id !== null && !$workerPools->contains('id', $plan->worker_pool_id))
            <option value="{{ $plan->worker_pool_id }}" @selected((string) old('worker_pool_id', $plan->worker_pool_id) === (string) $plan->worker_pool_id)>{{ $plan->workerPool->name }} — @copy('pages.settings.edit.label-disabled')</option>
        @endif
    </select>
    <p class="field-help">@copy('pages.worker-pools.plan-help')</p>
@elseif ($plan->worker_pool_id !== null)
    <p class="notice">@copy('pages.worker-pools.plan-paused')</p>
@endif
@foreach ($environments as $environment)
    <div x-data="{ size: @js(old('environments.'.$environment, $plan->environments[$environment] ?? '')), domainEnabled: @js((string) old('domain_enabled.'.$environment, in_array($environment, $plan->included_domains ?? [], true) ? '1' : '0')) }">
    <label for="size-{{ $environment }}">@copy('pages.services.wordpress-hosting-plan.size', ['environment' => ucfirst($environment)])</label>
    <select id="size-{{ $environment }}" name="environments[{{ $environment }}]" x-model="size" x-on:change="if (!size) domainEnabled = '0'">
        <option value="">@copy('pages.services.wordpress-hosting-plan.not-included')</option>
        @foreach ($sizes[$environment] as $size)
            <option value="{{ $size['id'] }}" @selected(old('environments.'.$environment, $plan->environments[$environment] ?? '') === $size['id'])>@copy('pages.services.wordpress-hosting-plan.size-option', ['name' => $size['name'], 'cpu' => $size['cpu_millis'], 'memory' => $size['memory_mb'], 'disk' => $size['disk_mb']])</option>
        @endforeach
    </select>
    <div x-cloak x-show="size">
        <label for="domain-enabled-{{ $environment }}">@copy('pages.customer-portals.plan-domain-included', ['environment' => $environment])</label>
        <select id="domain-enabled-{{ $environment }}" name="domain_enabled[{{ $environment }}]" x-model="domainEnabled" :disabled="!size">
            <option value="0">@copy('pages.services.wordpress-hosting-plan.no')</option>
            <option value="1">@copy('pages.services.wordpress-hosting-plan.yes')</option>
        </select>
    </div>
    </div>
@endforeach
<p class="field-help">@copy('pages.customer-portals.plan-domain-pricing-help')</p>
