<?php

namespace MM\Aeris\CustomerPortal\Services;

use MM\Aeris\Portal\Services\LocalAuditLog;
use Throwable;

class StripeLog
{
    /**
     * Record a Stripe API call without request bodies, credentials or customer data.
     *
     * @param  string  $method  HTTP method.
     * @param  string  $path  Stripe API path, including object identifiers.
     * @param  int|null  $status  HTTP status, or null when Stripe could not be reached.
     * @param  string|null  $requestId  Stripe request identifier for dashboard lookups.
     * @param  string|null  $error  Stripe error code or message when the call failed.
     * @return void
     */
    public static function request(string $method, string $path, ?int $status, ?string $requestId = null, ?string $error = null): void
    {
        $failed = $status === null || $status >= 400;
        self::record('Stripe '.$method.' '.$path.' — '.($status ?? 'unreachable'), [
            'stripe_event' => 'request', 'method' => $method, 'path' => $path, 'status' => $status,
            'request_id' => $requestId, 'error' => $error,
        ], $failed);
    }

    /**
     * Record a verified webhook delivery and its outcome.
     *
     * @param  string  $type  Stripe event type.
     * @param  string  $eventId  Stripe event identifier.
     * @param  string  $outcome  processed, ignored, duplicate or failed.
     * @return void
     */
    public static function webhook(string $type, string $eventId, string $outcome): void
    {
        self::record('Stripe webhook '.$type.' — '.$outcome,
            ['stripe_event' => 'webhook', 'type' => $type, 'event_id' => $eventId, 'outcome' => $outcome], $outcome === 'failed');
    }

    /**
     * Record an operator-requested subscription sync that could not be completed.
     *
     * @param  string  $subscriptionId  Stripe subscription identifier.
     * @param  string  $error  Non-secret failure summary.
     * @return void
     */
    public static function syncFailed(string $subscriptionId, string $error): void
    {
        self::record('Stripe subscription sync '.$subscriptionId.' — failed', [
            'stripe_event' => 'sync', 'subscription' => $subscriptionId, 'error' => $error,
        ], true);
    }

    /**
     * Write to the administrator-only Stripe channel, never interrupting billing.
     *
     * @param  string  $message  Summary line.
     * @param  array<string, mixed>  $context  Structured, non-secret metadata.
     * @param  bool  $warning  Whether the entry represents a failure.
     * @return void
     */
    private static function record(string $message, array $context, bool $warning): void
    {
        try {
            LocalAuditLog::write('aeris-stripe', $message, $context, $warning);
        } catch (Throwable) {
            error_log('Aeris Stripe audit could not be written. Check the aeris-stripe channel and storage permissions.');
        }
    }
}
