<div class="resource-profile" x-cloak>
    <p><strong>@copy('forms.sites.resource-plan.profiles.title'): <span x-text="profileLabel()"></span></strong></p>
    <p x-show="availableProfileIndexes().length > 1">@copy('forms.sites.resource-plan.profiles.'.$profileHelp)</p>
    <p class="muted" x-text="profileDescription()"></p>
    @if ($showNoProfiles ?? true)
        <p class="muted" x-show="profilesChecked() && availableProfileIndexes().length === 0">@copy('forms.sites.resource-plan.profiles.no-profiles')</p>
    @endif
    <div class="resource-profile-options" x-show="profileOptionsVisible()" role="group" aria-label="@copy('forms.sites.resource-plan.profiles.title')">
        @foreach (['lightweight', 'standard', 'expanded'] as $profileIndex => $profileName)
            <button type="button" class="button-secondary" x-on:click="applyProfile({{ $profileIndex }})"
                x-show="availableProfileIndexes().includes({{ $profileIndex }})"
                :aria-pressed="profileIndex() === {{ $profileIndex }}" :disabled="!!profileError || {{ $profileDisabled ?? 'false' }}">
                <span>@copy('forms.sites.resource-plan.profiles.'.$profileName.'.label')</span>
            </button>
        @endforeach
    </div>
    <p class="notice" x-show="profilesChecked() && belowRecommended()">@copy('forms.sites.resource-plan.smaller-warning')</p>
    <p x-show="profileError" x-text="profileError" role="alert"></p>
</div>
