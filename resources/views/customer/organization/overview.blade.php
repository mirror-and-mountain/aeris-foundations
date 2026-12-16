@if ($wordpressHostingAvailable || $sites->isNotEmpty())
<h2>@copy('pages.organizations.show.sites-and-environments')</h2>
@if ($wordpressHostingAvailable && $membership->role === 'owner' && $paymentMethods !== [])
    <a class="button" href="{{ route('customer.checkout.create', $organization->id) }}">@copy('pages.customer-portals.purchase-new-site')</a>
@endif
@include('aeris::sites.partials.organization-table', ['siteTableMode' => 'customer'])
@else
<p>@copy('pages.customer-portals.no-services-yet')</p>
@endif
