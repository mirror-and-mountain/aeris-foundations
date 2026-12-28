@extends('aeris::layouts.app')
@section('title', \MM\Aeris\Support\Copy::text('pages.customer-portals.order-review'))
@section('content')
    @php($subscription = $siteRequest->subscription)
    <nav class="breadcrumb" aria-label="@copy('pages.organizations.show.breadcrumb')"><a href="{{ route('customer-orders.index') }}">@copy('pages.customer-portals.orders')</a> / <span aria-current="page">{{ $siteRequest->title }}</span></nav>
    <div class="mb-5 flex flex-wrap items-start justify-between gap-4">
        <div>
            <p class="mb-1 text-sm font-semibold text-fg-muted">@copy('pages.customer-portals.order-review')</p>
            <h1 class="mb-1">{{ $siteRequest->title }}</h1>
            <p class="text-fg-muted">{{ $siteRequest->organization->name }} · {{ $siteRequest->slug }}</p>
        </div>
        <span class="status">@if (in_array($order->state, ['checkout', 'released'], true) && ! $siteRequest->paidWithoutCheckout()) @copy('pages.customer-portals.order-awaiting-payment') @elseif (($order->state === 'refund_required' && $siteRequest->paidWithoutCheckout()) || $subscription?->billing_status === 'setup_failed') @copy('pages.customer-portals.order-needs-attention') @else {{ str_replace('_', ' ', $order->state) }} @endif</span>
    </div>
    <div class="grid gap-5 lg:grid-cols-2">
        <section class="card" aria-labelledby="request-site-details">
            <h2 id="request-site-details">@copy('pages.customer-portals.request-site-details')</h2>
            <dl class="grid gap-4 sm:grid-cols-2">
                <div><dt class="text-sm text-fg-muted">@copy('pages.customer-portals.request-organization')</dt><dd class="font-semibold">{{ $siteRequest->organization->name }}</dd></div>
                <div><dt class="text-sm text-fg-muted">@copy('pages.customer-portals.request-site-slug')</dt><dd class="font-semibold">{{ $siteRequest->slug }}</dd></div>
                @if (filled($siteRequest->admin_user))
                <div><dt class="text-sm text-fg-muted">@copy('pages.customer-portals.request-administrator')</dt><dd class="font-semibold">{{ $siteRequest->admin_user }}</dd><dd>{{ $siteRequest->admin_email }}</dd></div>
                @endif
                <div><dt class="text-sm text-fg-muted">@copy('pages.customer-portals.payment-method')</dt><dd class="font-semibold">@if ($subscription) @copy('pages.customer-portals.payment-methods.'.$subscription->payment_method) @else — @endif</dd></div>
            </dl>
        </section>
        <section class="card" aria-labelledby="request-plan-details">
            <h2 id="request-plan-details">@copy('pages.customer-portals.request-plan-details')</h2>
            <p class="font-semibold">@include('aeris::customer.partials.subscription-plan', ['plan' => $subscription?->plan, 'fallback' => $siteRequest->plan_snapshot['name'] ?? null, 'link' => true])</p>
            <p class="text-fg-muted">{{ $siteRequest->plan_snapshot['currency'] }} {{ number_format($siteRequest->plan_snapshot['price']) }} @copy('pages.customer-portals.minor-units') / {{ $siteRequest->plan_snapshot['period'] }}</p>
            <h3 class="mt-4 text-sm font-semibold">@copy('pages.customer-portals.request-environments')</h3>
            <ul>@foreach ($siteRequest->plan_snapshot['environments'] as $name => $size)<li>{{ ucfirst($name) }}: {{ $size['name'] }}@if (app(\MM\Aeris\CustomerPortal\Services\CustomerDomainEntitlements::class)->included($siteRequest->plan_snapshot, $name)) — @copy('pages.customer-portals.plan-domain-summary') @endif</li>@endforeach</ul>
        </section>
    </div>
    @if (in_array($subscription?->billing_status, ['setup_failed', 'setup_uncertain'], true))
        <section class="notice warning" aria-labelledby="order-billing-heading">
            <strong id="order-billing-heading">@copy('pages.customer-portals.order-billing-'.$subscription->billing_status)</strong>
            @if ($subscription->billing_error)<p>@copy('pages.customer-portals.order-billing-error') <code>{{ $subscription->billing_error }}</code></p>@endif
            <p>@copy('pages.customer-portals.order-billing-diagnose')</p>
            @if ($siteRequest->billing_retry_at && $subscription->billing_status === 'setup_uncertain')
                <p>@copy('pages.customer-portals.order-billing-next-retry', ['time' => $siteRequest->billing_retry_at->diffForHumans()])</p>
            @endif
            <form method="post" action="{{ route('customer-orders.billing.retry', $order->id) }}" x-data="{busy:false}" x-on:submit="if(busy){$event.preventDefault();return};busy=true">
                @csrf
                <button type="submit" class="button" :disabled="busy">@copy('pages.customer-portals.order-billing-retry')</button>
            </form>
        </section>
    @endif
    @if ($siteRequest->review_note)
        <section class="notice warning"><strong>@copy('pages.customer-portals.request-review-note')</strong><p>{{ $siteRequest->review_note }}</p></section>
    @endif
    <div class="card flex flex-wrap items-center justify-between gap-4">
        <a href="{{ route('billing-recovery.show', $order->id) }}">@copy('pages.customer-portals.order-recovery')</a>
        @if ($resumable)
            <form method="post" action="{{ route('customer-orders.resume', $order->id) }}" x-data="{busy:false}" x-on:submit="if(busy){$event.preventDefault();return};busy=true">
                @csrf
                <p class="text-fg-muted">@copy('pages.customer-portals.operator-order-resume-help') @if ($siteRequest->paysByInvoice()) @copy('pages.customer-portals.operator-order-resume-invoice-help') @endif</p>
                <button type="submit" class="button" :disabled="busy">@copy('pages.customer-portals.operator-order-resume')</button>
            </form>
        @endif
        @if (in_array($order->state, ['checkout', 'checkout_uncertain', 'holding', 'release_pending', 'released', 'unavailable'], true)
            || ($order->state === 'awaiting_setup' && $order->payment_confirmed_at === null))
            @include('aeris::customer.partials.cancel-action', [
                'label' => \MM\Aeris\Support\Copy::text('pages.customer-portals.order-cancel'),
                'description' => \MM\Aeris\Support\Copy::text('pages.customer-portals.order-cancel-confirm'),
                'dialogId' => 'cancel-order-'.$order->id,
                'action' => route('customer-orders.cancel', $order->id),
            ])
        @endif
    </div>
    @if ($siteRequest->site_id)<p><a href="{{ route('organizations.sites.show', [$siteRequest->organization_id, $siteRequest->site_id]) }}">@copy('pages.customer-portals.request-inspect-site')</a></p>@endif
@endsection
