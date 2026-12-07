@php
    $resourceProfiles = \MM\Aeris\Sites\Services\ResourcePlans::profiles();
    $preferredPlan = $resourceProfiles['standard'];
    $oldPlan = old('resource_plan');
    if (is_string($oldPlan)) {
        $oldPlan = json_decode($oldPlan, true);
    }
    $restoredPlan = \MM\Aeris\Sites\Services\ResourcePlans::valid($oldPlan);
    $initialPlan = $restoredPlan ? $oldPlan : $preferredPlan;
    $capacityEndpoints = $workers->mapWithKeys(fn ($candidate) => [
        $candidate->id => isset($organization)
            ? route('organizations.sites.workers.capacity', [$organization->id, $candidate->id])
            : route('workers.capacity', $candidate->id),
    ]);
@endphp
<fieldset x-data="siteResourcePlan(@js($capacityEndpoints), @js($initialPlan), @js($restoredPlan), @js(config('aeris-copy.forms.sites.resource-plan')), @js($resourceProfiles))"
    x-effect="$dispatch('resource-plan-status', { ready: canSubmit })">
    <legend>@copy('forms.sites.resource-plan.title')</legend>
    <p>@copy('forms.sites.resource-plan.description')</p>
    <input type="hidden" name="resource_plan" value="{{ json_encode($initialPlan) }}" :value="JSON.stringify(plan)">
    <noscript><p class="notice">@copy('forms.sites.resource-plan.no-script')</p></noscript>
    <p class="notice" role="status" x-text="capacitySummary">@copy('forms.sites.resource-plan.select-worker')</p>
    <p x-cloak x-show="error" x-text="error" role="alert"></p>
    <div x-cloak x-show="capacity">
        <p><strong>@copy('forms.sites.resource-plan.slots'):</strong> <span x-text="capacity?.sites_reserved"></span> / <span x-text="capacity?.site_limit"></span>.
            <span x-show="capacity?.legacy_sites">@copy('forms.sites.resource-plan.legacy'): <span x-text="capacity?.legacy_sites"></span>.</span></p>
        <p><strong>@copy('forms.sites.resource-plan.remaining'): <span x-text="capacity?.remaining.cpu_millis"></span> millicores / <span x-text="capacity?.remaining.memory_mb"></span> MiB.</strong></p>
        <details>
            <summary>@copy('forms.sites.resource-plan.capacity-details')</summary>
            <p>@copy('forms.sites.resource-plan.budget'): <span x-text="capacity?.budget.cpu_millis"></span> millicores / <span x-text="capacity?.budget.memory_mb"></span> MiB.</p>
            <p x-show="capacity?.overhead">@copy('forms.sites.resource-plan.overhead'): <span x-text="capacity?.overhead?.cpu_millis"></span> millicores / <span x-text="capacity?.overhead?.memory_mb"></span> MiB.</p>
            <p class="muted">@copy('forms.sites.resource-plan.headroom-note')</p>
        </details>
    </div>
    <div class="form-actions">
        <button type="button" class="button button-secondary" x-cloak x-show="error" x-on:click="loadCapacity()" :disabled="loading">@copy('forms.sites.resource-plan.retry')</button>
        <button type="button" class="button button-secondary" x-cloak x-show="canApplySuggestion && edited" x-on:click="applySuggestion()" :disabled="loading">@copy('forms.sites.resource-plan.apply')</button>
    </div>
    <p x-cloak x-show="edited && suggestion" class="muted">@copy('forms.sites.resource-plan.preserved')</p>
    @include('aeris::environments.size-table', ['profileEnvironment' => 'environmentValue()'])
    <details>
        <summary>@copy('forms.sites.resource-plan.storage-options')</summary>
        <p class="muted">@copy('forms.sites.resource-plan.disk-help')</p>
        @foreach (\MM\Aeris\Sites\Services\ResourcePlans::ENVIRONMENTS as $planEnvironment)
            <label x-cloak x-show="environmentValue() === '{{ $planEnvironment }}'">@copy('forms.sites.resource-plan.disk')
                <input type="number" min="0" :max="diskMaximum('{{ $planEnvironment }}')"
                    x-model.number="plan.{{ $planEnvironment }}.disk_mb" x-on:input="edited = true"
                    :disabled="environmentValue() !== '{{ $planEnvironment }}'" required>
            </label>
        @endforeach
    </details>
</fieldset>
