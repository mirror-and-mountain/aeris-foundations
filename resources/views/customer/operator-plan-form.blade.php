@extends('aeris::layouts.app')
@php
    $heading = \MM\Aeris\Support\Copy::text($plan->archived_at ? 'pages.services.plans.archived' : ($plan->exists ? 'pages.services.plans.edit' : 'pages.services.plans.create'), ['plan' => $serviceType->planTitle]);
@endphp
@section('title', $heading)
@section('content')
    <nav class="breadcrumb" aria-label="@copy('pages.organizations.show.breadcrumb')"><a href="{{ route('customer-plans.index', $serviceType->id) }}">{{ $serviceType->plansTitle }}</a> / <span aria-current="page">{{ $plan->exists ? $plan->name : $heading }}</span></nav>
    <h1>{{ $heading }} @if ($serviceType->id === 'wordpress-hosting') @include('aeris::guides.trigger', ['guide' => 'customer.wordpress-hosting-plan', 'title' => $heading]) @endif</h1>
    @if ($plan->archived_at)<p class="notice">@copy('pages.services.plans.archived-notice')</p>@endif
    @unless ($plan->archived_at)
        <p>@copy('pages.customer-portals.plan-stripe-intro')</p>
        @unless ($stripeAvailable)<p class="notice">@copy('pages.customer-portals.plan-stripe-unavailable')</p>@endunless
    @endunless
    <form class="card" method="post" action="{{ $plan->exists ? route('customer-plans.update', $plan->id) : route('customer-plans.store', $serviceType->id) }}">
        @csrf
        @if ($plan->exists) @method('PUT') @endif
        <fieldset class="mt-0" @disabled($plan->archived_at)>
        <label class="mt-0" for="name">@copy('pages.services.plans.name')</label>
        <input id="name" name="name" maxlength="100" value="{{ old('name', $serviceType->baseName($plan->name)) }}" aria-describedby="name-help" required>
        <p id="name-help" class="muted">@copy('pages.services.plans.name-help', ['prefix' => $serviceType->prefix])</p>
        <p>@copy('pages.services.plans.currency'): {{ $instanceCurrency }}</p>
        <input type="hidden" name="currency" value="{{ $instanceCurrency }}">
        @php
            $currencyChanged = old('currency') !== null && old('currency') !== $instanceCurrency;
            $reprice = $currencyChanged || ($plan->exists && $plan->currency !== $instanceCurrency);
        @endphp
        @if ($reprice)<p class="notice">@copy('pages.instance-currency.plan-reprice')</p>@endif
        <label for="monthly_price">@copy('pages.services.plans.monthly-price')</label><input id="monthly_price" name="monthly_price" type="number" min="1" value="{{ $currencyChanged ? null : old('monthly_price', $reprice ? null : $plan->monthly_price) }}">
        <label for="yearly_price">@copy('pages.services.plans.yearly-price')</label><input id="yearly_price" name="yearly_price" type="number" min="1" value="{{ $currencyChanged ? null : old('yearly_price', $reprice ? null : $plan->yearly_price) }}">
        @include($serviceType->planForm)
        <input type="hidden" name="enabled" value="0">
        <label class="checkbox-label"><input type="checkbox" name="enabled" value="1" @checked(old('enabled', $plan->enabled))> @copy('pages.services.plans.enabled')</label>
        @unless ($plan->archived_at)<button type="submit" @disabled(! $stripeAvailable)>@copy('pages.services.plans.save')</button>@endunless
        </fieldset>
    </form>
@endsection
