<?php

namespace MM\Aeris\CustomerPortal\Services;

use Closure;
use Illuminate\Support\Facades\Mail;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareEmail;

class CustomerMail
{
    /**
     * Send a customer message using its selected transport.
     *
     * @param  string  $text  Message body.
     * @param  Closure  $callback  Recipient and subject.
     * @return void
     */
    public function raw(#[\SensitiveParameter] string $text, Closure $callback): void
    {
        $mailer = app(CloudflareEmail::class)->customerMailer();
        if ($mailer !== null) {
            $mailer->raw($text, $callback);

            return;
        }

        Mail::raw($text, $callback);
    }
}
