<?php

namespace MM\Aeris\Alerts;

use MM\Aeris\Features\Features;
use MM\Aeris\Support\Copy;

enum AlertCategory: string
{
    case Users = 'users';
    case Customers = 'customers';
    case Organization = 'organization';
    case Environments = 'environments';
    case Operations = 'operations';
    case Availability = 'availability';
    case Infrastructure = 'infrastructure';
    case Billing = 'billing';

    /**
     * Check whether the category covers hosted sites and their environments.
     *
     * @return bool
     */
    public function site(): bool
    {
        return in_array($this, [self::Environments, self::Operations, self::Availability], true);
    }

    /**
     * Check whether the category can currently be shown and selected; site and infrastructure categories need Web Hosting.
     *
     * @return bool
     */
    public function available(): bool
    {
        return (! $this->site() && $this !== self::Infrastructure) || app(Features::class)->enabled('aeris.web-hosting');
    }

    /**
     * Resolve the host-customisable category heading.
     *
     * @return string
     */
    public function label(): string
    {
        return Copy::text('pages.alerts.categories.'.$this->value.'.title');
    }

    /**
     * Resolve the host-customisable category description.
     *
     * @return string
     */
    public function description(): string
    {
        return Copy::text('pages.alerts.categories.'.$this->value.'.description');
    }
}
