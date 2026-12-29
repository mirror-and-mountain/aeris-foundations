<?php

namespace MM\Aeris\CustomerPortal\Services;

use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MM\Aeris\CustomerPortal\Models\PortalPlan;
use MM\Aeris\CustomerPortal\Models\PortalPurchase;
use MM\Aeris\CustomerPortal\Models\PortalSiteRequest;
use MM\Aeris\CustomerPortal\Models\PortalUser;
use MM\Aeris\Features\Features;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareRouting;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareWorkerSetup;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareZones;
use MM\Aeris\Portal\Services\InstanceCurrency;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Services\ResourcePlans;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\Models;
use MM\Aeris\Workers\Jobs\ReplenishWorkerPool;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Services\AerisWorker;
use MM\Aeris\Workers\Services\WorkerPools;
use RuntimeException;
use Throwable;

class CustomerCheckout
{
    /**
     * Snapshot an order and hold exact worker capacity before opening Stripe or administrator setup.
     *
     * Card orders continue to Stripe Checkout. Invoice orders move straight to administrator
     * setup; their emailed-invoice subscription starts once the site is ready.
     *
     * @param  Request  $request  Authenticated owner.
     * @param  string  $organization  Organization identifier.
     * @param  array<string, mixed>  $data  Validated order input, including payment_method.
     * @return PortalPurchase Durable order.
     */
    public function start(Request $request, string $organization, #[\SensitiveParameter] array $data): PortalPurchase
    {
        return $this->place($organization, $request->user('customer'),
            fn () => app(CustomerAccess::class)->lockOwner($request, $organization), $data);
    }

    /**
     * Place an order for an organization on behalf of any authorized actor, holding worker capacity first.
     *
     * Card orders open Stripe Checkout for the owner; invoice and complimentary orders move straight to administrator setup.
     *
     * @param  string  $organization  Organization identifier.
     * @param  PortalUser|null  $owner  Organization owner billed for the order; required for card and invoice orders.
     * @param  Closure  $authorize  Lock the organization and recheck the actor inside the order transaction.
     * @param  array<string, mixed>  $data  Validated order input, including payment_method and, for operator orders, operator => true.
     * @return PortalPurchase Durable order.
     */
    public function place(string $organization, ?PortalUser $owner, Closure $authorize, #[\SensitiveParameter] array $data): PortalPurchase
    {
        app(Stripe::class)->credentials();
        $previous = isset($data['retry_of_purchase_id'])
            ? $this->verifyRetry($organization, (int) $data['retry_of_purchase_id']) : null;
        try {
            $purchase = DB::transaction(function () use ($owner, $authorize, $organization, $data, $previous): PortalPurchase {
                $authorize();
                if ($previous !== null) {
                    $current = PortalPurchase::where('organization_id', $organization)->lockForUpdate()->findOrFail($previous->id);
                    if (! in_array($current->state, ['released', 'unavailable'], true) || $current->hold_release_pending
                        || $current->lease_expires_at?->isFuture() || $current->checkout_session_id !== $previous->checkout_session_id
                        || $current->stripe_customer_id !== $previous->stripe_customer_id || $current->siteRequest->site_id !== null
                        || $current->siteRequest->title !== $data['title'] || $current->siteRequest->slug !== $data['slug']) {
                        throw ValidationException::withMessages(['checkout' => 'This order changed. Refresh it before starting another checkout.']);
                    }
                }
                app(InstanceCurrency::class)->current(true);
                $plan = PortalPlan::whereKey($data['plan'])->where('enabled', true)->whereNull('archived_at')->lockForUpdate()->firstOrFail();
                if (! isset(app(Features::class)->serviceTypes()[$plan->service_type])) {
                    throw ValidationException::withMessages(['plan' => 'This service is not currently offered.']);
                }
                $application = PortalPlan::resolveApplication($data['application'] ?? null,
                    ($data['operator'] ?? false) === true ? $plan->allowedApplications() : $plan->orderableApplications());
                $location = $plan->resolveLocation($data['location'] ?? null);
                if ($location === null) {
                    throw ValidationException::withMessages(['location' => Copy::text('messages.plans.location-required')]);
                }
                try {
                    $terms = $plan->snapshot($location);
                } catch (ValidationException) {
                    throw ValidationException::withMessages(['plan' => 'This plan is not available at the moment.']);
                }
                if ($previous !== null && ! hash_equals($plan->checkoutTermsToken($terms), $data['retry_terms_token'])) {
                    throw ValidationException::withMessages(['plan' => 'The plan terms changed. Review the current price and sizes before continuing.']);
                }
                $price = $terms[$data['period'].'_price'];
                if (! is_int($price) || $price < 1) {
                    throw ValidationException::withMessages(['period' => 'That billing period is not available for this plan.']);
                }
                if (Site::where('slug', $data['slug'])->exists() || PortalPurchase::where('reserved_slug', $data['slug'])->exists()) {
                    throw ValidationException::withMessages(['slug' => 'This site slug is already in use.']);
                }
                if ($previous !== null && $previous->siteRequest->application !== $application) {
                    throw ValidationException::withMessages(['checkout' => 'This order changed. Refresh it before starting another checkout.']);
                }
                $terms['application'] = $application;
                $terms['period'] = $data['period'];
                $terms['price'] = $price;
                $terms['cloudflare_zone_id'] = app(CloudflareZones::class)->select(($data['operator'] ?? false) === true
                    ? ($data['cloudflare_zone_id'] ?? null) : null);
                $description = implode(', ', array_map(
                    fn ($name, $size) => ucfirst($name).': '.$size['name'],
                    array_keys($terms['environments']), array_values($terms['environments'])
                ));
                $requestRecord = PortalSiteRequest::create(['organization_id' => $organization, 'portal_user_id' => $owner?->id,
                    'portal_plan_id' => $plan->id, 'slug' => $data['slug'], 'application' => $application, 'title' => $data['title'],
                    'admin_user' => null, 'admin_email' => null, 'plan_snapshot' => $terms,
                    'status' => 'checkout']);
                $requestRecord->subscription->update(['payment_method' => $data['payment_method'] ?? 'subscription']);
                $production = $terms['environments']['production'];
                $environments = ['production' => ['slug' => $data['slug'], 'resources' => $production['allocation']]];

                $purchase = PortalPurchase::create(['reference' => bin2hex(random_bytes(16)), 'hold_id' => bin2hex(random_bytes(16)),
                    'organization_id' => $organization, 'portal_site_request_id' => $requestRecord->id,
                    'reserved_slug' => $data['slug'], 'hold_environments' => $environments,
                    'checkout_description' => $description, 'retry_of_purchase_id' => $previous?->id,
                    'checkout_expires_at' => now()->addMinutes(30)]);
                if ($previous !== null) {
                    $current->update(['state' => 'superseded']);
                    $current->siteRequest->update(['status' => 'superseded']);
                }

                return $purchase;
            });
        } catch (UniqueConstraintViolationException $exception) {
            if (PortalPurchase::where('reserved_slug', $data['slug'])->exists() || Site::where('slug', $data['slug'])->exists()) {
                throw ValidationException::withMessages(['slug' => 'This site slug is already in use.']);
            }
            throw $exception;
        }
        $terms = $purchase->siteRequest->plan_snapshot;
        $plan = array_map(fn (array $size): array => $size['allocation'], $terms['environments']);
        $held = false;
        $poolId = $purchase->siteRequest->plan_snapshot['worker_pool']['id'] ?? null;
        $connections = WorkerConnection::where('worker_pool_id', $poolId)->orderBy('id')->get();
        foreach ($connections as $connection) {
            $worker = AerisWorker::forConnection($connection);
            $attempted = false;
            try {
                $connection = DB::transaction(function () use ($purchase, $connection, $poolId, $data): WorkerConnection {
                    $current = WorkerConnection::whereKey($connection->id)->lockForUpdate()->firstOrFail();
                    if ($current->worker_pool_id !== $poolId) {
                        throw ValidationException::withMessages(['worker_connection_id' => Copy::text('messages.worker-pools.plan-pool')]);
                    }
                    app(WorkerPools::class)->assertPlacement($current, $purchase->organization_id, $data['slug'], $purchase->hold_id);
                    if ($poolId !== null && ! app(WorkerPools::class)->resourcesReady($current)) {
                        throw ValidationException::withMessages(['worker_connection_id' => Copy::text('messages.worker-pools.not-ready')]);
                    }
                    $purchase->update(['worker_connection_id' => $current->id]);

                    return $current;
                });
                $worker = AerisWorker::forConnection($connection);
                $status = ResourcePlans::status($worker);
                if ($poolId !== null) {
                    $pool = $connection->workerPool()->firstOrFail();
                    if (! app(WorkerPools::class)->supportsEnvironmentLimit($pool, $status)) {
                        throw new RuntimeException(Copy::text('pages.provider-sizes.worker-limit-required'));
                    }
                }
                if (($status['resource_holds_supported'] ?? false) !== true) {
                    continue;
                }
                ResourcePlans::assertEnvironmentSlots($status, array_keys($plan));
                ResourcePlans::assertCapacity(ResourcePlans::placementCapacity($status, count($plan)), $plan);
                foreach ($plan as $name => $allocation) {
                    ResourcePlans::assertHostingSizeCapacity($status, $name, $terms['environments'][$name]['id'] ?? null, $allocation);
                }
                if ($poolId !== null && $worker->runtimeDefault() === null) {
                    throw new RuntimeException(Copy::text('messages.worker-pools.not-ready'));
                }
                $this->assertRoutable($purchase, $data['slug'], $connection->id);
                if ($poolId !== null && ! app(WorkerPools::class)->ready($connection->fresh())) {
                    throw new RuntimeException(Copy::text('messages.worker-pools.not-ready'));
                }
                $environments = $this->heldEnvironments($purchase, $terms, $status);
                $purchase->update(['hold_environments' => array_intersect_key($environments, $purchase->hold_environments)]);
                $attempted = true;
                $hold = $worker->createResourceHold($purchase->hold_id, $data['slug'], $environments);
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
        $invoice = in_array($data['payment_method'] ?? 'subscription', ['invoice', 'complimentary'], true);
        $purchase->update(['state' => $invoice ? 'awaiting_setup' : 'holding', 'checkout_expires_at' => now()->addMinutes(30),
            'stripe_session_expires_at' => $invoice ? null : now()->addSeconds(1860)]);
        DB::transaction(function () use ($purchase): void {
            $organization = Models::organization()::whereKey($purchase->organization_id)->lockForUpdate()->firstOrFail();
            $organization->workerAssignments()->firstOrCreate(['worker_connection_id' => $purchase->worker_connection_id]);
        });
        if ($invoice) {
            DB::transaction(function () use ($purchase, $poolId): void {
                $purchase->siteRequest->update(['status' => 'awaiting_setup']);
                ReplenishWorkerPool::afterClaim($poolId);
            });

            return $purchase->fresh();
        }
        try {
            $account = app(StripeCustomerForOrganization::class)->resolve($purchase->organization_id, $owner ?? throw new RuntimeException('Card orders need an organization owner.'));
            $purchase->update(['stripe_customer_id' => $account->stripe_customer_id]);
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
     * Build the worker hold for every included environment so the whole purchase can be delivered.
     *
     * Production is fulfilled from the hold; later environments keep their space through the hold
     * until fulfillment, and afterwards through the site's planned reservations.
     *
     * @param  PortalPurchase  $purchase  Purchase being held.
     * @param  array<string, mixed>  $terms  Purchased plan terms.
     * @param  array<string, mixed>  $status  Worker capacity.
     * @return array<string, array{slug: string, resources: array<string, mixed>, size_id?: string}> Held environments.
     */
    private function heldEnvironments(PortalPurchase $purchase, array $terms, array $status): array
    {
        $environments = [];
        foreach ($terms['environments'] as $name => $size) {
            $environment = $purchase->hold_environments[$name] ?? ['resources' => $size['allocation'],
                'slug' => substr($purchase->reserved_slug, 0, 25).'-'.substr($name, 0, 5).'-'.substr($purchase->hold_id, 0, 6)];
            unset($environment['size_id']);
            if (($status['hosting_size_policy_supported'] ?? false) === true && is_string($size['id'] ?? null)) {
                $environment['size_id'] = $size['id'];
            }
            $environments[$name] = $environment;
        }

        return $environments;
    }

    /**
     * Skip workers whose managed tunnel cannot publish the order's root address.
     *
     * @param  PortalPurchase  $purchase  Order selecting a worker.
     * @param  string  $slug  Root environment slug.
     * @param  int  $workerId  Candidate worker.
     * @return void
     */
    private function assertRoutable(PortalPurchase $purchase, string $slug, int $workerId): void
    {
        $root = collect($purchase->hold_environments)->search(fn (array $held): bool => $held['slug'] === $slug);
        $routing = app(CloudflareRouting::class);
        if (! is_string($root)) {
            throw new RuntimeException(Copy::text('messages.users.site-creation.cloudflare-required'));
        }
        $zoneId = $purchase->siteRequest->plan_snapshot['cloudflare_zone_id'] ?? null;
        if ($routing->siteUrl($slug, $root, $workerId, $zoneId) === null) {
            if ($routing->automaticSiteUrl($slug, $root, $zoneId) === null) {
                throw new RuntimeException(Copy::text('messages.users.site-creation.cloudflare-required'));
            }
            app(CloudflareWorkerSetup::class)->prepare(WorkerConnection::findOrFail($workerId));
            if ($routing->siteUrl($slug, $root, $workerId, $zoneId) === null) {
                throw new RuntimeException(Copy::text('messages.users.site-creation.cloudflare-required'));
            }
        }
        $routing->ensureWorkerTunnel($workerId);
    }

    /**
     * Confirm a previous checkout cannot still be paid before replacing it.
     *
     * @param  string  $organization  Owning organization.
     * @param  int  $id  Previous purchase identifier.
     * @return PortalPurchase Verified previous attempt.
     */
    private function verifyRetry(string $organization, int $id): PortalPurchase
    {
        $previous = PortalPurchase::where('organization_id', $organization)->with('siteRequest')->findOrFail($id);
        if (! in_array($previous->state, ['released', 'unavailable'], true) || $previous->hold_release_pending
            || $previous->lease_expires_at?->isFuture() || $previous->siteRequest->site_id !== null) {
            throw ValidationException::withMessages(['checkout' => 'This order is not ready for a new checkout.']);
        }
        if ($previous->checkout_session_id === null) {
            if ($previous->stripe_customer_id !== null) {
                throw ValidationException::withMessages(['checkout' => 'The previous checkout could not be verified. Contact support before trying again.']);
            }

            return $previous;
        }
        $session = app(Stripe::class)->request('GET', '/checkout/sessions/'.$previous->checkout_session_id, requireEnabled: false);
        if (! is_string($previous->stripe_customer_id) || ($session['id'] ?? null) !== $previous->checkout_session_id
            || ($session['client_reference_id'] ?? null) !== $previous->reference
            || ($session['customer'] ?? null) !== $previous->stripe_customer_id
            || ($session['mode'] ?? null) !== 'subscription'
            || ($session['status'] ?? null) !== 'expired'
            || ($session['payment_status'] ?? null) !== 'unpaid') {
            throw ValidationException::withMessages(['checkout' => 'The previous checkout or payment could not be confirmed as expired. Contact support before trying again.']);
        }

        return $previous;
    }

    /**
     * Open or safely replay a subscription checkout using immutable terms, billed under the plan's Stripe product when linked.
     *
     * @param  PortalPurchase  $purchase  Held order.
     * @return void
     */
    public function openSession(PortalPurchase $purchase): void
    {
        $request = $purchase->siteRequest;
        $terms = $request->plan_snapshot;
        $organization = $purchase->organization;
        $product = ['name' => mb_substr($organization->name.' — '.$request->title, 0, 250)];
        if ($purchase->checkout_description !== null) {
            $product['description'] = $purchase->checkout_description;
        }
        $line = app(StripePlanCatalog::class)->lineItem($request) ?? ['price_data' => ['currency' => strtolower($terms['currency']),
            'unit_amount' => $terms['price'], 'recurring' => ['interval' => $terms['period'] === 'yearly' ? 'year' : 'month'],
            'product_data' => $product]];
        $result = app(Stripe::class)->request('POST', '/checkout/sessions', [
            'mode' => 'subscription', 'customer' => $purchase->stripe_customer_id, 'client_reference_id' => $purchase->reference,
            'success_url' => route('customer.billing.show', $purchase->organization_id).'?checkout=returned',
            'cancel_url' => route('customer.billing.show', $purchase->organization_id).'?checkout=cancelled',
            'expires_at' => $purchase->stripe_session_expires_at->timestamp,
            'line_items' => [['quantity' => 1] + $line],
            'subscription_data' => ['description' => $product['name'], 'metadata' => ['aeris_subscription_id' => (string) $request->subscription->id,
                'aeris_service_type' => $request->subscription->service_type, 'aeris_request_id' => (string) $request->id,
                'aeris_organization_id' => (string) $purchase->organization_id, 'aeris_plan_id' => (string) $request->portal_plan_id]],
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
