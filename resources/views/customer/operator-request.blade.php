@extends('aeris::layouts.app')
@section('title', \MM\Aeris\Support\Copy::text(isset($order) ? 'pages.customer-portals.order-review' : 'pages.customer-portals.request-review'))
@section('content')
    <nav class="mb-4 text-fg-muted" aria-label="@copy('pages.customer-portals.request-details')">
        <a href="{{ route(isset($order) ? 'customer-orders.index' : 'customer-requests.index') }}">@copy(isset($order) ? 'pages.customer-portals.back-orders' : 'pages.customer-portals.back-requests')</a>
    </nav>
    <div class="mb-5 flex flex-wrap items-start justify-between gap-4">
        <div>
            <p class="mb-1 text-sm font-semibold text-fg-muted">@copy(isset($order) ? 'pages.customer-portals.order-review' : 'pages.customer-portals.request-review')</p>
            <h1 class="mb-1">{{ $siteRequest->title }}</h1>
            <p class="text-fg-muted">{{ $siteRequest->organization->name }} · {{ $siteRequest->slug }}</p>
        </div>
        <span class="status">@if (isset($order) && in_array($order->state, ['checkout', 'released'], true)) @copy('pages.customer-portals.order-awaiting-payment') @else {{ str_replace('_', ' ', isset($order) ? $order->state : $siteRequest->status) }} @endif</span>
    </div>
    <div class="grid gap-5 lg:grid-cols-2">
        <section class="card" aria-labelledby="request-site-details">
            <h2 id="request-site-details">@copy('pages.customer-portals.request-site-details')</h2>
            <dl class="grid gap-4 sm:grid-cols-2">
                <div><dt class="text-sm text-fg-muted">@copy('pages.customer-portals.request-organization')</dt><dd class="font-semibold">{{ $siteRequest->organization->name }}</dd></div>
                <div><dt class="text-sm text-fg-muted">@copy('pages.customer-portals.request-site-slug')</dt><dd class="font-semibold">{{ $siteRequest->slug }}</dd></div>
                <div><dt class="text-sm text-fg-muted">@copy('pages.customer-portals.request-administrator')</dt><dd class="font-semibold">{{ $siteRequest->admin_user }}</dd><dd>{{ $siteRequest->admin_email }}</dd></div>
                @unless (isset($order))
                    <div><dt class="text-sm text-fg-muted">@copy('pages.customer-portals.request-notification')</dt><dd>{{ str_replace('_', ' ', $siteRequest->notification_status) }}</dd></div>
                @endunless
            </dl>
        </section>
        <section class="card" aria-labelledby="request-plan-details">
            <h2 id="request-plan-details">@copy('pages.customer-portals.request-plan-details')</h2>
            <p class="font-semibold">{{ $siteRequest->plan_snapshot['name'] }}</p>
            <p class="text-fg-muted">{{ $siteRequest->plan_snapshot['currency'] }} {{ number_format($siteRequest->plan_snapshot['price']) }} @copy('pages.customer-portals.minor-units') / {{ $siteRequest->plan_snapshot['period'] }}</p>
            <h3 class="mt-4 text-sm font-semibold">@copy('pages.customer-portals.request-environments')</h3>
            <ul>@foreach ($siteRequest->plan_snapshot['environments'] as $name => $size)<li>{{ ucfirst($name) }}: {{ $size['name'] }}@if (app(\MM\Aeris\CustomerPortal\Services\CustomerDomainEntitlements::class)->included($siteRequest->plan_snapshot, $name)) — @copy('pages.customer-portals.plan-domain-summary') @endif</li>@endforeach</ul>
        </section>
    </div>
    @if ($siteRequest->review_note)
        <section class="notice warning"><strong>@copy('pages.customer-portals.request-review-note')</strong><p>{{ $siteRequest->review_note }}</p></section>
    @endif
    @if (isset($order))
        <div class="card flex flex-wrap items-center justify-between gap-4">
            <a href="{{ route('billing-recovery.show', $order->id) }}">@copy('pages.customer-portals.order-recovery')</a>
            @if (in_array($order->state, ['checkout', 'checkout_uncertain', 'holding', 'release_pending', 'released', 'unavailable'], true))
                @include('aeris::customer.partials.cancel-action', [
                    'label' => \MM\Aeris\Support\Copy::text('pages.customer-portals.order-cancel'),
                    'description' => \MM\Aeris\Support\Copy::text('pages.customer-portals.order-cancel-confirm'),
                    'dialogId' => 'cancel-order-'.$order->id,
                    'action' => route('customer-orders.cancel', $order->id),
                ])
            @endif
        </div>
    @endif
    @if ($siteRequest->site_id)<p><a href="{{ route('organizations.sites.show', [$siteRequest->organization_id, $siteRequest->site_id]) }}">@copy('pages.customer-portals.request-inspect-site')</a></p>@endif
    @if (! isset($order) && $siteRequest->status === 'pending')
        <div class="grid gap-5 lg:grid-cols-2">
            <form class="card" method="post" action="{{ route('customer-requests.plan', $siteRequest->id) }}">
                @csrf @method('PATCH')
                <h2>@copy('pages.customer-portals.request-change-plan')</h2>
                <p>@copy('pages.customer-portals.request-plan-help')</p>
                <label for="review-plan">@copy('pages.customer-portals.request-plan')</label>
                <select id="review-plan" name="plan" required>
                    <option value="">@copy('pages.customer-portals.request-select-plan')</option>
                    @foreach ($plans as $plan)<option value="{{ $plan->id }}" @selected(old('plan', $siteRequest->portal_plan_id) == $plan->id)>{{ $plan->name }}</option>@endforeach
                </select>
                <label for="review-period">@copy('pages.customer-portals.request-period')</label>
                <select id="review-period" name="period">
                    <option value="monthly" @selected(old('period', $siteRequest->plan_snapshot['period']) === 'monthly')>@copy('pages.customer-portals.request-monthly')</option>
                    <option value="yearly" @selected(old('period', $siteRequest->plan_snapshot['period']) === 'yearly')>@copy('pages.customer-portals.request-yearly')</option>
                </select>
                <button type="submit">@copy('pages.customer-portals.request-save-plan')</button>
            </form>
            <form class="card" method="post" action="{{ route('customer-requests.provision', $siteRequest->id) }}">
                @csrf
                <h2>@copy('pages.customer-portals.provision-title')</h2>
                @if ($siteRequest->terms_approval_required)<p class="notice warning">@copy('pages.customer-portals.request-terms-awaiting')</p>@endif
                <p>@copy('pages.customer-portals.provision-help') <a href="{{ route('organizations.settings', $siteRequest->organization_id) }}">@copy('pages.customer-portals.provision-workers')</a>.</p>
                <label for="worker">@copy('pages.customer-portals.provision-worker')</label><select id="worker" name="worker_connection_id" required><option value="">@copy('pages.customer-portals.provision-select-worker')</option>
                    @foreach ($workers as $assignment)<option value="{{ $assignment->worker_connection_id }}">{{ $assignment->workerConnection->name }}</option>@endforeach
                </select>
                @include('aeris::sites.partials.backup-location-select')
                <label for="password">@copy('pages.customer-portals.request-password')</label><input id="password" name="password" type="password" minlength="12" maxlength="256" autocomplete="new-password" required>
                <label for="password_confirmation">@copy('pages.customer-portals.request-password-confirmation')</label><input id="password_confirmation" name="password_confirmation" type="password" minlength="12" maxlength="256" autocomplete="new-password" required>
                <button type="submit" @disabled($workers->isEmpty() || $siteRequest->terms_approval_required)>@copy('pages.customer-portals.provision-submit')</button>
            </form>
        </div>
        <form class="card" method="post" action="{{ route('customer-requests.reject', $siteRequest->id) }}">
            @csrf
            <h2>@copy('pages.customer-portals.reject-title')</h2>
            <label for="review_note">@copy('pages.customer-portals.reject-reason')</label><textarea id="review_note" name="review_note" maxlength="2000"></textarea>
            <button type="submit" class="button-secondary">@copy('pages.customer-portals.reject-title')</button>
        </form>
        <div class="card">
            @include('aeris::customer.partials.cancel-action', [
                'label' => \MM\Aeris\Support\Copy::text('pages.customer-portals.request-cancel'),
                'description' => \MM\Aeris\Support\Copy::text('pages.customer-portals.request-cancel-confirm'),
                'dialogId' => 'cancel-request-'.$siteRequest->id,
                'action' => route('customer-requests.cancel', $siteRequest->id), 'method' => 'DELETE',
            ])
        </div>
    @endif
@endsection
