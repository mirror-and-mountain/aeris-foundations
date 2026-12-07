@php
    $resourceDefaults = $resourceDefaults ?? \MM\Aeris\Sites\Services\ResourceAllocations::defaults('development');
    $resourceEnvironment = $resourceEnvironment ?? "'development'";
    if (isset($resourceProfileName)) {
        $resourceInitial = $resourceDefaults;
        foreach ($resourceInitial as $service => &$limits) {
            if ($service === 'disk_mb') {
                $limits = old('resource_disk_mb', $limits);
            } else {
                foreach ($limits as $unit => &$value) {
                    if ($resourceProfileName === 'development' || ! in_array($service, ['dev_tools', 'editor', 'test_db'], true)) {
                        $value = old("resource_{$service}_{$unit}", $value);
                    }
                }
                unset($value);
            }
        }
        unset($limits);
    }
@endphp
<fieldset @if (isset($resourceProfileName))
    x-data="environmentResourceAllocation(@js(\MM\Aeris\Sites\Services\ResourceAllocations::profiles($resourceProfileName)), @js($resourceInitial), @js($resourceProfileName), @js($resourceCapacityEndpoint), @js(config('aeris-copy.forms.sites.resource-plan')), @js($resourceExisting ?? true))"
    x-effect="$dispatch('resource-allocation-status', { ready: !profileError && !allowanceProblem })"
    @endif>
    <legend>@copy('forms.sites.environment-resources.title')</legend>
    <p>@copy('forms.sites.environment-resources.description')</p>
    @if (isset($resourceProfileName))
        @include('aeris::environments.size-table', ['profileEnvironment' => "'".$resourceProfileName."'"])
        @if ($resourceExisting ?? true)
            <p class="muted">@copy('forms.sites.resource-plan.resize-help')</p>
        @endif
        <p x-cloak x-show="allowanceProblem" x-text="allowanceProblem" role="alert"></p>
        <button type="button" class="button-secondary" x-cloak x-show="error" x-on:click="loadCapacity()" :disabled="loading">@copy('forms.sites.resource-plan.retry')</button>
        <p><strong>@copy('forms.sites.resource-plan.total'):</strong>
            <span x-text="total({ allocation: plan.{{ $resourceProfileName }} }).cpu_millis"></span> millicores /
            <span x-text="total({ allocation: plan.{{ $resourceProfileName }} }).memory_mb"></span> MiB.</p>
    @endif
    @foreach (config('aeris-copy.forms.sites.resource-plan.services') as $service => $label)
        @php($developmentOnly = in_array($service, ['dev_tools', 'editor', 'test_db'], true))
        @foreach (['cpu_millis', 'memory_mb'] as $unit)
            @php($field = "resource_{$service}_{$unit}")
            <input name="{{ $field }}" type="hidden" value="{{ old($field, $resourceDefaults[$service][$unit]) }}"
                @if (isset($resourceProfileName)) :value="plan.{{ $resourceProfileName }}.{{ $service }}.{{ $unit }}" @endif
                @if ($developmentOnly) :disabled="{{ $resourceEnvironment }} !== 'development'" @endif>
        @endforeach
    @endforeach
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
