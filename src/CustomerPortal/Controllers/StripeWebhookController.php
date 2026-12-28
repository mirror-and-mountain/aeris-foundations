<?php

namespace MM\Aeris\CustomerPortal\Controllers;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use MM\Aeris\Applications\ApplicationRegistry;
use MM\Aeris\CustomerPortal\Exceptions\InvalidStripeEvent;
use MM\Aeris\CustomerPortal\Models\PortalPurchase;
use MM\Aeris\CustomerPortal\Models\PortalStripeEvent;
use MM\Aeris\CustomerPortal\Services\CustomerBillingWebhook;
use MM\Aeris\CustomerPortal\Services\CustomerFailureLog;
use MM\Aeris\CustomerPortal\Services\CustomerFulfillment;
use MM\Aeris\CustomerPortal\Services\Stripe;
use MM\Aeris\CustomerPortal\Services\StripeCustomerForOrganization;
use MM\Aeris\CustomerPortal\Services\StripeLog;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Portal\Services\InstanceCurrency;
use MM\Aeris\Workers\Jobs\ReplenishWorkerPool;
use Throwable;

class StripeWebhookController extends Controller
{
    /**
     * Authenticate and durably deduplicate Stripe checkout events.
     *
     * @param  Request  $request  Raw signed Stripe event.
     * @param  Stripe  $stripe  Signature verifier.
     * @param  CustomerFulfillment  $fulfillment  Durable fulfillment service.
     * @param  CustomerBillingWebhook  $billingWebhook  Subscription lifecycle handler.
     * @return Response
     */
    public function __invoke(Request $request, Stripe $stripe, CustomerFulfillment $fulfillment, CustomerBillingWebhook $billingWebhook): Response
    {
        try {
            $event = $stripe->verify($request->getContent(), (string) $request->header('Stripe-Signature'));
        } catch (InvalidStripeEvent) {
            return response('Invalid signature', 400);
        } catch (Throwable $exception) {
            CustomerFailureLog::record('webhook.verify', $exception);

            return response('Webhook processing failed', 500);
        }
        $response = $this->handle($event, $stripe, $fulfillment, $billingWebhook);
        StripeLog::webhook((string) $event['type'], (string) $event['id'], match ($response->getStatusCode()) {
            200 => 'processed', 400 => 'rejected', default => 'failed',
        });

        return $response;
    }

    /**
     * Apply a verified Stripe event to customers, subscriptions or checkout purchases.
     *
     * @param  array<string, mixed>  $event  Verified Stripe event.
     * @param  Stripe  $stripe  Stripe client.
     * @param  CustomerFulfillment  $fulfillment  Durable fulfillment service.
     * @param  CustomerBillingWebhook  $billingWebhook  Subscription lifecycle handler.
     * @return Response
     */
    private function handle(array $event, Stripe $stripe, CustomerFulfillment $fulfillment, CustomerBillingWebhook $billingWebhook): Response
    {
        $type = $event['type'];
        $object = $event['data']['object'];
        if ($type === 'customer.updated') {
            try {
                app(StripeCustomerForOrganization::class)->applyStripeUpdate($event, $object, $stripe);
            } catch (InvalidStripeEvent) {
                return response('Stripe customer event could not be matched', 400);
            } catch (Throwable $exception) {
                CustomerFailureLog::record('webhook.customer', $exception);

                return response('Webhook processing failed', 500);
            }

            return response('', 200);
        }
        if ($billingWebhook->supports($type)) {
            try {
                $billingWebhook->process($event, $type, $object, $stripe);
            } catch (InvalidStripeEvent) {
                return response('Stripe billing event could not be matched', 400);
            } catch (Throwable $exception) {
                CustomerFailureLog::record('webhook.billing', $exception);

                return response('Webhook processing failed', 500);
            }

            return response('', 200);
        }
        $supported = ['checkout.session.completed', 'checkout.session.async_payment_succeeded',
            'checkout.session.async_payment_failed', 'checkout.session.expired'];
        if (! in_array($type, $supported, true)) {
            return response('', 200);
        }
        $purchaseIdForLog = null;
        try {
            $purchaseId = DB::transaction(function () use ($event, $type, $object, $stripe, &$purchaseIdForLog): ?int {
                if (PortalStripeEvent::where('event_id', $event['id'])->exists()) {
                    return null;
                }
                $reference = $object['client_reference_id'] ?? null;
                $session = $object['id'] ?? null;
                $validReference = is_string($reference) && preg_match('/\A[a-f0-9]{32}\z/', $reference);
                $validSession = is_string($session) && preg_match('/\Acs_(?:test|live)_[A-Za-z0-9]+\z/', $session);
                if (! $validReference && ! $validSession) {
                    return null;
                }
                $purchase = PortalPurchase::where(function ($query) use ($validReference, $validSession, $reference, $session): void {
                    if ($validReference) {
                        $query->where('reference', $reference);
                    }
                    if ($validSession) {
                        $query->orWhere('checkout_session_id', $session);
                    }
                })->lockForUpdate()->first();
                if (! $purchase) {
                    return null;
                }
                $purchaseIdForLog = $purchase->id;
                if (! $validReference || ! $validSession || $purchase->reference !== $reference
                    || $event['livemode'] !== str_starts_with($stripe->credentials(false)['secret_key'], 'sk_live_')
                    || $event['livemode'] !== str_starts_with($session, 'cs_live_')
                    || ($purchase->checkout_session_id !== null && $purchase->checkout_session_id !== $session)
                    || ! is_string($purchase->stripe_customer_id) || ($object['customer'] ?? null) !== $purchase->stripe_customer_id
                    || ($object['mode'] ?? null) !== 'subscription') {
                    throw new InvalidStripeEvent('Checkout ownership mismatch.');
                }
                $terms = $purchase->siteRequest->plan_snapshot;
                if (($object['amount_total'] ?? null) !== $terms['price']
                    || ($object['currency'] ?? null) !== strtolower($terms['currency'])) {
                    throw new InvalidStripeEvent('Checkout terms mismatch.');
                }
                $paid = in_array($type, ['checkout.session.completed', 'checkout.session.async_payment_succeeded'], true)
                    && ($object['payment_status'] ?? null) === 'paid';
                if ($paid && (! is_string($object['subscription'] ?? null) || ! preg_match('/\Asub_[A-Za-z0-9]+\z/', $object['subscription']))) {
                    throw new InvalidStripeEvent('Subscription is missing.');
                }
                if ($paid) {
                    app(InstanceCurrency::class)->recordSale();
                }
                PortalStripeEvent::create(['event_id' => $event['id'], 'event_type' => $type, 'checkout_session_id' => $session, 'processed_at' => now()]);
                $purchase->checkout_session_id = $session;
                if ($paid && in_array($purchase->state, ['holding', 'checkout', 'checkout_uncertain'], true)) {
                    $administrator = app(ApplicationRegistry::class)->requiresAdministrator($purchase->siteRequest->application);
                    $legacyCredentials = is_string($purchase->admin_password) && $purchase->admin_password !== ''
                        && filled($purchase->siteRequest->admin_user) && filled($purchase->siteRequest->admin_email);
                    $purchase->state = ! $administrator || $legacyCredentials ? 'paid' : 'awaiting_setup';
                    if (! $administrator) {
                        $purchase->setup_completed_at = now();
                    }
                    if (! $administrator || ! $legacyCredentials) {
                        $purchase->admin_password = null;
                    }
                    $purchase->payment_confirmed_at = now();
                    $purchase->stripe_subscription_id = $object['subscription'];
                    $purchase->checkout_url = null;
                    $purchase->siteRequest->update(['status' => $purchase->state]);
                    $purchase->siteRequest->subscription?->update(['stripe_subscription_id' => $object['subscription'],
                        'stripe_subscription_status' => 'active', 'billing_status' => 'active', 'stripe_synced_at' => now()]);
                    if ($purchase->hold_expires_at?->isFuture()) {
                        ReplenishWorkerPool::afterClaim($terms['worker_pool']['id'] ?? null);
                    }
                } elseif ($paid && in_array($purchase->state, ['release_pending', 'released', 'unavailable', 'hold_release_pending', 'cancelled', 'superseded'], true)) {
                    $purchase->state = 'refund_required';
                    $purchase->stripe_subscription_id = $object['subscription'];
                    $purchase->admin_password = null;
                    $purchase->recovery_note = 'Payment arrived after the reservation was released. Review and refund this subscription.';
                    $purchase->siteRequest->update(['status' => 'recovery_required']);
                    $purchase->siteRequest->subscription?->update(['stripe_subscription_id' => $object['subscription']]);
                } elseif (in_array($type, ['checkout.session.expired', 'checkout.session.async_payment_failed'], true)
                    && in_array($purchase->state, ['holding', 'checkout', 'checkout_uncertain'], true)) {
                    $purchase->state = 'release_pending';
                    $purchase->admin_password = null;
                    $purchase->checkout_url = null;
                    $purchase->siteRequest->update(['status' => 'expired']);
                }
                $purchase->saveOrFail();

                return $purchase->id;
            });
        } catch (InvalidStripeEvent) {
            return response('Checkout event could not be matched', 400);
        } catch (UniqueConstraintViolationException $exception) {
            try {
                if (PortalStripeEvent::where('event_id', $event['id'])->exists()) {
                    return response('', 200);
                }
            } catch (Throwable $checkException) {
                CustomerFailureLog::record('webhook.deduplication', $checkException, $purchaseIdForLog);

                return response('Webhook processing failed', 500);
            }
            CustomerFailureLog::record('webhook.transaction', $exception, $purchaseIdForLog);

            return response('Webhook processing failed', 500);
        } catch (Throwable $exception) {
            CustomerFailureLog::record('webhook.transaction', $exception, $purchaseIdForLog);

            return response('Webhook processing failed', 500);
        }
        if ($purchaseId !== null) {
            try {
                $fulfillment->advance($purchaseId);
            } catch (Throwable $exception) {
                CustomerFailureLog::record('webhook.fulfillment', $exception, $purchaseId);

                return response('Webhook processing failed', 500);
            }
        }

        return response('', 200);
    }
}
