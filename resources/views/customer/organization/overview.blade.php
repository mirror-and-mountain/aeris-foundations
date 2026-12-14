<div class="card-grid">
    <section class="card stat-card"><div><h2>@copy('pages.organizations.show.sites')</h2><p>{{ $sites->count() }} {{ $sites->count() === 1 ? \MM\Aeris\Support\Copy::text('pages.organizations.show.site') : \MM\Aeris\Support\Copy::text('pages.organizations.show.sites-2') }}</p></div><svg class="nav-icon" aria-hidden="true"><use href="#icon-sites"></use></svg></section>
</div>
<h2>@copy('pages.organizations.show.sites-and-environments')</h2>
@include('aeris::sites.partials.organization-table', ['siteTableMode' => 'customer'])
@if ($membership->role === 'owner')
    <p><a href="{{ route('customer.billing.show', $organization->id) }}">@copy('pages.customer-portals.billing')</a></p>
    <p><a class="button-secondary" href="{{ route('customer.organizations.requests', $organization->id) }}">@copy('pages.customer-portals.site-requests')</a></p>
@endif
