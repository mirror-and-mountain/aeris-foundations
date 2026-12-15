@extends('aeris::layouts.app')
@section('title', \MM\Aeris\Support\Copy::text('pages.customer-portals.orders'))
@section('content')
    <h1>@copy('pages.customer-portals.orders')</h1>
    <p class="mb-5 text-fg-muted">@copy('pages.customer-portals.orders-description')</p>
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
                        <td><span class="status">@if (in_array($order->state, ['checkout', 'released'], true) && ! $order->siteRequest->paysByInvoice()) @copy('pages.customer-portals.order-awaiting-payment') @elseif (($order->state === 'refund_required' && $order->siteRequest->paysByInvoice()) || $order->siteRequest->subscription?->billing_status === 'setup_failed') @copy('pages.customer-portals.order-needs-attention') @else {{ str_replace('_', ' ', $order->state) }} @endif</span></td>
                        <td class="py-0 align-middle"><a class="icon-action" href="{{ route('customer-orders.show', $order->id) }}" aria-label="@copy('pages.customer-portals.order-review'): {{ $order->siteRequest->title }}" title="@copy('pages.customer-portals.order-review')"><svg class="action-icon" aria-hidden="true"><use href="#icon-edit"></use></svg></a></td>
                    </tr>
                @empty
                    <tr><td colspan="6">@copy('pages.customer-portals.orders-empty')</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
@endsection
