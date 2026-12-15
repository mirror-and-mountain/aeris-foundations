@extends('aeris::layouts.app')
@section('title', \MM\Aeris\Support\Copy::text('pages.customer-portals.orders'))
@section('content')
    <h1>@copy('pages.customer-portals.orders')</h1>
    <p class="mb-5 text-fg-muted">@copy('pages.customer-portals.orders-description')</p>
    @include('aeris::customer.partials.provision-buttons')
    <div class="card table-scroll">
        <table>
            <thead><tr><th scope="col">@copy('pages.customer-portals.request-organization')</th><th scope="col">@copy('pages.customer-portals.site')</th><th scope="col">@copy('pages.customer-portals.request-plan')</th><th scope="col">@copy('pages.customer-portals.payment-method')</th><th scope="col">@copy('pages.customer-portals.status')</th><th scope="col">@copy('pages.customer-portals.actions')</th></tr></thead>
            <tbody>
                @forelse ($orders as $order)
                    <tr>
                        <td><a href="{{ route('organizations.show', $order->organization_id) }}">{{ $order->organization->name }}</a></td>
                        <td><a href="{{ route('customer-orders.show', $order->id) }}">{{ $order->siteRequest->title }}</a></td>
                        <td>@include('aeris::customer.partials.subscription-plan', ['plan' => $order->siteRequest->subscription?->plan, 'fallback' => $order->siteRequest->plan_snapshot['name'] ?? null, 'link' => true])</td>
                        <td>@if ($order->siteRequest->subscription) @copy('pages.customer-portals.payment-methods.'.$order->siteRequest->subscription->payment_method) @else — @endif</td>
                        <td><span class="status">@if (in_array($order->state, ['checkout', 'released'], true) && ! $order->siteRequest->paidWithoutCheckout()) @copy('pages.customer-portals.order-awaiting-payment') @elseif (($order->state === 'refund_required' && $order->siteRequest->paidWithoutCheckout()) || $order->siteRequest->subscription?->billing_status === 'setup_failed') @copy('pages.customer-portals.order-needs-attention') @else {{ str_replace('_', ' ', $order->state) }} @endif</span></td>
                        <td class="py-0 align-middle"><a class="icon-action" href="{{ route('customer-orders.show', $order->id) }}" aria-label="@copy('pages.customer-portals.order-review'): {{ $order->siteRequest->title }}" title="@copy('pages.customer-portals.order-review')"><svg class="action-icon" aria-hidden="true"><use href="#icon-edit"></use></svg></a></td>
                    </tr>
                @empty
                    <tr><td colspan="6">@copy('pages.customer-portals.orders-empty')</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($offers->isNotEmpty())
        <h2>@copy('pages.customer-portals.offers.title')</h2>
        <p class="text-fg-muted">@copy('pages.customer-portals.offers.description')</p>
        <div class="card table-scroll">
            <table>
                <thead><tr><th scope="col">@copy('pages.customer-portals.request-organization')</th><th scope="col">@copy('pages.customer-portals.site')</th><th scope="col">@copy('pages.customer-portals.request-plan')</th><th scope="col">@copy('pages.customer-portals.offers.recipient')</th><th scope="col">@copy('pages.customer-portals.offers.sent')</th><th scope="col">@copy('pages.customer-portals.actions')</th></tr></thead>
                <tbody>
                    @foreach ($offers as $offer)
                        <tr>
                            <td><a href="{{ route('organizations.show', $offer->organization_id) }}">{{ $offer->organization->name }}</a></td>
                            <td>{{ $offer->details['title'] ?? '' }} <small class="text-fg-muted">({{ $offer->details['slug'] ?? '' }})</small></td>
                            <td>@include('aeris::customer.partials.subscription-plan', ['plan' => $offer->plan, 'fallback' => null, 'link' => true])</td>
                            <td>{{ $offer->recipient?->email ?? '—' }}</td>
                            <td><time datetime="{{ $offer->created_at->toIso8601String() }}">{{ $offer->created_at->diffForHumans() }}</time></td>
                            <td class="py-0 align-middle">
                                <form method="post" action="{{ route('customer-offers.cancel', $offer->id) }}">
                                    @csrf
                                    <button type="submit" class="button-secondary" aria-label="@copy('pages.customer-portals.offers.cancel-label', ['site' => $offer->details['title'] ?? ''])">@copy('pages.customer-portals.offers.cancel')</button>
                                </form>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
@endsection
