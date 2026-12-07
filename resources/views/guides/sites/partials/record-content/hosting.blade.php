<p class="muted">@copy('guides.site-environments.overview.hosting.worker-and-managed-routing-information-for-each-environment')</p>
@if ($site->environments->contains(fn ($instance) => str_starts_with($instance->url ?? '', 'http://')))
<p>@copy('guides.site-environments.overview.hosting.local-addresses')</p>
@endif
@if ($canManageSites)
<p>@copy('guides.site-environments.overview.hosting.the-portal-manages-an-automation-key-for-ssh-access-rotation-preserves-t')</p>
<p>@copy('guides.cloudflare.worker-routing.deprovisioning')</p>
@endif
