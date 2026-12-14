<h2>@copy('pages.customer-portals.site-requests')</h2>
<p class="mb-5 text-fg-muted">@copy('pages.customer-portals.requests-description')</p>
@if ($mode === 'request')
    <a class="button" href="{{ route('customer.requests.create', $organization->id) }}">@copy('pages.customer-portals.requests-new')</a>
@endif
<form method="get" action="{{ route('customer.organizations.requests', $organization->id) }}" class="card filter-bar">
    <div>
        <label for="request-search">@copy('pages.customer-portals.requests-search')</label>
        <input id="request-search" type="search" name="q" maxlength="100" value="{{ $requestSearch }}" placeholder="@copy('pages.customer-portals.orders-search-placeholder')">
    </div>
    <div>
        <label for="request-status">@copy('pages.customer-portals.status')</label>
        <select id="request-status" name="status">
            <option value="all" @selected($requestStatus === 'all')>@copy('pages.customer-portals.requests-all')</option>
            @foreach ($requestStatuses as $status)
                <option value="{{ $status }}" @selected($requestStatus === $status)>@copy('pages.customer-portals.request-statuses.'.$status)</option>
            @endforeach
        </select>
    </div>
    <button type="submit">@copy('pages.customer-portals.requests-filter')</button>
</form>
<div class="card table-scroll">
    <table class="data-table">
        <thead><tr><th scope="col">@copy('pages.customer-portals.site')</th><th scope="col">@copy('pages.customer-portals.request-plan')</th><th scope="col">@copy('pages.customer-portals.status')</th><th scope="col">@copy('pages.customer-portals.actions')</th></tr></thead>
        <tbody>
            @forelse ($requests as $siteRequest)
                <tr>
                    <td>@if ($siteRequest->site_id && $sites->contains('id', $siteRequest->site_id))<a href="{{ route('customer.sites.show', [$organization->id, $siteRequest->site_id]) }}">{{ $siteRequest->title }}</a>@else {{ $siteRequest->title }} @endif</td>
                    <td>
                        {{ $siteRequest->plan_snapshot['name'] }}
                        @if ($siteRequest->terms_approval_required && $siteRequest->status === 'pending')
                            <p>@copy('pages.customer-portals.request-terms-review')</p>
                            <p>{{ $siteRequest->plan_snapshot['currency'] }} {{ number_format($siteRequest->plan_snapshot['price']) }} @copy('pages.customer-portals.minor-units') / {{ $siteRequest->plan_snapshot['period'] }}</p>
                            <ul>
                                @foreach ($siteRequest->plan_snapshot['environments'] as $name => $size)
                                    @php($totals = \MM\Aeris\Sites\Services\ResourcePlans::total([$size['allocation']]))
                                    <li>{{ ucfirst($name) }}: {{ $size['name'] }} —
                                        @copy('pages.infrastructure.cpu'): {{ $totals['cpu_millis'] }},
                                        @copy('pages.infrastructure.memory'): {{ $totals['memory_mb'] }},
                                        @copy('pages.infrastructure.storage'): {{ $size['allocation']['disk_mb'] ?: \MM\Aeris\Support\Copy::text('pages.infrastructure.no-disk-quota') }}
                                        @if (app(\MM\Aeris\CustomerPortal\Services\CustomerDomainEntitlements::class)->included($siteRequest->plan_snapshot, $name))
                                            — @copy('pages.customer-portals.plan-domain-summary')
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                            <form method="post" action="{{ route('customer.requests.accept-terms', [$organization->id, $siteRequest->id]) }}">
                                @csrf
                                <input type="hidden" name="terms_token" value="{{ $siteRequest->termsToken() }}">
                                <button type="submit">@copy('pages.customer-portals.request-terms-approve')</button>
                            </form>
                        @endif
                    </td>
                    <td><span class="status">{{ str_replace('_', ' ', $siteRequest->status) }}</span></td>
                    <td class="py-1 align-middle">
                        @if ($siteRequest->status === 'pending' && $siteRequest->site_id === null)
                            @include('aeris::customer.partials.cancel-action', [
                                'label' => \MM\Aeris\Support\Copy::text('pages.customer-portals.request-cancel'),
                                'description' => \MM\Aeris\Support\Copy::text('pages.customer-portals.request-cancel-confirm'),
                                'dialogId' => 'cancel-request-'.$siteRequest->id,
                                'action' => route('customer.requests.cancel', [$organization->id, $siteRequest->id]), 'method' => 'DELETE',
                            ])
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="4">@copy('pages.customer-portals.requests-filter-empty')</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
