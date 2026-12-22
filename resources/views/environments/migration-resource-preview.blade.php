<section x-cloak x-show="destination">
    <h4>@copy('forms.sites.resource-plan.move-title')</h4>
    <p x-show="resourceLoading" role="status">@copy('forms.sites.resource-plan.move-checking')</p>
    <p x-show="resourceError" x-text="resourceError" role="alert"></p>
    <template x-if="editablePlan">
        @include('aeris::environments.resource-profile', ['profileHelp' => 'move-help', 'profileDisabled' => 'busy'])
    </template>
    <div x-show="resourceError || sizingMode === 'fit'">
        <button type="button" class="button-secondary" x-on:click="allocateToFit()" :disabled="resourceLoading || busy">@copy('forms.sites.resource-plan.move-fit')</button>
        <p class="muted">@copy('forms.sites.resource-plan.move-fit-help')</p>
    </div>
    <p class="notice" x-show="sizingMode === 'fit'">@copy('forms.sites.resource-plan.move-fit-warning')</p>
    <button type="button" class="button-secondary" x-show="resourceError" x-on:click="loadResources()" :disabled="resourceLoading || busy">@copy('forms.sites.resource-plan.retry')</button>
    <div x-show="resources">
        <p>@copy('forms.sites.resource-plan.move-description')</p>
        <div class="table-scroll">
            <table>
                <thead><tr><th>@copy('forms.sites.resource-plan.environment')</th><th>@copy('forms.sites.resource-plan.source')</th><th>@copy('forms.sites.resource-plan.destination')</th></tr></thead>
                <tbody>
                    @foreach (\MM\Aeris\Sites\Services\ResourcePlans::ENVIRONMENTS as $planEnvironment)
                        <tr><th colspan="3">{{ \MM\Aeris\Support\Copy::text('forms.sites.organization-creation.environments.'.$planEnvironment) }}</th></tr>
                        @foreach (config('aeris-copy.forms.sites.resource-plan.services') as $service => $serviceLabel)
                            @if ($planEnvironment === 'development' || ! in_array($service, \MM\Aeris\Sites\Services\ResourceAllocations::DEVELOPMENT_SERVICES, true))
                                <tr><th>{{ $serviceLabel }}</th>
                                    <td><span x-text="resources?.source_plan.{{ $planEnvironment }}.{{ $service }}.cpu_millis"></span>m / <span x-text="resources?.source_plan.{{ $planEnvironment }}.{{ $service }}.memory_mb"></span> MiB</td>
                                    <td><span x-text="resources?.resource_plan.{{ $planEnvironment }}.{{ $service }}.cpu_millis"></span>m / <span x-text="resources?.resource_plan.{{ $planEnvironment }}.{{ $service }}.memory_mb"></span> MiB</td></tr>
                            @endif
                        @endforeach
                    @endforeach
                </tbody>
            </table>
        </div>
        <p>@copy('forms.sites.resource-plan.total'): <span x-text="resources?.totals.cpu_millis"></span> millicores / <span x-text="resources?.totals.memory_mb"></span> MiB.</p>
        <p x-show="resources?.placement_overhead">@copy('forms.sites.resource-plan.move-overhead'): <span x-text="resources?.placement_overhead?.cpu_millis"></span> millicores / <span x-text="resources?.placement_overhead?.memory_mb"></span> MiB.</p>
        <p class="notice" x-show="resources && !resources.placement_overhead">@copy('forms.sites.resource-plan.move-overhead-unknown')</p>
        <p class="muted" x-show="!resources?.hold_supported">@copy('forms.sites.resource-plan.move-note')</p>
        <p class="muted" x-show="resources?.hold_supported">@copy('forms.sites.resource-plan.move-hold-note')</p>
        <input type="hidden" name="resource_plan" :value="resources ? JSON.stringify(resources.resource_plan) : ''" :disabled="!resources">
        <input type="hidden" name="resource_fingerprint" :value="resources?.resource_fingerprint || ''" :disabled="!resources">
        <label class="checkbox-label" x-show="resources?.resources_changed">
            <input type="checkbox" name="resource_changes" value="1" x-model="resourcesApproved"
                :required="!!resources?.resources_changed" :disabled="!resources?.resources_changed">
            @copy('forms.sites.resource-plan.move-approve')
        </label>
    </div>
</section>
