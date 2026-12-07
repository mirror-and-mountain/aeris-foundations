<p class="notice" :class="{ success: ready, error: !!error }" role="status" x-text="problem || @js(\MM\Aeris\Support\Copy::text('pages.infrastructure.capacity-available'))"></p>
<button type="button" class="button button-secondary" x-cloak x-show="error" x-on:click="loadCapacity()" :disabled="loading">@copy('forms.sites.resource-plan.retry')</button>
