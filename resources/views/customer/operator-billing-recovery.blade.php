@extends('aeris::layouts.app')
@section('title', 'Payment recovery')
@section('content')
    <h1>Payment recovery</h1>
    <section class="card">
        <p>Organization: {{ $purchase->organization->name }}</p>
        <p>Site: {{ $purchase->siteRequest->title }} ({{ $purchase->siteRequest->slug }})</p>
        <p>State: {{ $purchase->state }}</p>
        @if ($purchase->recovery_note)<p class="notice">{{ $purchase->recovery_note }}</p>@endif
        <p>Stripe customer: {{ $purchase->stripe_customer_id ?? 'Not confirmed' }}</p>
        <p>Stripe checkout: {{ $purchase->checkout_session_id ?? 'Not confirmed' }}</p>
        <p>Stripe subscription: {{ $purchase->stripe_subscription_id ?? 'Not confirmed' }}</p>
        <p>Capacity release: {{ $purchase->hold_release_pending ? 'Pending retry' : 'Not pending' }}</p>
        <p>Operator notification: {{ $purchase->notification_status }}</p>
        @if ($purchase->siteRequest->site_id)<p><a href="{{ route('organizations.sites.show', [$purchase->organization_id, $purchase->siteRequest->site_id]) }}">Inspect retained site</a></p>@endif
        @if ($purchase->state === 'refund_required')<p>Refunds and subscription cancellation are manual actions in the Stripe dashboard. Inspect the payment and subscription, issue any appropriate refund, and address or cancel the subscription to prevent continued recurring charges. Provisioning is not reported as successful.</p>@endif
    </section>
@endsection
