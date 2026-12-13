<h3><a href="{{ route('settings.integrations.stripe') }}">Stripe</a></h3>
<p>{{ $integration?->connected() ? 'Connected' : 'Not connected' }}</p>
