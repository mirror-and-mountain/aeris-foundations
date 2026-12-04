<p class="muted">@copy('sites.record-content.guide.hosting.worker-and-managed-routing-information-for-each-environment')</p>
@if ($site->environments->contains(fn ($instance) => str_starts_with($instance->url ?? '', 'http://')))
<p>@copy('sites.record-content.guide.hosting.local-addresses')</p>
@endif
@if ($canManageSites)
<p>@copy('sites.record-content.guide.hosting.the-portal-manages-an-automation-key-for-ssh-access-rotation-preserves-t')</p>
<p>@copy('workers.routing.guide.deprovisioning')</p>
@endif
