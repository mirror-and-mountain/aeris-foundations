<aside class="rounded-card border border-line bg-surface-muted p-5" aria-labelledby="selected-plan-heading" aria-live="polite">
    <h3 id="selected-plan-heading">@copy('pages.customer-portals.request-plan-summary')</h3>
    <p x-show="!plan">@copy('pages.customer-portals.request-plan-summary-empty')</p>
    <div x-cloak x-show="plan">
        <p class="font-semibold" x-text="plan?.name"></p>
        <p class="text-fg-muted"><span x-text="price"></span> <span x-text="period"></span></p>
        <h4 class="mt-4 text-sm font-semibold">@copy('pages.customer-portals.request-environments')</h4>
        <ul class="space-y-4">
            <template x-for="environment in (plan?.environments || [])" x-bind:key="environment.name">
                <li>
                    <p class="font-semibold"><span x-text="environment.name"></span>: <span x-text="environment.size"></span></p>
                    <p x-show="environment.domain_included" class="text-sm">@copy('pages.customer-portals.plan-domain-summary')</p>
                    <dl class="grid grid-cols-1 gap-2 text-sm text-fg-muted sm:grid-cols-3">
                        <div><dt>@copy('pages.infrastructure.cpu')</dt><dd x-text="environment.cpu_millis"></dd></div>
                        <div><dt>@copy('pages.infrastructure.memory')</dt><dd x-text="environment.memory_mb"></dd></div>
                        <div><dt>@copy('pages.infrastructure.storage')</dt><dd x-text="environment.disk_mb === 0 ? @js(\MM\Aeris\Support\Copy::text('pages.infrastructure.no-disk-quota')) : environment.disk_mb"></dd></div>
                    </dl>
                </li>
            </template>
        </ul>
    </div>
</aside>
