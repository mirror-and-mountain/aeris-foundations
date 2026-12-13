@extends('aeris::layouts.app')
@section('title', $plan->exists ? 'Edit plan' : 'Create plan')
@section('content')
    <h1>{{ $plan->exists ? 'Edit plan' : 'Create plan' }}</h1>
    <p>Choose at least one environment and its configured size. Prices are integer minor units, such as cents. Check worker budgets before offering a plan.</p>
    <form class="card" method="post" action="{{ $plan->exists ? route('customer-plans.update', $plan->id) : route('customer-plans.store') }}">
        @csrf
        @if ($plan->exists) @method('PUT') @endif
        <label for="name">Name</label><input id="name" name="name" maxlength="100" value="{{ old('name', $plan->name) }}" required>
        <label for="currency">Currency (ISO code)</label><input id="currency" name="currency" maxlength="3" value="{{ old('currency', $plan->currency ?? 'USD') }}" required>
        <label for="monthly_price">Monthly price in minor units</label><input id="monthly_price" name="monthly_price" type="number" min="1" value="{{ old('monthly_price', $plan->monthly_price) }}">
        <label for="yearly_price">Yearly price in minor units</label><input id="yearly_price" name="yearly_price" type="number" min="1" value="{{ old('yearly_price', $plan->yearly_price) }}">
        @foreach ($environments as $environment)
            <label for="size-{{ $environment }}">{{ ucfirst($environment) }} size</label>
            <select id="size-{{ $environment }}" name="environments[{{ $environment }}]">
                <option value="">Not included</option>
                @foreach ($sizes[$environment] as $size)
                    <option value="{{ $size['id'] }}" @selected(old('environments.'.$environment, $plan->environments[$environment] ?? '') === $size['id'])>{{ $size['name'] }} — {{ $size['cpu_millis'] }} millicores, {{ $size['memory_mb'] }} MiB, {{ $size['disk_mb'] }} MiB disk</option>
                @endforeach
            </select>
        @endforeach
        <input type="hidden" name="enabled" value="0">
        <label class="checkbox-label"><input type="checkbox" name="enabled" value="1" @checked(old('enabled', $plan->enabled))> Enabled</label>
        <button type="submit">Save plan</button>
    </form>
@endsection
