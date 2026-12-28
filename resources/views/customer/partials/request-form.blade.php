@php
    $retry = $retry ?? null;
    $retryLocation = $retry->siteRequest->plan_snapshot['location']['id'] ?? null;
    $planChoices = $plans->map(function ($plan) use ($environmentSizes, $retry, $retryLocation) {
        $choice = $plan->choice($environmentSizes);
        $token = null;
        if (isset($retry) && $choice['available']) {
            try {
                $token = $plan->checkoutTermsToken($plan->snapshot($retryLocation));
            } catch (\Illuminate\Validation\ValidationException) {
            }
        }
        return $choice + ['terms_token' => $token];
    })->all();
@endphp
@php
    $paymentMethods = $paymentMethods ?? ['subscription'];
    $selectedPaymentMethod = old('payment_method', in_array($retry->siteRequest->subscription->payment_method ?? null, $paymentMethods, true) ? $retry->siteRequest->subscription->payment_method : $paymentMethods[0]);
@endphp
<form class="card" method="post" action="{{ route('customer.checkout.store', $organization->id) }}"
    x-data="customerPlanForm(@js($planChoices), @js(old('plan', $retry->siteRequest->portal_plan_id ?? '')), @js(old('period', $retry->siteRequest->plan_snapshot['period'] ?? '')), @js(old('title', $retry->siteRequest->title ?? '')), @js(old('slug', $retry->siteRequest->slug ?? '')), @js(old('location', $retryLocation ?? '')), @js(old('application', $retry->siteRequest->application ?? '')))" x-init="choosePlan()">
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
    @include('aeris::customer.partials.application-select')
    @include('aeris::customer.partials.location-select')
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
    <div class="form-actions">
        <button type="submit" @disabled($plans->isEmpty())>
            <span x-show="paymentMethod !== 'invoice'">@copy('pages.customer-portals.continue-checkout')</span>
            <span x-cloak x-show="paymentMethod === 'invoice'">@copy('pages.customer-portals.place-invoice-order')</span>
        </button>
    </div>
    </div>
    @include('aeris::customer.partials.plan-summary')
    </div>
</form>
