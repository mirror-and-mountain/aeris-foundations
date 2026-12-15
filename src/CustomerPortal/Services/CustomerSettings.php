<?php

namespace MM\Aeris\CustomerPortal\Services;

use MM\Aeris\CustomerPortal\ServiceTypes\WordPressHosting;
use MM\Aeris\Features\Features;
use MM\Aeris\Features\FeatureSettings;

class CustomerSettings
{
    /**
     * Read declared Customer Services settings shared by every service.
     *
     * @return array<string, mixed>
     */
    public function values(): array
    {
        return app(FeatureSettings::class)->values(app(Features::class)->get('aeris.customer-services'));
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

    /**
     * Read one service type's operator settings.
     *
     * @param  string  $serviceType  Registered service type identifier.
     * @return array<string, mixed>
     */
    public function serviceValues(string $serviceType): array
    {
        $type = app(Features::class)->serviceType($serviceType);

        return $type === null ? [] : app(FeatureSettings::class)->serviceValues($type);
    }

    /**
     * Days a stopped WordPress site is kept after cancellation or nonpayment before deletion.
     *
     * @return int
     */
    public function retentionDays(): int
    {
        return (int) ($this->serviceValues(WordPressHosting::ID)['retention_days'] ?? 30);
    }
}
