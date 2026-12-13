<?php

namespace MM\Aeris\Sites\Services;

use MM\Aeris\Sites\Models\Site;
use RuntimeException;
use Throwable;

class SiteProvisioningFailed extends RuntimeException
{
    /**
     * Describe a retained site reservation whose outcome needs inspection.
     *
     * @param  Site  $site  Retained site.
     * @param  bool  $routing  Whether worker provisioning was confirmed but routing was not.
     * @param  string  $message  Safe operator-facing message.
     * @param  Throwable|null  $previous  Underlying failure.
     * @return void
     */
    public function __construct(public readonly Site $site, public readonly bool $routing, string $message, ?Throwable $previous = null)
    {
        parent::__construct($message, previous: $previous);
    }
}
