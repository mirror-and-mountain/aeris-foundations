@extends('aeris::layouts.app')
@section('title', 'Stripe')
@section('content')
    @include('aeris::settings.navigation', ['activeTab' => 'integrations'])
    <nav class="breadcrumb" aria-label="@copy('pages.organizations.show.breadcrumb')"><a href="{{ route('settings.integrations') }}">@copy('pages.integrations.index.text-integrations')</a> / <span aria-current="page">Stripe</span></nav>
    <h1>Stripe @include('aeris::guides.trigger', ['guide' => 'customer.stripe', 'title' => 'Stripe'])</h1>
    <p>Configure a Stripe secret key and webhook signing secret. Subscribe the endpoint below to checkout.session.completed, checkout.session.async_payment_succeeded, checkout.session.async_payment_failed and checkout.session.expired.</p>
    <p>Webhook URL: <code>{{ route('stripe.webhook') }}</code></p>
    <form class="card" method="post" action="{{ route('settings.integrations.stripe.update') }}">
        @csrf @method('PUT')
        <label for="secret_key">Secret key</label><input id="secret_key" name="secret_key" type="password" autocomplete="new-password" @if (filled($integration?->credentials['secret_key'] ?? null)) placeholder="@copy('pages.integrations.cloudflare.token-stored')" @endif>
        <label for="webhook_secret">Webhook signing secret</label><input id="webhook_secret" name="webhook_secret" type="password" autocomplete="new-password" @if (filled($integration?->credentials['webhook_secret'] ?? null)) placeholder="@copy('pages.integrations.cloudflare.token-stored')" @endif>
        <p>Leave a field blank to retain its current value. Key rotation requires access to an existing billing customer; switching Stripe accounts or test/live modes is blocked once billing accounts exist.</p>
        <button type="submit">Save Stripe settings</button>
    </form>
@endsection
