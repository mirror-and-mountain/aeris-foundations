@extends('aeris::layouts.app')
@section('title', $plan->archived_at ? 'Archived plan' : ($plan->exists ? 'Edit plan' : 'Create plan'))
@section('content')
    <h1>{{ $plan->archived_at ? 'Archived plan' : ($plan->exists ? 'Edit plan' : 'Create plan') }}</h1>
    <p>Choose at least one environment and its configured size. Prices are integer minor units, such as cents. Check worker budgets before offering a plan.</p>
    @if ($plan->archived_at)<p class="notice">This plan is archived and cannot be changed.</p>@endif
    @unless ($plan->archived_at)
        <p>@copy('pages.customer-portals.plan-stripe-intro')</p>
        @unless ($stripeAvailable)<p class="notice">@copy('pages.customer-portals.plan-stripe-unavailable')</p>@endunless
    @endunless
    <form class="card" method="post" action="{{ $plan->exists ? route('customer-plans.update', $plan->id) : route('customer-plans.store') }}">
        @csrf
        @if ($plan->exists) @method('PUT') @endif
        <fieldset @disabled($plan->archived_at)>
        <label for="name">Name</label><input id="name" name="name" maxlength="100" value="{{ old('name', $plan->name) }}" required>
        <label for="currency">Currency (ISO code)</label><input id="currency" name="currency" maxlength="3" value="{{ old('currency', $plan->currency ?? 'USD') }}" required>
        <label for="monthly_price">Monthly price in minor units</label><input id="monthly_price" name="monthly_price" type="number" min="1" value="{{ old('monthly_price', $plan->monthly_price) }}">
        <label for="yearly_price">Yearly price in minor units</label><input id="yearly_price" name="yearly_price" type="number" min="1" value="{{ old('yearly_price', $plan->yearly_price) }}">
        @foreach ($environments as $environment)
            <div x-data="{ size: @js(old('environments.'.$environment, $plan->environments[$environment] ?? '')), domainEnabled: @js((string) old('domain_enabled.'.$environment, in_array($environment, $plan->included_domains ?? [], true) ? '1' : '0')) }">
            <label for="size-{{ $environment }}">{{ ucfirst($environment) }} size</label>
            <select id="size-{{ $environment }}" name="environments[{{ $environment }}]" x-model="size" x-on:change="if (!size) domainEnabled = '0'">
                <option value="">Not included</option>
                @foreach ($sizes[$environment] as $size)
                    <option value="{{ $size['id'] }}" @selected(old('environments.'.$environment, $plan->environments[$environment] ?? '') === $size['id'])>{{ $size['name'] }} — {{ $size['cpu_millis'] }} millicores, {{ $size['memory_mb'] }} MiB, {{ $size['disk_mb'] }} MiB disk</option>
                @endforeach
            </select>
            <div x-cloak x-show="size">
                <label for="domain-enabled-{{ $environment }}">@copy('pages.customer-portals.plan-domain-included', ['environment' => $environment])</label>
                <select id="domain-enabled-{{ $environment }}" name="domain_enabled[{{ $environment }}]" x-model="domainEnabled" :disabled="!size">
                    <option value="0">No</option>
                    <option value="1">Yes</option>
                </select>
            </div>
            </div>
        @endforeach
        <p>@copy('pages.customer-portals.plan-domain-pricing-help')</p>
        <input type="hidden" name="enabled" value="0">
        <label class="checkbox-label"><input type="checkbox" name="enabled" value="1" @checked(old('enabled', $plan->enabled))> Enabled</label>
        @unless ($plan->archived_at)<button type="submit" @disabled(! $stripeAvailable)>Save plan</button>@endunless
        </fieldset>
    </form>
@endsection
