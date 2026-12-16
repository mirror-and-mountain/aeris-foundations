@extends('aeris::layouts.app')
@section('title', \MM\Aeris\Support\Copy::text('pages.customer-portals.recovery-title'))
@section('content')
    <nav class="breadcrumb" aria-label="@copy('pages.organizations.show.breadcrumb')">@if (\MM\Aeris\Portal\Models\PortalSetting::current()->customer_portals_enabled)<a href="{{ route('customer-orders.index') }}">@copy('pages.customer-portals.orders')</a> / <a href="{{ route('customer-orders.show', $purchase->id) }}">{{ $purchase->siteRequest->title }}</a>@else<a href="{{ route('organizations.show', $purchase->organization_id) }}">{{ $purchase->organization->name }}</a>@endif / <span aria-current="page">@copy('pages.customer-portals.recovery-title')</span></nav>
    <h1>@copy('pages.customer-portals.recovery-title')</h1>
    <section class="card">
        @if ($purchase->recovery_note)<p class="notice">{{ $purchase->recovery_note }}</p>@endif
        <div class="table-scroll">
            <table class="data-table" aria-label="@copy('pages.customer-portals.recovery-title')">
                <tbody>
                    <tr><th scope="row">@copy('pages.customer-portals.request-organization')</th><td><a href="{{ route('organizations.show', $purchase->organization_id) }}">{{ $purchase->organization->name }}</a></td></tr>
                    <tr><th scope="row">@copy('pages.customer-portals.site')</th><td>@if ($purchase->siteRequest->site_id)<a href="{{ route('organizations.sites.show', [$purchase->organization_id, $purchase->siteRequest->site_id]) }}">{{ $purchase->siteRequest->title }}</a>@else {{ $purchase->siteRequest->title }} @endif ({{ $purchase->siteRequest->slug }})</td></tr>
                    <tr><th scope="row">@copy('pages.customer-portals.request-plan')</th><td>@include('aeris::customer.partials.subscription-plan', ['plan' => $purchase->siteRequest->subscription?->plan, 'fallback' => $purchase->siteRequest->plan_snapshot['name'] ?? null, 'link' => true])</td></tr>
                    <tr><th scope="row">@copy('pages.customer-portals.recovery-state')</th><td>{{ $purchase->state }}</td></tr>
                    <tr><th scope="row">@copy('pages.customer-portals.recovery-stripe-customer')</th><td>{{ $purchase->stripe_customer_id ?? \MM\Aeris\Support\Copy::text('pages.customer-portals.recovery-not-confirmed') }}</td></tr>
                    <tr><th scope="row">@copy('pages.customer-portals.recovery-stripe-checkout')</th><td>{{ $purchase->checkout_session_id ?? \MM\Aeris\Support\Copy::text('pages.customer-portals.recovery-not-confirmed') }}</td></tr>
                    <tr><th scope="row">@copy('pages.customer-portals.recovery-stripe-subscription')</th><td>{{ $purchase->stripe_subscription_id ?? \MM\Aeris\Support\Copy::text('pages.customer-portals.recovery-not-confirmed') }}</td></tr>
                    <tr><th scope="row">@copy('pages.customer-portals.recovery-capacity-release')</th><td>@copy($purchase->hold_release_pending ? 'pages.customer-portals.recovery-pending-retry' : 'pages.customer-portals.recovery-not-pending')</td></tr>
                    <tr><th scope="row">@copy('pages.customer-portals.request-notification')</th><td>{{ $purchase->notification_status }}</td></tr>
                </tbody>
            </table>
        </div>
        @if ($purchase->siteRequest->site_id)<p><a href="{{ route('organizations.sites.show', [$purchase->organization_id, $purchase->siteRequest->site_id]) }}">@copy('pages.customer-portals.request-inspect-site')</a></p>@endif
        @if ($purchase->state === 'refund_required')<p>@copy($purchase->siteRequest->subscription?->isComplimentary() ? 'pages.customer-portals.recovery-complimentary-help' : ($purchase->siteRequest->paysByInvoice() ? 'pages.customer-portals.recovery-invoice-help' : 'pages.customer-portals.recovery-refund-help'))</p>@endif
    </section>
@endsection
