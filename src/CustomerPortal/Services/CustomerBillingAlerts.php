<?php

namespace MM\Aeris\CustomerPortal\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use MM\Aeris\Alerts\AlertType;
use MM\Aeris\Alerts\Models\AlertRecipientGroup;
use MM\Aeris\Alerts\Services\AlertEvents;
use MM\Aeris\CustomerPortal\Models\PortalSiteRequest;
use MM\Aeris\Portal\Models\PortalSetting;
use Throwable;

class CustomerBillingAlerts
{
    private const ZERO_DECIMAL = ['BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'];

    /**
     * Record billing alerts for a verified Stripe invoice or subscription event.
     *
     * @param  PortalSiteRequest  $record  Billed site request after the event was applied.
     * @param  string  $type  Stripe event type.
     * @param  array<string, mixed>  $object  Stripe invoice or subscription.
     * @param  bool  $wasCancelling  Whether cancellation was already scheduled before this event.
     * @return void
     */
    public function fromWebhook(PortalSiteRequest $record, string $type, array $object, bool $wasCancelling): void
    {
        $context = ['site' => $record->title];
        $events = app(AlertEvents::class);
        if (str_starts_with($type, 'customer.subscription.')) {
            $subscription = (string) $object['id'];
            if ($type === 'customer.subscription.deleted') {
                $events->billing($record->organization_id, AlertType::BillingSubscriptionCancelled, 'subscription:'.$subscription.':ended',
                    $context + ['ends_at' => $this->date(now())]);
            } elseif (! $wasCancelling && $record->cancellation_requested_at !== null) {
                $events->billing($record->organization_id, AlertType::BillingSubscriptionCancelled,
                    'subscription:'.$subscription.':ending:'.($record->cancellation_effective_at?->timestamp ?? 0),
                    $context + ['ends_at' => $this->date($record->cancellation_effective_at)]);
            }

            return;
        }
        $invoice = (string) $object['id'];
        $context += ['invoice' => is_string($object['number'] ?? null) ? $object['number'] : null,
            'due_at' => is_int($object['due_date'] ?? null) ? $this->date(Carbon::createFromTimestamp($object['due_date'])) : null];
        $amountDue = $this->amount($object['amount_due'] ?? null, $object['currency'] ?? null);
        match ($type) {
            'invoice.finalized' => ($object['amount_due'] ?? 0) > 0 ? $events->billing($record->organization_id,
                AlertType::BillingInvoiceIssued, 'invoice:'.$invoice.':issued', $context + ['amount' => $amountDue]) : null,
            'invoice.paid' => ($object['amount_paid'] ?? 0) > 0 ? $events->billing($record->organization_id,
                AlertType::BillingPaymentSucceeded, 'invoice:'.$invoice.':paid',
                ['due_at' => null] + $context + ['amount' => $this->amount($object['amount_paid'], $object['currency'] ?? null)]) : null,
            'invoice.payment_failed' => $events->billing($record->organization_id, AlertType::BillingPaymentFailed,
                'invoice:'.$invoice.':failed:'.(is_int($object['attempt_count'] ?? null) ? $object['attempt_count'] : 0),
                $context + ['amount' => $amountDue]),
            'invoice.overdue' => $events->billing($record->organization_id, AlertType::BillingInvoiceOverdue,
                'invoice:'.$invoice.':overdue', $context + ['amount' => $amountDue]),
            default => null,
        };
    }

    /**
     * Alert opted-in organisations whose subscription card expires this month or next.
     *
     * @return void
     */
    public function checkExpiringCards(): void
    {
        if (! PortalSetting::current()->customer_portals_enabled) {
            return;
        }
        $organizations = AlertRecipientGroup::where('audience', 'customer')->where('scope', 'like', 'customer-billing:%')
            ->whereJsonContains('events', AlertType::BillingCardExpiring->value)->pluck('organization_id')->filter()->unique();
        if ($organizations->isEmpty()) {
            return;
        }
        PortalSiteRequest::whereIn('organization_id', $organizations)->whereNotNull('stripe_subscription_id')
            ->whereNotIn('billing_status', ['cancelled', 'deleted'])
            ->where(fn (Builder $query) => $query->whereNull('payment_method')->orWhere('payment_method', '!=', 'invoice'))
            ->orderBy('id')->chunkById(50, function ($requests): void {
                foreach ($requests as $request) {
                    try {
                        $this->checkCard($request);
                    } catch (Throwable $exception) {
                        CustomerFailureLog::record('billing.card-expiry', $exception);
                    }
                }
            });
    }

    /**
     * Inspect one subscription's default card and alert once per card expiry.
     *
     * @param  PortalSiteRequest  $request  Card-paid site request.
     * @return void
     */
    private function checkCard(PortalSiteRequest $request): void
    {
        $subscription = app(Stripe::class)->request('GET', '/subscriptions/'.$request->stripe_subscription_id,
            ['expand' => ['default_payment_method']]);
        $method = $subscription['default_payment_method'] ?? null;
        $card = is_array($method) ? ($method['card'] ?? null) : null;
        if (($subscription['id'] ?? null) !== $request->stripe_subscription_id || ! is_array($card)
            || ! is_int($card['exp_month'] ?? null) || ! is_int($card['exp_year'] ?? null)
            || $card['exp_month'] < 1 || $card['exp_month'] > 12) {
            return;
        }
        $expires = Carbon::create($card['exp_year'], $card['exp_month'], 1)->endOfMonth();
        if ($expires->isPast() || $expires->gt(now()->addMonthNoOverflow()->endOfMonth())) {
            return;
        }
        $brand = is_string($card['brand'] ?? null) ? ucfirst($card['brand']) : 'Card';
        $last4 = is_string($card['last4'] ?? null) && preg_match('/\A\d{4}\z/', $card['last4']) ? $card['last4'] : '????';
        app(AlertEvents::class)->billing($request->organization_id, AlertType::BillingCardExpiring,
            'card:'.(is_string($method['id'] ?? null) ? $method['id'] : $request->stripe_subscription_id).':'.$expires->format('Y-m'), [
                'site' => $request->title,
                'card' => $brand.' •••• '.$last4.' ('.$expires->format('m/Y').')',
            ]);
    }

    /**
     * Format Stripe minor units for display without exposing raw provider payloads.
     *
     * @param  mixed  $amount  Minor-unit amount.
     * @param  mixed  $currency  ISO currency code.
     * @return string|null
     */
    private function amount(mixed $amount, mixed $currency): ?string
    {
        if (! is_int($amount) || ! is_string($currency) || ! preg_match('/\A[a-z]{3}\z/i', $currency)) {
            return null;
        }
        $currency = strtoupper($currency);
        $decimals = in_array($currency, self::ZERO_DECIMAL, true) ? 0 : 2;

        return $currency.' '.number_format($amount / (10 ** $decimals), $decimals);
    }

    /**
     * Format a date for alert emails.
     *
     * @param  Carbon|null  $date  Date to format.
     * @return string|null
     */
    private function date(?Carbon $date): ?string
    {
        return $date?->toFormattedDateString();
    }
}
