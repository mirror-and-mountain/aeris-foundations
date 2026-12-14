<?php

namespace MM\Aeris\CustomerPortal\Services;

use Closure;
use MM\Aeris\Portal\Services\PortalMail;

class CustomerMail
{
    /**
     * Send a customer message through the customer mailer selected in Mail settings.
     *
     * @param  string  $text  Message body.
     * @param  Closure  $callback  Recipient and subject.
     * @return void
     */
    public function raw(#[\SensitiveParameter] string $text, Closure $callback): void
    {
        app(PortalMail::class)->raw('customer', $text, $callback);
    }
}
