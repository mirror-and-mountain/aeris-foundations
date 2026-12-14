<?php

namespace MM\Aeris\CustomerPortal\Services;

use RuntimeException;

class StripeRequestFailed extends RuntimeException
{
    /**
     * Describe a Stripe API response that did not confirm the operation.
     *
     * @param  string  $message  Caller-safe generic message.
     * @param  int  $status  HTTP status Stripe returned.
     * @param  string|null  $stripeCode  Stripe error code, if any.
     * @param  string|null  $stripeMessage  Stripe's operator-facing error message, if any.
     * @return void
     */
    public function __construct(string $message, public readonly int $status, public readonly ?string $stripeCode = null, public readonly ?string $stripeMessage = null)
    {
        parent::__construct($message);
    }

    /**
     * Whether Stripe definitively refused the request, so repeating it unchanged cannot succeed.
     *
     * @return bool
     */
    public function rejected(): bool
    {
        return in_array($this->status, [400, 401, 402, 403, 404], true);
    }

    /**
     * Summarise Stripe's reason for operators.
     *
     * @return string
     */
    public function summary(): string
    {
        $detail = trim(($this->stripeCode ? $this->stripeCode.': ' : '').($this->stripeMessage ?? ''));

        return mb_substr('Stripe HTTP '.$this->status.($detail !== '' ? ' — '.$detail : ''), 0, 500);
    }
}
