<h3><a href="{{ route('settings.integrations.stripe') }}">Stripe</a></h3>
@include('aeris::integrations.connection-status', ['connected' => app(\MM\Aeris\CustomerPortal\Services\Stripe::class)->configured()])
