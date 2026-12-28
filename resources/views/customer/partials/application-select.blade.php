<div x-show="applications.length > 1" x-cloak>
    <label for="application">@copy('pages.customer-portals.request-application')</label>
    <select id="application" name="application" x-model="application" x-bind:required="applications.length > 1">
        <template x-for="option in applications" x-bind:key="option.id">
            <option x-bind:value="option.id" x-text="option.label"></option>
        </template>
    </select>
</div>
<input type="hidden" name="application" x-bind:value="application" x-bind:disabled="applications.length > 1">
