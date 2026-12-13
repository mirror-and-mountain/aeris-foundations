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
}
