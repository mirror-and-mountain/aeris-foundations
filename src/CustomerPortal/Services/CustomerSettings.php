<?php

namespace MM\Aeris\CustomerPortal\Services;

use MM\Aeris\Features\Features;
use MM\Aeris\Features\FeatureSettings;

class CustomerSettings
{
    /**
     * Read declared customer portal settings.
     *
     * @return array<string, mixed>
     */
    public function values(): array
    {
        return app(FeatureSettings::class)->values(app(Features::class)->get('aeris.customer-portals'));
    }

    /**
     * List the payment methods customers may choose when ordering a site.
     *
     * @return array<int, string> Enabled methods: subscription and/or invoice.
     */
    public function paymentMethods(): array
    {
        $values = $this->values();

        return array_values(array_filter(['subscription', 'invoice'],
            fn (string $method): bool => filter_var($values['allow_pay_by_'.$method] ?? false, FILTER_VALIDATE_BOOL)));
    }
}
