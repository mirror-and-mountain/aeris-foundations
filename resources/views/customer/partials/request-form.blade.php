@php
    $retry = $retry ?? null;
    $planChoices = $plans->map(function ($plan) use ($environmentSizes, $retry) {
        $environments = [];
        foreach ($plan->environments as $environment => $id) {
            $size = collect($environmentSizes[$environment] ?? [])->firstWhere('id', $id);
            $environments[] = [
                'name' => ucfirst($environment), 'size' => $size['name'] ?? null,
                'cpu_millis' => $size['cpu_millis'] ?? null, 'memory_mb' => $size['memory_mb'] ?? null,
                'disk_mb' => $size['disk_mb'] ?? null,
                'domain_included' => in_array($environment, $plan->included_domains ?? [], true),
            ];
        }
        $available = ! collect($environments)->contains(fn ($environment) => $environment['size'] === null);
        return ['id' => $plan->id, 'name' => $plan->name, 'currency' => $plan->currency,
            'monthly' => $plan->monthly_price, 'yearly' => $plan->yearly_price, 'environments' => $environments,
            'available' => $available, 'terms_token' => isset($retry) && $available ? $plan->checkoutTermsToken($plan->snapshot()) : null];
    })->all();
@endphp
@php
    $paymentMethods = $paymentMethods ?? ['subscription'];
    $selectedPaymentMethod = old('payment_method', in_array($retry->siteRequest->subscription->payment_method ?? null, $paymentMethods, true) ? $retry->siteRequest->subscription->payment_method : $paymentMethods[0]);
@endphp
<form class="card" method="post" action="{{ route('customer.checkout.store', $organization->id) }}"
    x-data="customerPlanForm(@js($planChoices), @js(old('plan', $retry->siteRequest->portal_plan_id ?? '')), @js(old('period', $retry->siteRequest->plan_snapshot['period'] ?? '')), @js(old('title', $retry->siteRequest->title ?? '')), @js(old('slug', $retry->siteRequest->slug ?? '')))" x-init="choosePlan()">
    @csrf
    @isset($retry)
        <input type="hidden" name="retry_of_purchase_id" value="{{ $retry->id }}">
        <input type="hidden" name="retry_terms_token" x-bind:value="plan?.terms_token || ''">
    @endisset
    <h2>@copy('pages.customer-portals.purchase-site')</h2>
    <div class="grid gap-6 lg:grid-cols-2">
    <div x-data="{ paymentMethod: @js($selectedPaymentMethod) }">
    <label for="plan">@copy('pages.customer-portals.request-plan')</label>
    <select id="plan" name="plan" x-model="selected" x-on:change="choosePlan()" required>
        <option value="">@copy('pages.customer-portals.request-select-plan')</option>
        @foreach ($planChoices as $plan)
            <option value="{{ $plan['id'] }}" @selected(old('plan', $retry->siteRequest->portal_plan_id ?? null) == $plan['id']) @disabled(! $plan['available'])>{{ $plan['name'] }}@if (! $plan['available']) — @copy('pages.customer-portals.request-plan-unavailable') @endif</option>
        @endforeach
    </select>
    <label for="period">@copy('pages.customer-portals.request-period')</label>
    <select id="period" name="period" x-model="period" required>
        <option value="">@copy('pages.customer-portals.request-select-plan')</option>
        <option value="monthly" @selected(old('period') === 'monthly') x-bind:hidden="!plan || plan.monthly === null" x-bind:disabled="!plan || plan.monthly === null">@copy('pages.customer-portals.request-monthly')</option>
        <option value="yearly" @selected(old('period') === 'yearly') x-bind:hidden="!plan || plan.yearly === null" x-bind:disabled="!plan || plan.yearly === null">@copy('pages.customer-portals.request-yearly')</option>
    </select>
    <label for="title">@copy('pages.customer-portals.request-site-title')</label>
    <input id="title" name="title" maxlength="160" value="{{ old('title', $retry->siteRequest->title ?? '') }}" x-model="title" x-on:input="formatShortName()" @isset($retry) readonly @endisset required>
    <label for="slug">@copy('pages.customer-portals.request-site-slug')</label>
    <input id="slug" name="slug" maxlength="41" pattern="[a-z0-9][a-z0-9_-]*" value="{{ old('slug', $retry->siteRequest->slug ?? '') }}" x-model="slug" x-on:input="slugEdited = true" aria-describedby="short-name-help" @isset($retry) readonly @endisset required>
    <small id="short-name-help">@copy('pages.customer-portals.request-short-name-help')</small>
    @if (count($paymentMethods) > 1)
        <fieldset>
            <legend>@copy('pages.customer-portals.payment-method')</legend>
            @foreach ($paymentMethods as $method)
                <label class="flex items-start gap-2 font-normal">
                    <input type="radio" name="payment_method" value="{{ $method }}" x-model="paymentMethod" required>
                    <span><span class="font-semibold">@copy('pages.customer-portals.payment-methods.'.$method)</span><br><small>@copy('pages.customer-portals.payment-method-help.'.$method)</small></span>
                </label>
            @endforeach
        </fieldset>
    @else
        <input type="hidden" name="payment_method" value="{{ $paymentMethods[0] }}">
        <p>@copy('pages.customer-portals.payment-method-help.'.$paymentMethods[0])</p>
    @endif
    <p>@copy('pages.customer-portals.purchase-setup-help')</p>
    <button type="submit" @disabled($plans->isEmpty())>
        <span x-show="paymentMethod !== 'invoice'">@copy('pages.customer-portals.continue-checkout')</span>
        <span x-cloak x-show="paymentMethod === 'invoice'">@copy('pages.customer-portals.place-invoice-order')</span>
    </button>
    </div>
    <aside class="rounded-card border border-line bg-surface-muted p-5" aria-labelledby="selected-plan-heading" aria-live="polite">
        <h3 id="selected-plan-heading">@copy('pages.customer-portals.request-plan-summary')</h3>
        <p x-show="!plan">@copy('pages.customer-portals.request-plan-summary-empty')</p>
        <div x-cloak x-show="plan">
            <p class="font-semibold" x-text="plan?.name"></p>
            <p class="text-fg-muted"><span x-text="price"></span> <span x-text="period"></span></p>
            <h4 class="mt-4 text-sm font-semibold">@copy('pages.customer-portals.request-environments')</h4>
            <ul class="space-y-4">
                <template x-for="environment in (plan?.environments || [])" x-bind:key="environment.name">
                    <li>
                        <p class="font-semibold"><span x-text="environment.name"></span>: <span x-text="environment.size"></span></p>
                        <p x-show="environment.domain_included" class="text-sm">@copy('pages.customer-portals.plan-domain-summary')</p>
                        <dl class="grid grid-cols-1 gap-2 text-sm text-fg-muted sm:grid-cols-3">
                            <div><dt>@copy('pages.infrastructure.cpu')</dt><dd x-text="environment.cpu_millis"></dd></div>
                            <div><dt>@copy('pages.infrastructure.memory')</dt><dd x-text="environment.memory_mb"></dd></div>
                            <div><dt>@copy('pages.infrastructure.storage')</dt><dd x-text="environment.disk_mb === 0 ? @js(\MM\Aeris\Support\Copy::text('pages.infrastructure.no-disk-quota')) : environment.disk_mb"></dd></div>
                        </dl>
                    </li>
                </template>
            </ul>
        </div>
    </aside>
    </div>
</form>
