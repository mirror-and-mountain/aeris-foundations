<?php

namespace MM\Aeris\CustomerPortal\Services;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use MM\Aeris\CustomerPortal\Models\PortalBillingAccount;
use MM\Aeris\CustomerPortal\Models\PortalPlan;
use MM\Aeris\CustomerPortal\Models\PortalPurchase;
use MM\Aeris\CustomerPortal\Models\PortalSiteRequest;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Services\ResourcePlans;
use MM\Aeris\Support\Models;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Services\AerisWorker;
use RuntimeException;
use Throwable;

class CustomerCheckout
{
    /**
     * Snapshot an order and hold exact worker capacity before opening Stripe.
     *
     * @param  Request  $request  Authenticated owner.
     * @param  int  $organization  Organization identifier.
     * @param  array<string, mixed>  $data  Validated checkout input.
     * @return PortalPurchase Durable order.
     */
    public function start(Request $request, int $organization, #[\SensitiveParameter] array $data): PortalPurchase
    {
        app(Stripe::class)->credentials();
        try {
            $purchase = DB::transaction(function () use ($request, $organization, $data): PortalPurchase {
                $org = app(CustomerAccess::class)->lockOwner($request, $organization);
                if ($org->site_limit !== null && $org->sites()->count() + PortalPurchase::reservedSiteSlots($organization)->count() >= $org->site_limit) {
                    throw ValidationException::withMessages(['site' => 'This organization has reached its site limit.']);
                }
                $plan = PortalPlan::whereKey($data['plan'])->where('enabled', true)->whereNull('archived_at')->lockForUpdate()->firstOrFail();
                try {
                    $terms = $plan->snapshot();
                } catch (ValidationException) {
                    throw ValidationException::withMessages(['plan' => 'This plan is not available at the moment.']);
                }
                $price = $terms[$data['period'].'_price'];
                if (! is_int($price) || $price < 1) {
                    throw ValidationException::withMessages(['period' => 'That billing period is not available for this plan.']);
                }
                if (Site::where('slug', $data['slug'])->exists() || PortalPurchase::where('reserved_slug', $data['slug'])->exists()) {
                    throw ValidationException::withMessages(['slug' => 'This site slug is already in use.']);
                }
                $terms['period'] = $data['period'];
                $terms['price'] = $price;
                $requestRecord = PortalSiteRequest::create(['organization_id' => $organization, 'portal_user_id' => $request->user('customer')->id,
                    'portal_plan_id' => $plan->id, 'slug' => $data['slug'], 'title' => $data['title'],
                    'admin_user' => $data['admin_user'], 'admin_email' => strtolower($data['admin_email']), 'plan_snapshot' => $terms,
                    'status' => 'checkout']);
                $root = collect(['development', 'production', 'staging'])->first(fn ($name) => isset($terms['environments'][$name]));
                $environments = [];
                foreach ($terms['environments'] as $name => $size) {
                    $environments[$name] = ['slug' => $name === $root ? $data['slug'] : substr($data['slug'], 0, 25).'-'.match ($name) {
                        'development' => 'dev', 'staging' => 'stage', 'production' => 'prod'
                    }.'-'.Str::lower(Str::random(6)), 'resources' => $size['allocation']];
                }

                return PortalPurchase::create(['reference' => bin2hex(random_bytes(16)), 'hold_id' => bin2hex(random_bytes(16)),
                    'organization_id' => $organization, 'portal_site_request_id' => $requestRecord->id,
                    'reserved_slug' => $data['slug'], 'hold_environments' => $environments, 'admin_password' => $data['password'],
                    'checkout_expires_at' => now()->addMinutes(30)]);
            });
        } catch (UniqueConstraintViolationException $exception) {
            if (PortalPurchase::where('reserved_slug', $data['slug'])->exists() || Site::where('slug', $data['slug'])->exists()) {
                throw ValidationException::withMessages(['slug' => 'This site slug is already in use.']);
            }
            throw $exception;
        }
        $plan = array_map(fn ($value) => $value['resources'], $purchase->hold_environments);
        $held = false;
        foreach (WorkerConnection::orderBy('id')->get() as $connection) {
            $connection = DB::transaction(function () use ($purchase, $connection): WorkerConnection {
                $current = WorkerConnection::whereKey($connection->id)->lockForUpdate()->firstOrFail();
                $purchase->update(['worker_connection_id' => $connection->id]);

                return $current;
            });
            $worker = AerisWorker::forConnection($connection);
            $attempted = false;
            try {
                $status = ResourcePlans::status($worker);
                if (($status['resource_holds_supported'] ?? false) !== true) {
                    continue;
                }
                ResourcePlans::assertCapacity($status, $plan);
                $attempted = true;
                $hold = $worker->createResourceHold($purchase->hold_id, $data['slug'], $purchase->hold_environments);
                $purchase->update(['hold_expires_at' => $hold['expires_at']]);
                $held = true;
                break;
            } catch (Throwable $exception) {
                CustomerFailureLog::record('checkout.worker_hold', $exception, $purchase->id);
                if (! $attempted) {
                    continue;
                }
                try {
                    $worker->releaseResourceHold($purchase->hold_id);
                } catch (Throwable $releaseException) {
                    CustomerFailureLog::record('checkout.release_hold', $releaseException, $purchase->id);
                    $purchase->update(['state' => 'hold_release_pending', 'admin_password' => null,
                        'recovery_note' => 'Capacity hold outcome is uncertain; release must be confirmed.']);
                    throw ValidationException::withMessages(['plan' => 'This plan is not available at the moment.']);
                }
            }
        }
        if (! $held) {
            $purchase->update(['state' => 'unavailable', 'reserved_slug' => null, 'admin_password' => null]);
            $purchase->siteRequest->update(['status' => 'unavailable']);
            throw ValidationException::withMessages(['plan' => 'This plan is not available at the moment.']);
        }
        $purchase->update(['state' => 'holding', 'checkout_expires_at' => now()->addMinutes(30),
            'stripe_session_expires_at' => now()->addSeconds(1860)]);
        DB::transaction(function () use ($purchase): void {
            $organization = Models::organization()::whereKey($purchase->organization_id)->lockForUpdate()->firstOrFail();
            $organization->workerAssignments()->firstOrCreate(['worker_connection_id' => $purchase->worker_connection_id]);
        });
        try {
            $purchase->update(['stripe_customer_id' => $this->customer($purchase, $request->user('customer')->email)]);
            $this->openSession($purchase);
        } catch (Throwable $exception) {
            CustomerFailureLog::record('checkout.open_session', $exception, $purchase->id);
            PortalPurchase::whereKey($purchase->id)->whereIn('state', ['holding', 'checkout_uncertain'])
                ->update(['state' => 'checkout_uncertain',
                    'recovery_note' => 'Checkout was not confirmed. Do not start another purchase until this order is reconciled.']);
            if (! in_array($purchase->fresh()->state, ['holding', 'checkout_uncertain'], true)) {
                return $purchase->fresh();
            }
            throw ValidationException::withMessages(['checkout' => 'Checkout could not be confirmed. Contact support before trying again.']);
        }

        return $purchase->fresh();
    }

    /**
     * Resolve one Stripe customer per organization using a stable idempotency key.
     *
     * @param  PortalPurchase  $purchase  Organization-owned order.
     * @param  string  $email  Initial billing contact.
     * @return string Stripe customer identifier.
     */
    private function customer(PortalPurchase $purchase, string $email): string
    {
        return DB::transaction(function () use ($purchase, $email): string {
            $org = Models::organization()::whereKey($purchase->organization_id)->lockForUpdate()->firstOrFail();
            $account = PortalBillingAccount::where('organization_id', $org->id)->first();
            if ($account) {
                return $account->stripe_customer_id;
            }
            $key = 'aeris-customer-'.substr(hash_hmac('sha256', (string) $org->id, config('app.key')), 0, 32);
            $result = app(Stripe::class)->request('POST', '/customers', ['name' => $org->name, 'email' => $email], $key);
            if (! is_string($result['id'] ?? null) || ! preg_match('/\Acus_[A-Za-z0-9]+\z/', $result['id'])) {
                throw new RuntimeException('Stripe returned an invalid customer.');
            }
            PortalBillingAccount::create(['organization_id' => $org->id, 'stripe_customer_id' => $result['id']]);

            return $result['id'];
        });
    }

    /**
     * Open or safely replay a subscription checkout using immutable terms.
     *
     * @param  PortalPurchase  $purchase  Held order.
     * @return void
     */
    public function openSession(PortalPurchase $purchase): void
    {
        $request = $purchase->siteRequest;
        $terms = $request->plan_snapshot;
        $result = app(Stripe::class)->request('POST', '/checkout/sessions', [
            'mode' => 'subscription', 'customer' => $purchase->stripe_customer_id, 'client_reference_id' => $purchase->reference,
            'success_url' => route('customer.organizations.show', $purchase->organization_id).'?checkout=returned',
            'cancel_url' => route('customer.organizations.show', $purchase->organization_id).'?checkout=cancelled',
            'expires_at' => $purchase->stripe_session_expires_at->timestamp,
            'line_items' => [['quantity' => 1, 'price_data' => ['currency' => strtolower($terms['currency']),
                'unit_amount' => $terms['price'], 'recurring' => ['interval' => $terms['period'] === 'yearly' ? 'year' : 'month'],
                'product_data' => ['name' => $terms['name']]]]],
        ], 'aeris-checkout-'.$purchase->reference);
        $live = str_starts_with(app(Stripe::class)->credentials()['secret_key'], 'sk_live_');
        if (! is_string($result['id'] ?? null) || ! preg_match('/\Acs_'.($live ? 'live' : 'test').'_[A-Za-z0-9]+\z/', $result['id'])
            || ($result['customer'] ?? null) !== $purchase->stripe_customer_id
            || ($result['client_reference_id'] ?? null) !== $purchase->reference
            || ($result['mode'] ?? null) !== 'subscription' || ($result['status'] ?? null) !== 'open'
            || ($result['amount_total'] ?? null) !== $terms['price'] || ($result['currency'] ?? null) !== strtolower($terms['currency'])
            || ($result['expires_at'] ?? null) !== $purchase->stripe_session_expires_at->timestamp) {
            throw new RuntimeException('Stripe returned an invalid checkout.');
        }
        $url = app(Stripe::class)->hostedUrl($result['url'] ?? null, 'checkout.stripe.com');
        DB::transaction(function () use ($purchase, $result, $url): void {
            $current = PortalPurchase::whereKey($purchase->id)->lockForUpdate()->firstOrFail();
            if ($current->checkout_session_id !== null && $current->checkout_session_id !== $result['id']) {
                throw new RuntimeException('Stripe returned a different checkout.');
            }
            if (in_array($current->state, ['holding', 'checkout_uncertain'], true)) {
                $current->update(['checkout_session_id' => $result['id'], 'checkout_url' => $url, 'state' => 'checkout', 'recovery_note' => null]);
            }
        });
    }
}
