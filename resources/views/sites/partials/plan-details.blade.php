@php
    $planRequest = $site->customerRequest;
    $planTerms = $planRequest?->plan_snapshot ?? [];
    $planCurrency = strtoupper((string) ($planTerms['currency'] ?? ''));
    $planPrice = is_int($planTerms['price'] ?? null) && in_array($planTerms['period'] ?? null, ['monthly', 'yearly'], true)
        ? \MM\Aeris\Support\Copy::text('pages.sites.show.plan-details.price-'.$planTerms['period'], ['amount' => trim($planCurrency.' '.number_format($planTerms['price'] / 100, 2))])
        : null;
    $planStatus = $planRequest?->billing_status;
    $planCancellable = ($customerView ?? false) && ($customerOwner ?? false) && $planRequest
        && $planRequest->cancellation_requested_at === null && $planRequest->stripe_subscription_id !== null
        && in_array($planStatus, ['active', 'payment_issue'], true);
@endphp
@if ($planRequest && $planTerms !== [])
    <section class="card" id="plan-details">
        <div class="card-header">
            <h2 id="plan-details-heading">@copy('pages.sites.show.plan-details.heading')</h2>
            @if ($planCancellable)
                @include('aeris::customer.partials.cancel-action', [
                    'label' => \MM\Aeris\Support\Copy::text('pages.sites.show.plan-details.cancel'),
                    'description' => \MM\Aeris\Support\Copy::text('pages.sites.show.plan-details.cancel-description'),
                    'action' => route('customer.billing.cancel', [$organization->id, $planRequest->id]),
                    'dialogId' => 'plan-cancel-heading',
                ])
            @endif
        </div>
        <div class="table-scroll">
            <table class="data-table" aria-labelledby="plan-details-heading">
                <tbody>
                    <tr><th scope="row">@copy('pages.sites.show.plan-details.plan')</th><td>{{ $planTerms['name'] ?? '—' }}</td></tr>
                    <tr><th scope="row">@copy('pages.sites.show.plan-details.price')</th><td>{{ $planPrice ?? '—' }}</td></tr>
                    <tr><th scope="row">@copy('pages.sites.show.plan-details.status')</th><td>{{ $planStatus && is_string(config('aeris-copy.pages.sites.show.plan-details.statuses.'.$planStatus)) ? \MM\Aeris\Support\Copy::text('pages.sites.show.plan-details.statuses.'.$planStatus) : '—' }}</td></tr>
                    @if ($planRequest->cancellation_requested_at)
                        <tr><th scope="row">@copy('pages.sites.show.plan-details.ends')</th><td>{{ $planRequest->cancellation_effective_at?->toFormattedDateString() ?? \MM\Aeris\Support\Copy::text('pages.sites.show.plan-details.cancellation-pending') }}</td></tr>
                    @elseif ($planRequest->billing_period_end)
                        <tr><th scope="row">@copy('pages.sites.show.plan-details.renews')</th><td>{{ $planRequest->billing_period_end->toFormattedDateString() }}</td></tr>
                    @endif
                    @foreach (($planTerms['environments'] ?? []) as $planEnvironment => $planSize)
                        <tr>
                            <th scope="row">{{ config('aeris-copy.pages.sites.show.content.environment-names.'.$planEnvironment, ucfirst($planEnvironment)) }}</th>
                            <td>{{ $planSize['name'] ?? '—' }}@if (in_array($planEnvironment, $planTerms['included_domains'] ?? [], true)) · @copy('pages.sites.show.plan-details.domain-included')@endif</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>
@endif
