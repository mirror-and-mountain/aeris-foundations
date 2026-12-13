<?php

namespace MM\Aeris\Features;

use Closure;

final readonly class Integration
{
    /**
     * Declare a provider without placing provider logic in the shared record.
     *
     * @param  string  $provider  Unique provider identifier.
     * @param  string  $title  Display name.
     * @param  string  $view  Namespaced integration-directory content view.
     * @param  Closure  $connected  Boolean predicate receiving the saved integration.
     * @return void
     */
    public function __construct(
        public string $provider,
        public string $title,
        public string $view,
        public Closure $connected,
    ) {}
}
