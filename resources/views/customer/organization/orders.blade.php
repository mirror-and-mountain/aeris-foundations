<h2>@copy('pages.customer-portals.orders')</h2>
<p class="mb-5 text-fg-muted">@copy('pages.customer-portals.orders-description')</p>
@if ($paymentMethods !== [])
    <a class="button" href="{{ route('customer.checkout.create', $organization->id) }}">@copy('pages.customer-portals.purchase-new-site')</a>
@endif
@if ($offers->isNotEmpty())
    <section class="card" aria-labelledby="offers-heading">
        <h3 id="offers-heading">@copy('pages.customer-portals.offers.customer-title')</h3>
        <p class="text-fg-muted">@copy('pages.customer-portals.offers.customer-description')</p>
        <ul class="space-y-2">
            @foreach ($offers as $offer)
                <li class="flex flex-wrap items-center justify-between gap-2">
                    <span><span class="font-semibold">{{ $offer->details['title'] ?? '' }}</span> — {{ $offer->plan->name }}, @copy('pages.customer-portals.request-'.$offer->period)</span>
                    <a class="button" href="{{ route('customer.offers.show', [$organization->id, $offer->id]) }}">@copy('pages.customer-portals.offers.review')</a>
                </li>
            @endforeach
        </ul>
    </section>
@endif
<form method="get" action="{{ route('customer.organizations.orders', $organization->id) }}" class="card filter-bar">
    <div>
        <label for="order-search">@copy('pages.customer-portals.orders-search')</label>
        <input id="order-search" type="search" name="q" maxlength="100" value="{{ $orderSearch }}" placeholder="@copy('pages.customer-portals.orders-search-placeholder')">
    </div>
    <div>
        <label for="order-status">@copy('pages.customer-portals.status')</label>
        <select id="order-status" name="status">
            <option value="all" @selected($orderStatus === 'all')>@copy('pages.customer-portals.orders-all')</option>
            @foreach ($orderStatuses as $status)
                <option value="{{ $status }}" @selected($orderStatus === $status)>@if ($status === 'awaiting_payment') @copy('pages.customer-portals.order-awaiting-payment') @else @copy('pages.customer-portals.order-statuses.'.$status) @endif</option>
            @endforeach
        </select>
    </div>
    <button type="submit">@copy('pages.customer-portals.orders-filter')</button>
</form>
<div class="card table-scroll">
    <table class="data-table">
        <thead><tr><th scope="col">@copy('pages.customer-portals.site')</th><th scope="col">@copy('pages.customer-portals.request-plan')</th><th scope="col">@copy('pages.customer-portals.payment-method')</th><th scope="col">@copy('pages.customer-portals.status')</th><th scope="col">@copy('pages.customer-portals.actions')</th></tr></thead>
        <tbody>
            @forelse ($purchases as $purchase)
                <tr>
                    <td>@if ($purchase->siteRequest->site_id && $sites->contains('id', $purchase->siteRequest->site_id))<a href="{{ route('customer.sites.show', [$organization->id, $purchase->siteRequest->site_id]) }}">{{ $purchase->siteRequest->title }}</a>@else {{ $purchase->siteRequest->title }} @endif</td>
                    <td>@include('aeris::customer.partials.subscription-plan', ['plan' => $purchase->siteRequest->subscription?->plan, 'fallback' => $purchase->siteRequest->plan_snapshot['name'] ?? null])</td>
                    <td>@if ($purchase->siteRequest->subscription) @copy('pages.customer-portals.payment-methods.'.$purchase->siteRequest->subscription->payment_method) @else — @endif</td>
                    <td><span class="status">@if (in_array($purchase->state, ['checkout', 'released'], true) && ! $purchase->siteRequest->paidWithoutCheckout()) @copy('pages.customer-portals.order-awaiting-payment') @elseif (is_string(config('aeris-copy.pages.customer-portals.order-statuses.'.$purchase->state))) @copy('pages.customer-portals.order-statuses.'.$purchase->state) @else {{ str_replace('_', ' ', $purchase->state) }} @endif</span>
                        @if ($purchase->state === 'refund_required')<p class="notice warning">@if ($purchase->siteRequest->subscription?->isComplimentary()) @copy('pages.customer-portals.order-attention-complimentary') @elseif ($purchase->siteRequest->paysByInvoice()) @copy('pages.customer-portals.order-attention-invoice') @else @copy('pages.customer-portals.order-attention') @endif</p>
                        @elseif ($purchase->recovery_note && ! in_array($purchase->state, ['ready', 'cancelled', 'released'], true))<p class="notice">@copy('pages.customer-portals.order-confirming')</p>@endif
                    </td>
                    <td class="py-1 align-middle">
                        <div class="flex flex-wrap items-center gap-2">
                            @if ($purchase->state === 'awaiting_setup')
                                <a class="button" href="{{ route('customer.checkout.setup', [$organization->id, $purchase->id]) }}">@copy('pages.customer-portals.order-setup')</a>
                            @endif
                            @if ($purchase->state === 'checkout' && $purchase->checkout_expires_at?->isFuture() && $purchase->checkout_url)
                                <a class="icon-action" href="{{ route('customer.checkout.show', [$organization->id, $purchase->id]) }}" title="@copy('pages.customer-portals.order-resume'): {{ $purchase->siteRequest->title }}" aria-label="@copy('pages.customer-portals.order-resume'): {{ $purchase->siteRequest->title }}"><svg class="action-icon" aria-hidden="true"><use href="#icon-open-site"></use></svg></a>
                            @endif
                            @if ($paymentMethods !== [] && in_array($purchase->state, ['released', 'unavailable'], true) && ! $purchase->hold_release_pending)
                                <a class="icon-action" href="{{ route('customer.checkout.retry', [$organization->id, $purchase->id]) }}" title="@copy('pages.customer-portals.order-retry'): {{ $purchase->siteRequest->title }}" aria-label="@copy('pages.customer-portals.order-retry'): {{ $purchase->siteRequest->title }}"><svg class="action-icon" aria-hidden="true"><use href="#icon-refresh"></use></svg></a>
                            @endif
                            @if (in_array($purchase->state, ['checkout', 'checkout_uncertain', 'holding', 'release_pending', 'released', 'unavailable'], true)
                                || ($purchase->state === 'awaiting_setup' && $purchase->payment_confirmed_at === null))
                                @include('aeris::customer.partials.cancel-action', [
                                    'label' => \MM\Aeris\Support\Copy::text('pages.customer-portals.order-cancel'),
                                    'description' => \MM\Aeris\Support\Copy::text('pages.customer-portals.order-cancel-confirm'),
                                    'dialogId' => 'cancel-order-'.$purchase->id,
                                    'action' => route('customer.checkout.cancel', [$organization->id, $purchase->id]),
                                    'icon' => 'delete',
                                    'triggerLabel' => \MM\Aeris\Support\Copy::text('pages.customer-portals.order-cancel').': '.$purchase->siteRequest->title,
                                ])
                            @endif
                        </div>
                    </td>
                </tr>
            @empty
                <tr><td colspan="5">@copy('pages.customer-portals.orders-filter-empty')</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
