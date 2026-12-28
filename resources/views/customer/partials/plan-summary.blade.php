<aside class="rounded-card border border-line bg-surface-muted p-5" aria-labelledby="selected-plan-heading" aria-live="polite">
    <h3 id="selected-plan-heading">@copy('pages.customer-portals.request-plan-summary')</h3>
    <p x-show="!plan">@copy('pages.customer-portals.request-plan-summary-empty')</p>
    <div x-cloak x-show="plan">
        <p class="font-semibold" x-text="plan?.name"></p>
        <p class="text-fg-muted"><span x-text="price"></span> <span x-text="period"></span></p>
        <dl x-show="plan?.server" class="mt-4 grid grid-cols-1 gap-2 text-sm sm:grid-cols-2">
            <div><dt>@copy('pages.customer-portals.request-server')</dt>
                <dd><span x-text="plan?.server?.label"></span> · <span x-text="plan?.server?.cpu_cores"></span> vCPU, <span x-text="plan?.server?.memory_gb"></span> GB, <span x-text="plan?.server?.storage_gb"></span> GB</dd></div>
            <div x-show="applicationName"><dt>@copy('pages.customer-portals.request-application')</dt><dd x-text="applicationName"></dd></div>
            <div x-show="locationName"><dt>@copy('pages.customer-portals.request-location')</dt><dd x-text="locationName"></dd></div>
        </dl>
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
