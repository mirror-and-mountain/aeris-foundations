@php
    $resourceDefaults = $resourceDefaults ?? \MM\Aeris\Sites\Services\ResourceAllocations::defaults('development');
    $resourceEnvironment = $resourceEnvironment ?? "'development'";
    if (isset($resourceProfileName)) {
        $resourceInitial = $resourceDefaults;
        foreach ($resourceInitial as $service => &$limits) {
            if ($service === 'disk_mb') {
                $limits = old('resource_disk_mb', $limits);
                if (is_string($limits) && filter_var($limits, FILTER_VALIDATE_INT) !== false) {
                    $limits = (int) $limits;
                }
            } else {
                foreach ($limits as $unit => &$value) {
                    if ($resourceProfileName === 'development' || ! in_array($service, \MM\Aeris\Sites\Services\ResourceAllocations::DEVELOPMENT_SERVICES, true)) {
                        $value = old("resource_{$service}_{$unit}", $value);
                        if (is_string($value) && filter_var($value, FILTER_VALIDATE_INT) !== false) {
                            $value = (int) $value;
                        }
                    }
                }
                unset($value);
            }
        }
        unset($limits);
    }
@endphp
<fieldset @if (isset($resourceProfileName))
    x-data="environmentResourceAllocation(@js(\MM\Aeris\Sites\Services\ResourceAllocations::profiles($resourceProfileName)), @js($resourceInitial), @js($resourceProfileName), @js($resourceCapacityEndpoint), @js(config('aeris-copy.forms.sites.resource-plan')), @js($resourceExisting ?? true), @js($resourceSizeOptions ?? []), @js(old('size', '')))"
    x-effect="$dispatch('resource-allocation-status', { ready: !profileError && !allowanceProblem })"
    @endif>
    <legend>@copy('forms.sites.environment-resources.title')</legend>
    <p>@copy('forms.sites.environment-resources.description')</p>
    @if (isset($resourceProfileName))
        @if (! empty($resourceSizeOptions))
            <label>@copy('forms.sites.resource-plan.resize-size')
                <select name="size" x-model="selectedSize" x-on:change="selectHostingSize()">
                    <option value="">@copy('forms.sites.resource-plan.resize-custom')</option>
                    <template x-for="size in sizes" :key="size.id"><option :value="size.id" x-text="size.name"></option></template>
                </select>
            </label>
            <p class="muted">@copy('forms.sites.resource-plan.resize-size-help')</p>
        @endif
        @include('aeris::environments.size-table', ['profileEnvironment' => "'".$resourceProfileName."'"])
        @if ($resourceExisting ?? true)
            <p class="muted">@copy('forms.sites.resource-plan.resize-help')</p>
        @endif
        <p x-cloak x-show="allowanceProblem" x-text="allowanceProblem" role="alert"></p>
        <button type="button" class="button-secondary" x-cloak x-show="error" x-on:click="loadCapacity()" :disabled="loading">@copy('forms.sites.resource-plan.retry')</button>
        <p><strong>@copy('forms.sites.resource-plan.total'):</strong>
            <span x-text="total({ allocation: plan.{{ $resourceProfileName }} }).cpu_millis"></span> millicores /
            <span x-text="total({ allocation: plan.{{ $resourceProfileName }} }).memory_mb"></span> MiB.</p>
        <p class="muted" x-cloak x-show="serviceOverhead && (serviceOverhead.cpu_millis || serviceOverhead.memory_mb)">
            @copy('forms.sites.resource-plan.service-overhead'):
            <span x-text="serviceOverhead?.cpu_millis"></span> millicores /
            <span x-text="serviceOverhead?.memory_mb"></span> MiB.
        </p>
        <p class="muted" x-cloak x-show="applicationRuntime(plan.{{ $resourceProfileName }})">
            @copy('forms.sites.resource-plan.application-runtime'):
            <span x-text="applicationRuntime(plan.{{ $resourceProfileName }})?.cpu_millis"></span> millicores /
            <span x-text="applicationRuntime(plan.{{ $resourceProfileName }})?.memory_mb"></span> MiB.
            @copy('forms.sites.resource-plan.application-runtime-help')
        </p>
    @endif
    @if (isset($resourceProfileName) && ($resourceExisting ?? true))
        <details>
            <summary>@copy('forms.sites.resource-plan.advanced')</summary>
            <p class="muted">@copy('forms.sites.resource-plan.minimum-note')</p>
            @foreach (config('aeris-copy.forms.sites.resource-plan.services') as $service => $label)
                @if ($resourceProfileName === 'development' || ! in_array($service, \MM\Aeris\Sites\Services\ResourceAllocations::DEVELOPMENT_SERVICES, true))
                    <fieldset>
                        <legend>{{ $label }}</legend>
                        @foreach (['cpu_millis' => [10, 1000000, 'cpu'], 'memory_mb' => [16, 1048576, 'memory']] as $unit => [$minimum, $maximum, $copyKey])
                            <label>{{ $label }} - @copy('forms.sites.resource-plan.'.$copyKey)
                                <input name="resource_{{ $service }}_{{ $unit }}" type="number" min="{{ $minimum }}" max="{{ $maximum }}" step="1"
                                    x-model.number="plan.{{ $resourceProfileName }}.{{ $service }}.{{ $unit }}" required>
                            </label>
                        @endforeach
                    </fieldset>
                @endif
            @endforeach
        </details>
    @else
    @foreach (config('aeris-copy.forms.sites.resource-plan.services') as $service => $label)
        @php($developmentOnly = in_array($service, \MM\Aeris\Sites\Services\ResourceAllocations::DEVELOPMENT_SERVICES, true))
        @foreach (['cpu_millis', 'memory_mb'] as $unit)
            @php($field = "resource_{$service}_{$unit}")
            <input name="{{ $field }}" type="hidden" value="{{ old($field, $resourceDefaults[$service][$unit]) }}"
                @if (isset($resourceProfileName)) :value="plan.{{ $resourceProfileName }}.{{ $service }}.{{ $unit }}" @endif
                @if ($developmentOnly) :disabled="{{ $resourceEnvironment }} !== 'development'" @endif>
        @endforeach
    @endforeach
    @endif
    @if ($resourceDiskEditable ?? true)
    <details @if (old('resource_disk_mb') !== null) open @endif>
        <summary>@copy('forms.sites.resource-plan.storage-options')</summary>
        <label>@copy('forms.sites.environment-resources.disk')
        <input name="resource_disk_mb" type="number" min="0" max="1048576" value="{{ old('resource_disk_mb', $resourceDefaults['disk_mb']) }}"
            @if (isset($resourceProfileName)) x-model.number="plan.{{ $resourceProfileName }}.disk_mb" @endif required>
        </label>
    </details>
    @else
        <input type="hidden" name="resource_disk_mb" :value="plan.{{ $resourceProfileName }}.disk_mb">
    @endif
</fieldset>
