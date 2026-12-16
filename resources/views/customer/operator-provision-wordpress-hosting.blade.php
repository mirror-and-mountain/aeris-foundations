@extends('aeris::layouts.app')
@section('title', \MM\Aeris\Support\Copy::text('pages.customer-portals.provision.title'))
@section('content')
    @php
        $planChoices = $plans->map(fn ($plan) => $plan->choice($environmentSizes))->all();
        $billing = old('billing', array_key_first($billingMethods));
    @endphp
    <nav class="breadcrumb" aria-label="@copy('pages.organizations.show.breadcrumb')"><a href="{{ route('customer-orders.index') }}">@copy('pages.customer-portals.orders')</a> / <span aria-current="page">@copy('pages.customer-portals.provision.title')</span></nav>
    <h1>@copy('pages.customer-portals.provision.title')</h1>
    <p class="mb-5 text-fg-muted">@copy('pages.customer-portals.provision.description')</p>
    @if ($organizations->isEmpty())
        <p class="notice">@copy('pages.customer-portals.provision.no-organizations')</p>
    @elseif ($plans->isEmpty())
        <p class="notice">@copy('pages.customer-portals.provision.no-plans') <a href="{{ route('customer-plans.index', \MM\Aeris\CustomerPortal\ServiceTypes\WordPressHosting::ID) }}">@copy('pages.customer-portals.provision.manage-plans')</a></p>
    @elseif ($billingMethods === [])
        <p class="notice">@copy('pages.customer-portals.provision.no-billing-methods')</p>
    @else
    <form class="card" method="post" action="{{ route('customer-services.wordpress-hosting.store') }}"
        x-data="customerPlanForm(@js($planChoices), @js(old('plan', '')), @js(old('period', '')), @js(old('title', '')), @js(old('slug', '')))" x-init="choosePlan()">
        @csrf
        <div class="grid gap-6 lg:grid-cols-2">
        <div x-data="{ billing: @js($billing) }">
            <h2>@copy('pages.customer-portals.provision.customer')</h2>
            <label for="organization">@copy('pages.customer-portals.request-organization')</label>
            <select id="organization" name="organization" required>
                <option value="">@copy('pages.customer-portals.provision.select-organization')</option>
                @foreach ($organizations as $organization)
                    <option value="{{ $organization->id }}" @selected(old('organization', $selectedOrganization) === $organization->id)>{{ $organization->name }}</option>
                @endforeach
            </select>

            <div class="form-section">
                <h2>@copy('pages.customer-portals.provision.plan')</h2>
                <label for="plan">@copy('pages.customer-portals.request-plan')</label>
                <select id="plan" name="plan" x-model="selected" x-on:change="choosePlan()" required>
                    <option value="">@copy('pages.customer-portals.request-select-plan')</option>
                    @foreach ($planChoices as $plan)
                        <option value="{{ $plan['id'] }}" @selected(old('plan') == $plan['id']) @disabled(! $plan['available'])>{{ $plan['name'] }}@if (! $plan['available']) — @copy('pages.customer-portals.request-plan-unavailable') @endif</option>
                    @endforeach
                </select>
                <label for="period">@copy('pages.customer-portals.request-period')</label>
                <select id="period" name="period" x-model="period" required>
                    <option value="">@copy('pages.customer-portals.request-select-plan')</option>
                    <option value="monthly" x-bind:hidden="!plan || plan.monthly === null" x-bind:disabled="!plan || plan.monthly === null">@copy('pages.customer-portals.request-monthly')</option>
                    <option value="yearly" x-bind:hidden="!plan || plan.yearly === null" x-bind:disabled="!plan || plan.yearly === null">@copy('pages.customer-portals.request-yearly')</option>
                </select>
            </div>

            <div class="form-section">
                <h2>@copy('pages.customer-portals.provision.site-information')</h2>
                <label for="title">@copy('pages.customer-portals.request-site-title')</label>
                <input id="title" name="title" maxlength="160" x-model="title" x-on:input="formatShortName()" required>
                <label for="slug">@copy('pages.customer-portals.request-site-slug')</label>
                <input id="slug" name="slug" maxlength="41" pattern="[a-z0-9][a-z0-9_-]*" x-model="slug" x-on:input="slugEdited = true" aria-describedby="short-name-help" required>
                <small id="short-name-help">@copy('pages.customer-portals.request-short-name-help')</small>
            </div>

            <fieldset class="form-section">
                <legend class="mb-0"><h2 class="m-0">@copy('pages.customer-portals.provision.billing')</h2></legend>
                @foreach ($billingMethods as $method => $label)
                    <label class="flex items-start gap-2 font-normal">
                        <input type="radio" name="billing" value="{{ $method }}" x-model="billing" required>
                        <span><span class="font-semibold">{{ $label }}</span><br><small>@copy('pages.customer-portals.provision.billing-help.'.$method)</small></span>
                    </label>
                @endforeach
            </fieldset>

            <div class="form-section" x-show="billing !== 'checkout_link'">
                <h2>@copy('pages.customer-portals.provision.administrator')</h2>
                <p class="text-fg-muted">@copy('pages.customer-portals.provision.administrator-help')</p>
                <label for="admin_user">@copy('pages.customer-portals.request-admin-user')</label>
                <input id="admin_user" name="admin_user" maxlength="60" value="{{ old('admin_user') }}" autocomplete="off" x-bind:required="billing !== 'checkout_link'" x-bind:disabled="billing === 'checkout_link'">
                <label for="admin_email">@copy('pages.customer-portals.request-admin-email')</label>
                <input id="admin_email" name="admin_email" type="email" maxlength="254" value="{{ old('admin_email') }}" autocomplete="off" x-bind:required="billing !== 'checkout_link'" x-bind:disabled="billing === 'checkout_link'">
                <label for="password">@copy('pages.customer-portals.request-password')</label>
                <input id="password" name="password" type="password" minlength="12" maxlength="256" autocomplete="new-password" x-bind:required="billing !== 'checkout_link'" x-bind:disabled="billing === 'checkout_link'">
                <label for="password_confirmation">@copy('pages.customer-portals.request-password-confirmation')</label>
                <input id="password_confirmation" name="password_confirmation" type="password" minlength="12" maxlength="256" autocomplete="new-password" x-bind:required="billing !== 'checkout_link'" x-bind:disabled="billing === 'checkout_link'">
            </div>

            <div class="form-actions">
                <button type="submit">
                    <span x-show="billing !== 'checkout_link'">@copy('pages.customer-portals.provision.submit')</span>
                    <span x-cloak x-show="billing === 'checkout_link'">@copy('pages.customer-portals.provision.submit-offer')</span>
                </button>
            </div>
        </div>
        @include('aeris::customer.partials.plan-summary')
        </div>
    </form>
    @endif
@endsection
