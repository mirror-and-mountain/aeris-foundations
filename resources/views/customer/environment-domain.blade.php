@extends($layout ?? 'aeris::layouts.customer')
@section('title', \MM\Aeris\Support\Copy::text('pages.customer-portals.domain-environment-title', ['environment' => ucfirst($environment->name)]))
@section('content')
    @php
        $parameters = [$organization->id, $site->id, $environment->id];
        $customerView = $customerView ?? true;
        $prepareRoute = $customerView ? 'customer.environment-domain.prepare' : 'organizations.sites.environments.address.prepare';
        $updateRoute = $customerView ? 'customer.environment-domain.update' : 'organizations.sites.environments.address';
        $reconcileRoute = $customerView ? 'customer.environment-domain.reconcile' : 'organizations.sites.environments.address.reconcile';
    @endphp
    @include('aeris::sites.partials.breadcrumb', ['breadcrumbLabel' => \MM\Aeris\Support\Copy::text('pages.organizations.show.breadcrumb'), 'breadcrumbPage' => \MM\Aeris\Support\Copy::text('pages.customer-portals.domain-environment-title', ['environment' => ucfirst($environment->name)])])
    <h1>@copy('pages.customer-portals.domain-environment-title', ['environment' => ucfirst($environment->name)])</h1>
    @if ($customerView)
        <p>@copy(($complimentarySite ?? false) ? 'pages.customer-portals.domain-complimentary' : ($included ? 'pages.customer-portals.domain-included' : 'pages.customer-portals.domain-not-included'))</p>
        @unless ($billingActive)<p class="notice">@copy('pages.customer-portals.domain-billing-inactive')</p>@endunless
    @endif
    <p>@copy('pages.customer-portals.domain-current-address'): {{ $environment->url }}</p>
    @if ($isOwner)
        <p><a href="{{ route($customerView ? 'customer.domains.index' : 'organizations.domains', $organization->id) }}">@copy('pages.organizations.domains.domains')</a></p>
    @else
        <p>@copy('pages.customer-portals.domain-owner-verifies')</p>
    @endif
    @if (! $canChangeAddress)
        <p class="notice">@copy('pages.organizations.domains.custom-domains-require-a-connected-cloudflare-account')</p>
    @elseif ($environment->worker_action_pending === 'address' && $environment->pending_url)
        <section class="card">
            <p>@copy('pages.customer-portals.domain-pending-address') {{ $environment->pending_url }}</p>
            <form method="post" action="{{ route($reconcileRoute, $parameters) }}">@csrf
                <button type="submit">@copy('pages.customer-portals.domain-reconcile')</button>
            </form>
        </section>
    @elseif ($environment->worker_action_pending === null && ! $environment->worker_deletion_pending)
        @if ($included && $billingActive && $resources->isEmpty() && $environment->status === 'ready')
            <form class="card" method="post" action="{{ route($prepareRoute, $parameters) }}">
                @csrf
                <p>@copy('pages.customer-portals.domain-prepare-help')</p>
                <input type="hidden" name="expected_url" value="{{ $environment->url }}">
                <label for="domain-url">@copy('pages.customer-portals.domain-choose')</label>
                <select id="domain-url" name="public_url" required>
                    <option value="">@copy('pages.customer-portals.domain-choose')</option>
                    @foreach ($domains as $domain)<option value="https://{{ $domain->hostname }}">{{ $domain->hostname }}</option>@endforeach
                </select>
                <button type="submit" @disabled($domains->isEmpty())>@copy('pages.customer-portals.domain-prepare')</button>
            </form>
        @endif
        @foreach ($resources as $resource)
            <section class="card">
                <h2>{{ $resource->domain->hostname }}</h2>
                @include('aeris::integrations.cloudflare.domain-connection', ['domain' => $resource->domain])
                @if ($included && $billingActive && $resource->state === 'recorded' && $environment->status === 'ready')
                    <form method="post" action="{{ route($prepareRoute, $parameters) }}">@csrf
                        <input type="hidden" name="expected_url" value="{{ $environment->url }}">
                        <input type="hidden" name="public_url" value="https://{{ $resource->domain->hostname }}">
                        <input type="hidden" name="action" value="check">
                        <button type="submit">@copy('pages.customer-portals.domain-check')</button>
                    </form>
                @endif
                @if (($addresses[$environment->url] ?? null) === 'vanity' && $resource->state === 'recorded')
                    <form method="post" action="{{ $customerView ? route('customer.environment-domain.destroy', [...$parameters, $resource->domain->id]) : route('organizations.domains.cloudflare.destroy', [$organization->id, $resource->domain->id]) }}">@csrf @method('DELETE')
                        <label for="remove-domain-{{ $resource->id }}">@copy('pages.customer-portals.domain-confirm-hostname')</label>
                        <input id="remove-domain-{{ $resource->id }}" name="confirmation" required autocomplete="off">
                        <button type="submit" class="button-secondary">@copy('pages.customer-portals.domain-remove-connection')</button>
                    </form>
                @endif
            </section>
        @endforeach
        @if ($environment->status === 'ready')
            <section class="card">
                <p>@copy('pages.customer-portals.domain-address-help')</p>
                @foreach ($addresses as $url => $kind)
                    @if ($url !== $environment->url && ($kind === 'vanity' || ($included && $billingActive)))
                        <form method="post" action="{{ route($updateRoute, $parameters) }}">@csrf @method('PUT')
                            <p>{{ $url }}</p>
                            <input type="hidden" name="expected_url" value="{{ $environment->url }}">
                            <input type="hidden" name="public_url" value="{{ $url }}">
                            <label for="confirm-address-{{ $loop->index }}">@copy('pages.customer-portals.domain-confirm-hostname')</label>
                            <input id="confirm-address-{{ $loop->index }}" name="confirmation" required autocomplete="off">
                            <button type="submit">@copy('pages.customer-portals.domain-switch')</button>
                        </form>
                    @endif
                @endforeach
            </section>
        @endif
    @endif
@endsection
