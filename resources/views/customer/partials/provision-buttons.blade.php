@php
    $provisioning = collect(app(\MM\Aeris\Features\Features::class)->serviceTypes())->filter(fn ($type) => $type->provisionRoute !== null);
@endphp
@if ($provisioning->isNotEmpty() && auth('web')->user()?->role === \MM\Aeris\Enums\PortalRole::SuperAdmin && \MM\Aeris\Portal\Models\PortalSetting::current()->customer_portals_enabled)
    @unless ($inline ?? false)<div class="mb-4 flex flex-wrap gap-2">@endunless
        @foreach ($provisioning as $type)
            <a class="button" href="{{ route($type->provisionRoute, isset($organization) ? ['organization' => $organization->id] : []) }}">@copy('pages.customer-portals.provision.button', ['service' => $type->title])</a>
        @endforeach
    @unless ($inline ?? false)</div>@endunless
@endif
