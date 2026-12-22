<div x-show="locations.length > 1" x-cloak>
    <label for="location">@copy('pages.customer-portals.request-location')</label>
    <select id="location" name="location" x-model="location" x-bind:required="locations.length > 1">
        <template x-for="option in locations" x-bind:key="option.id">
            <option x-bind:value="option.id" x-bind:disabled="!option.available" x-text="option.available ? option.name : option.name + ' — ' + @js(\MM\Aeris\Support\Copy::text('pages.customer-portals.request-location-unavailable'))"></option>
        </template>
    </select>
</div>
<input type="hidden" name="location" x-bind:value="location" x-bind:disabled="locations.length > 1">
