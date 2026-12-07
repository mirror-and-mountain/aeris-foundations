<div class="resource-profile" x-cloak>
    <p><strong>@copy('forms.sites.resource-plan.profiles.title')</strong></p>
    <p>@copy('forms.sites.resource-plan.profiles.environment-help')</p>
    <p class="notice" x-show="profilesChecked() && Object.keys(sizeProfiles).length === 0">@copy('forms.sites.resource-plan.profiles.no-advertised')</p>
    <div class="table-scroll" x-show="Object.keys(sizeProfiles).length">
        <table>
            <thead>
                <tr><th>@copy('forms.sites.resource-plan.profiles.title')</th><th>@copy('forms.sites.resource-plan.cpu')</th><th>@copy('forms.sites.resource-plan.memory')</th><th>@copy('forms.sites.resource-plan.profiles.availability')</th><th><span class="sr-only">@copy('forms.sites.resource-plan.profiles.choose')</span></th></tr>
            </thead>
            <tbody>
                @foreach (['lightweight', 'standard', 'expanded'] as $profileIndex => $profileName)
                    <tr x-show="sizeProfiles.{{ $profileName }}" :class="{ 'resource-size-selected': environmentProfileIndex({{ $profileEnvironment }}) === {{ $profileIndex }} }">
                        <th>@copy('forms.sites.resource-plan.profiles.'.$profileName.'.label')</th>
                        <td x-text="sizeProfiles.{{ $profileName }} ? environmentProfileTotal({{ $profileIndex }}, {{ $profileEnvironment }}).cpu_millis : ''"></td>
                        <td x-text="sizeProfiles.{{ $profileName }} ? environmentProfileTotal({{ $profileIndex }}, {{ $profileEnvironment }}).memory_mb : ''"></td>
                        <td x-text="environmentProfileAvailable({{ $profileIndex }}, {{ $profileEnvironment }}) ? @js(\MM\Aeris\Support\Copy::text('forms.sites.resource-plan.profiles.available')) : @js(\MM\Aeris\Support\Copy::text('forms.sites.resource-plan.profiles.unavailable'))"></td>
                        <td><button type="button" class="button-secondary" x-on:click="selectEnvironmentProfile({{ $profileIndex }}, {{ $profileEnvironment }})"
                            :aria-pressed="environmentProfileIndex({{ $profileEnvironment }}) === {{ $profileIndex }}"
                            :disabled="!environmentProfileAvailable({{ $profileIndex }}, {{ $profileEnvironment }})">@copy('forms.sites.resource-plan.profiles.choose') <span class="sr-only">@copy('forms.sites.resource-plan.profiles.'.$profileName.'.label')</span></button>
                            <span class="resource-size-selected-label" x-show="environmentProfileIndex({{ $profileEnvironment }}) === {{ $profileIndex }}" aria-hidden="true">@copy('forms.sites.resource-plan.profiles.selected')</span></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    <p x-show="profileError" x-text="profileError" role="alert"></p>
</div>
