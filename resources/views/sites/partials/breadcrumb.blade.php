@php
    $breadcrumbOrganization = $organization ?? $site->organization;
    $breadcrumbCustomer = $customerView ?? false;
    $breadcrumbOrganizationUrl = route($breadcrumbCustomer ? 'customer.organizations.show' : 'organizations.show', $breadcrumbOrganization->id);
    $breadcrumbSiteUrl = route($breadcrumbCustomer ? 'customer.sites.show' : 'organizations.sites.show', [$breadcrumbOrganization->id, $site->id]);
@endphp
<nav class="breadcrumb" aria-label="{{ $breadcrumbLabel }}"><a href="{{ $breadcrumbOrganizationUrl }}">{{ $breadcrumbOrganization->name }}</a> / <a href="{{ $breadcrumbOrganizationUrl }}">@copy('pages.customer-portals.sites')</a> / @if (isset($breadcrumbPage))<a href="{{ $breadcrumbSiteUrl }}"@if ($breadcrumbNavigate ?? false) wire:navigate @endif>{{ $site->title }}</a> / <span aria-current="page">{{ $breadcrumbPage }}</span>@else<span aria-current="page">{{ $site->title }}</span>@endif</nav>
