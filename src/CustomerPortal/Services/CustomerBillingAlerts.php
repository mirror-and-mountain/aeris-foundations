<?php

namespace MM\Aeris\CustomerPortal\Services;

use Illuminate\Support\Carbon;
use MM\Aeris\Alerts\AlertType;
use MM\Aeris\Alerts\Services\AlertEvents;
use MM\Aeris\CustomerPortal\Models\ServiceSubscription;

/**
 * Subscription lifecycle notifications sent by Aeris.
 *
 * Invoices, receipts, failed payments, overdue reminders, expiring cards and completed cancellations are
 * emailed to customers by Stripe according to the operator's Stripe Billing email settings.
 */
class CustomerBillingAlerts
{
    /**
     * Record subscription notifications for a verified Stripe subscription event.
     *
     * @param  ServiceSubscription  $record  Billed subscription after the event was applied.
     * @param  string  $type  Stripe event type.
     * @param  array<string, mixed>  $object  Stripe invoice or subscription.
     * @return void
     */
    public function fromWebhook(ServiceSubscription $record, string $type, array $object): void
    {
        if (! str_starts_with($type, 'customer.subscription.')) {
            return;
        }
        $events = app(AlertEvents::class);
        $subscription = (string) $object['id'];
        $context = ['site' => $record->title];
        if ($type === 'customer.subscription.created') {
            $events->billing($record->organization_id, AlertType::BillingSubscriptionCreated, 'subscription:'.$subscription.':created', $context);
        } elseif ($type === 'customer.subscription.deleted') {
            $events->billing($record->organization_id, AlertType::BillingSubscriptionCancelled, 'subscription:'.$subscription.':ended',
                $context + ['ends_at' => $this->date(now())]);
        }
    }

    /**
     * Record a scheduled cancellation once, whether Aeris, reconciliation or a webhook scheduled it.
     *
     * @param  ServiceSubscription  $record  Subscription whose cancellation was just requested.
     * @return void
     */
    public function cancellationScheduled(ServiceSubscription $record): void
    {
        if ($record->organization_id === null || $record->cancellation_requested_at === null
            || ($record->cancellation_effective_at !== null && $record->cancellation_effective_at->isPast())) {
            return;
        }
        app(AlertEvents::class)->billing($record->organization_id, AlertType::BillingSubscriptionEnding,
            'subscription:'.$record->id.':ending:'.$record->cancellation_requested_at->timestamp,
            ['site' => $record->title, 'ends_at' => $this->date($record->cancellation_effective_at)]);
    }

    /**
     * Format a date for notification emails.
     *
     * @param  Carbon|null  $date  Date to format.
     * @return string|null
     */
    private function date(?Carbon $date): ?string
    {
        return $date?->toFormattedDateString();
    }
}
