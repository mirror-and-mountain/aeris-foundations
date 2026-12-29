<?php

namespace MM\Aeris\CustomerPortal\Services;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use MM\Aeris\Applications\ApplicationRegistry;
use MM\Aeris\CustomerPortal\Models\PortalPurchase;
use MM\Aeris\CustomerPortal\Models\PortalSiteRequest;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareRoute;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareRouting;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareSettingsLock;
use MM\Aeris\Portal\Services\PortalMail;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Sites\Services\OrganizationSiteProvisioner;
use MM\Aeris\Sites\Services\ResourcePlans;
use MM\Aeris\Sites\Services\SiteEnvironmentOperations;
use MM\Aeris\Sites\Services\SiteProvisioningFailed;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\Models;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Services\AerisWorker;
use RuntimeException;
use Throwable;

class CustomerFulfillment
{
    /**
     * Save administrator credentials once, after rechecking ownership and payment.
     *
     * Card orders require confirmed payment. Invoice and complimentary orders only require their live
     * capacity reservation; an expired reservation is released so the customer can order again.
     *
     * @param  int  $id  Confirmed purchase identifier.
     * @param  array<string, string>  $data  Validated credentials, encrypted only while provisioning; empty for applications without an administrator.
     * @param  Closure  $authorize  Recheck organization ownership under transaction.
     * @return void
     */
    public function completeSetup(int $id, #[\SensitiveParameter] array $data, Closure $authorize): void
    {
        app(CloudflareSettingsLock::class)->synchronized(function () use ($id, $data, $authorize): void {
            DB::transaction(function () use ($id, $data, $authorize): void {
                $authorize();
                $purchase = PortalPurchase::whereKey($id)->lockForUpdate()->firstOrFail();
                $siteRequest = $purchase->siteRequest()->lockForUpdate()->firstOrFail();
                $invoice = $siteRequest->paidWithoutCheckout();
                abort_unless($purchase->state === 'awaiting_setup' && $siteRequest->site_id === null
                    && ! $purchase->lease_expires_at?->isFuture()
                    && ($invoice ? $purchase->payment_confirmed_at === null
                        : $purchase->payment_confirmed_at !== null && $purchase->stripe_subscription_id !== null
                            && $siteRequest->subscription?->billing_status === 'active'
                            && ! $siteRequest->subscription->cancellation_effective_at?->isPast()), 409);
                if ($invoice && (! $purchase->hold_expires_at?->isFuture() || $purchase->hold_release_pending
                    || ! $purchase->checkout_expires_at?->isFuture())) {
                    $purchase->update(['state' => 'release_pending', 'admin_password' => null, 'reserved_slug' => null,
                        'recovery_note' => 'The capacity reservation expired before administrator setup. Place a new order.']);
                    $siteRequest->update(['status' => 'expired']);

                    return;
                }
                if (! $purchase->hold_expires_at?->isFuture() || $purchase->hold_release_pending) {
                    $note = 'The paid order capacity reservation expired before administrator setup. Support must secure fresh capacity and recover the order or arrange a refund. Do not purchase again.';
                    $purchase->update(['state' => 'refund_required', 'admin_password' => null,
                        'recovery_note' => $note, 'hold_release_pending' => true]);
                    $siteRequest->update(['status' => 'recovery_required', 'review_note' => $note]);

                    return;
                }
                $administrator = app(ApplicationRegistry::class)->requiresAdministrator($siteRequest->application);
                $siteRequest->update(['admin_user' => $administrator ? $data['admin_user'] : null,
                    'admin_email' => $administrator ? strtolower($data['admin_email']) : null, 'status' => 'paid']);
                $purchase->update(['admin_password' => $administrator ? $data['password'] : null, 'setup_completed_at' => now(), 'state' => 'paid']);
            });
            $this->advanceLocked($id, false);
        });
    }

    /**
     * Cancel an unpaid order after releasing any checkout and worker reservation.
     *
     * @param  int  $id  Purchase identifier.
     * @param  Closure  $authorize  Recheck the actor under the database transaction.
     * @return bool Whether cancellation was confirmed.
     */
    public function cancelOrder(int $id, Closure $authorize): bool
    {
        return app(CloudflareSettingsLock::class)->synchronized(function () use ($id, $authorize): bool {
            DB::transaction($authorize);
            $this->advanceLocked($id, true);

            return DB::transaction(function () use ($id, $authorize): bool {
                $authorize();
                $purchase = PortalPurchase::whereKey($id)->lockForUpdate()->firstOrFail();
                if ($purchase->state === 'cancelled') {
                    return true;
                }
                if (! in_array($purchase->state, ['released', 'unavailable'], true) || $purchase->hold_release_pending) {
                    return false;
                }
                $purchase->update(['state' => 'cancelled']);
                $purchase->siteRequest()->update(['status' => 'cancelled']);

                return true;
            });
        });
    }

    /**
     * Return a recovery order to provisioning once every held environment exists on its worker.
     *
     * Fulfilment then re-observes the environments, publishes any missing addresses and marks the
     * order ready, starting invoice billing where applicable. Orders missing environments cannot resume
     * because their capacity reservation has been released.
     *
     * @param  int  $id  Purchase identifier.
     * @param  Closure  $authorize  Recheck the operator under the database transaction.
     * @return string The order state after one fulfilment pass.
     */
    public function resumeOrder(int $id, Closure $authorize): string
    {
        return app(CloudflareSettingsLock::class)->synchronized(function () use ($id, $authorize): string {
            DB::transaction(function () use ($id, $authorize): void {
                $authorize();
                $purchase = PortalPurchase::whereKey($id)->lockForUpdate()->firstOrFail();
                $request = $purchase->siteRequest()->lockForUpdate()->firstOrFail();
                abort_unless($this->resumable($purchase), 409);
                $purchase->update(['state' => 'submitted', 'recovery_note' => null, 'lease_token' => null, 'lease_expires_at' => null]);
                $request->update(['status' => 'provisioning', 'review_note' => null]);
            });
            $this->advanceLocked($id, false);

            return PortalPurchase::whereKey($id)->value('state');
        });
    }

    /**
     * Determine whether a recovery order already has every held environment confirmed on its worker.
     *
     * @param  PortalPurchase  $purchase  Order in recovery.
     * @return bool Whether provisioning can resume without new capacity.
     */
    public function resumable(PortalPurchase $purchase): bool
    {
        $request = $purchase->siteRequest;
        if ($purchase->state !== 'refund_required' || $request?->site_id === null || ! is_array($purchase->hold_environments)
            || (! $request->paidWithoutCheckout() && $purchase->payment_confirmed_at === null)) {
            return false;
        }
        $confirmed = SiteEnvironment::where('site_id', $request->site_id)->where('worker_claim_confirmed', true)->pluck('name')->all();

        return array_diff(array_keys($purchase->hold_environments), $confirmed) === [];
    }

    /**
     * Advance one paid order under a durable, expiring execution lease.
     *
     * @param  int  $id  Purchase identifier.
     * @param  bool  $cancel  Request expiration before the normal checkout deadline.
     * @return void
     */
    public function advance(int $id, bool $cancel = false): void
    {
        app(CloudflareSettingsLock::class)->synchronized(fn () => $this->advanceLocked($id, $cancel));
    }

    /**
     * Advance a purchase after acquiring the Cloudflare settings lock.
     *
     * @param  int  $id  Purchase identifier.
     * @param  bool  $cancel  Request expiration before the normal checkout deadline.
     * @return void
     */
    private function advanceLocked(int $id, bool $cancel): void
    {
        $token = (string) Str::uuid();
        $purchase = DB::transaction(function () use ($id, $token): ?PortalPurchase {
            $current = PortalPurchase::whereKey($id)->lockForUpdate()->first();
            if (! $current || ($current->lease_expires_at && $current->lease_expires_at->isFuture())) {
                return null;
            }
            $current->update(['lease_token' => $token, 'lease_expires_at' => now()->addMinutes(10)]);

            return $current;
        });
        if (! $purchase) {
            return;
        }
        try {
            if ((in_array($purchase->state, ['selecting', 'holding', 'checkout', 'checkout_uncertain'], true)
                || ($purchase->state === 'awaiting_setup' && $purchase->payment_confirmed_at === null))
                && ($cancel || $purchase->checkout_expires_at?->isPast())) {
                $this->expireCheckout($purchase);
                $purchase->refresh();
            }
            if (in_array($purchase->state, ['release_pending', 'hold_release_pending'], true) || $purchase->hold_release_pending) {
                $this->release($purchase);
                $purchase->refresh();
            }
            if ($purchase->state === 'paid') {
                $this->root($purchase);
                $purchase->refresh();
            } elseif ($purchase->state === 'provisioning') {
                $this->recover($purchase, 'Provisioning was interrupted; inspect the retained worker site and refund if it cannot be recovered.');
            }
            if ($purchase->state === 'waiting_root') {
                $this->children($purchase);
                $purchase->refresh();
            }
            if ($purchase->state === 'submitted') {
                $this->observe($purchase);
            }
            $purchase->refresh();
            if ($purchase->state === 'refund_required' && $purchase->notification_status !== 'sent') {
                $this->notifyRecovery($purchase);
            }
        } catch (Throwable $exception) {
            CustomerFailureLog::record('fulfillment.advance', $exception, $purchase->id);
            $purchase->refresh();
            if (in_array($purchase->state, ['paid', 'provisioning', 'waiting_root', 'submitted'], true)) {
                $this->recover($purchase, 'Paid provisioning could not be confirmed. Inspect the worker and arrange recovery or a refund.');
            } else {
                $purchase->update(['recovery_note' => 'Checkout or capacity release could not be confirmed. Reconciliation is pending.']);
            }
        } finally {
            PortalPurchase::whereKey($id)->where('lease_token', $token)->update(['lease_token' => null, 'lease_expires_at' => null]);
        }
    }

    /**
     * Expire open checkout before releasing its capacity; never trust a success redirect.
     *
     * @param  PortalPurchase  $purchase  Leased checkout.
     * @return void
     */
    private function expireCheckout(PortalPurchase $purchase): void
    {
        if ($purchase->checkout_session_id !== null) {
            try {
                $stripe = app(Stripe::class);
                $path = '/checkout/sessions/'.$purchase->checkout_session_id;
                $session = $stripe->request('GET', $path, requireEnabled: false);
                if (($session['customer'] ?? null) !== $purchase->stripe_customer_id
                    || ($session['client_reference_id'] ?? null) !== $purchase->reference) {
                    throw new RuntimeException('Checkout ownership mismatch.');
                }
                if (($session['payment_status'] ?? null) === 'paid') {
                    if ($purchase->hold_expires_at?->isPast()) {
                        $updated = PortalPurchase::whereKey($purchase->id)->whereIn('state', ['selecting', 'holding', 'checkout', 'checkout_uncertain'])
                            ->update(['state' => 'refund_required', 'admin_password' => null, 'checkout_url' => null,
                                'recovery_note' => 'Payment is reported but its signed fulfillment event was not received before the hold expired. Inspect and refund or recover.',
                                'hold_release_pending' => true]);
                        if ($updated) {
                            $purchase->siteRequest->update(['status' => 'recovery_required']);
                        }
                    }

                    return;
                }
                if (($session['status'] ?? null) === 'open') {
                    $session = $stripe->request('POST', $path.'/expire', idempotencyKey: 'aeris-expire-'.$purchase->reference, requireEnabled: false);
                }
                if (($session['status'] ?? null) !== 'expired' && ! $purchase->hold_expires_at?->isPast()) {
                    return;
                }
            } catch (Throwable $exception) {
                CustomerFailureLog::record('fulfillment.expire_checkout', $exception, $purchase->id);
                if (! $purchase->hold_expires_at?->isPast()) {
                    return;
                }
            }
        }
        $updated = PortalPurchase::whereKey($purchase->id)
            ->where(fn ($query) => $query->whereIn('state', ['selecting', 'holding', 'checkout', 'checkout_uncertain'])
                ->orWhere(fn ($query) => $query->where('state', 'awaiting_setup')->whereNull('payment_confirmed_at')))
            ->update(['state' => 'release_pending', 'admin_password' => null, 'checkout_url' => null]);
        if ($updated) {
            $purchase->siteRequest->update(['status' => 'expired']);
        }
    }

    /**
     * Submit the root environment against the exact worker hold.
     *
     * @param  PortalPurchase  $purchase  Paid leased order.
     * @return void
     */
    private function root(PortalPurchase $purchase): void
    {
        if (! $purchase->hold_expires_at?->isFuture() || $purchase->hold_release_pending) {
            $this->recover($purchase, 'The paid order capacity reservation expired before provisioning. Support must secure fresh capacity and recover the order or arrange a refund.');

            return;
        }
        $request = $purchase->siteRequest;
        $terms = $request->plan_snapshot;
        $environments = $terms['environments'];
        $root = 'production';
        $plan = array_map(fn ($size) => $size['allocation'], $environments);
        $administrator = app(ApplicationRegistry::class)->requiresAdministrator($request->application);
        if (! ResourcePlans::valid($plan) || ($administrator && (! is_string($purchase->admin_password) || $purchase->admin_password === ''))) {
            throw new RuntimeException('Invalid paid provisioning terms.');
        }
        $purchase->update(['state' => 'provisioning']);
        try {
            $this->provisionRoot($purchase, $request, $root, $plan, $environments[$root]);
        } catch (SiteProvisioningFailed $exception) {
            if (! $exception->routing) {
                throw $exception;
            }
            // The worker confirmed the site; its public route is retried while the order is observed.
            CustomerFailureLog::record('fulfillment.route', $exception, $purchase->id, $exception->site->rootEnvironment?->id);
        }
        $purchase->update(['state' => 'waiting_root']);
    }

    /**
     * Create the root site against the order's worker hold.
     *
     * @param  PortalPurchase  $purchase  Paid leased order.
     * @param  PortalSiteRequest  $request  Order terms.
     * @param  string  $root  Root environment name.
     * @param  array<string, array<string, int>>  $plan  Environment allocations.
     * @param  array<string, mixed>  $size  Root environment size terms.
     * @return void
     */
    private function provisionRoot(PortalPurchase $purchase, PortalSiteRequest $request, string $root, array $plan, array $size): void
    {
        app(OrganizationSiteProvisioner::class)->create($purchase->organization, [
            'slug' => $request->slug, 'application' => $request->application, 'title' => $request->title, 'environment' => $root,
            'worker_connection_id' => $purchase->worker_connection_id, 'admin_user' => $request->admin_user,
            'admin_email' => $request->admin_email, 'password' => $purchase->admin_password,
            'cloudflare_zone_id' => $request->plan_snapshot['cloudflare_zone_id'] ?? null,
        ], $plan, $size, reserved: function (Site $site) use ($purchase): void {
            $request = $purchase->siteRequest()->lockForUpdate()->firstOrFail();
            if ($request->site_id !== null) {
                throw new RuntimeException('Purchase already has a site.');
            }
            $request->update(['site_id' => $site->id, 'status' => 'provisioning']);
        }, resourceHoldId: $purchase->hold_id);
    }

    /**
     * Observe the root and submit each remaining held environment once it is ready.
     *
     * @param  PortalPurchase  $purchase  Leased paid order.
     * @return void
     */
    private function children(PortalPurchase $purchase): void
    {
        $request = $purchase->siteRequest()->firstOrFail();
        $site = Site::with('rootEnvironment')->findOrFail($request->site_id);
        $root = $site->rootEnvironment;
        $worker = AerisWorker::forConnection(WorkerConnection::findOrFail($purchase->worker_connection_id));
        $status = $worker->getSite($root->worker_site_slug);
        $this->confirmEnvironment($root, $status, $purchase->hold_environments[$root->name]);
        if ($status['status'] === 'failed') {
            throw new RuntimeException('Root environment failed.');
        }
        if ($status['status'] !== 'ready') {
            return;
        }
        foreach ($purchase->hold_environments as $name => $held) {
            if ($name === $root->name) {
                continue;
            }
            $environment = $site->environments()->where('name', $name)->first();
            if ($environment?->worker_claim_confirmed) {
                if ($environment->pending_url) {
                    $this->publish($purchase, $environment);
                }

                continue;
            }
            if ($environment) {
                try {
                    $existing = $worker->getSite($held['slug']);
                    $pendingUrl = $environment->pending_url;
                    $this->confirmEnvironment($environment, $existing, $held, $root->worker_site_slug, true);
                    if ($pendingUrl) {
                        $this->publish($purchase, $environment->fresh());
                    }

                    continue;
                } catch (RuntimeException $exception) {
                    if ($exception->getCode() !== 404) {
                        throw $exception;
                    }
                }
            } else {
                $environment = $this->reserveChild($purchase, $site, $name, $held);
            }
            $payload = ['slug' => $held['slug'], 'application' => $site->application, 'theme_slug' => $site->slug, 'environment' => $name,
                'source_site_slug' => $root->worker_site_slug, 'source' => 'site', 'title' => $site->title,
                'auto_port' => true, 'port' => 0, 'resources' => $held['resources'], 'resource_hold_id' => $purchase->hold_id];
            if (app(ApplicationRegistry::class)->requiresAdministrator($site->application)) {
                $payload += ['admin_user' => $request->admin_user, 'admin_email' => $request->admin_email,
                    'admin_password' => $purchase->admin_password];
            }
            if (isset($held['size_id'])) {
                $payload['size_id'] = $held['size_id'];
            }
            if ($environment->pending_url) {
                $payload += ['public_url' => $environment->pending_url, 'managed_ingress' => true];
            }
            $pendingUrl = $environment->pending_url;
            $result = $worker->createSite($payload);
            $this->confirmEnvironment($environment, $result, $held, $root->worker_site_slug, true);
            if ($pendingUrl) {
                $this->publish($purchase, $environment->fresh());
            }
        }
        $purchase->update(['state' => 'submitted', 'admin_password' => null, 'hold_release_pending' => true]);
        $request->update(['status' => 'submitted']);
        $this->release($purchase);
    }

    /**
     * Reserve a child environment and its managed address before contacting the worker.
     *
     * @param  PortalPurchase  $purchase  Paid order.
     * @param  Site  $site  Retained site.
     * @param  string  $name  Environment type.
     * @param  array<string, mixed>  $held  Exact held allocation.
     * @return SiteEnvironment
     */
    private function reserveChild(PortalPurchase $purchase, Site $site, string $name, array $held): SiteEnvironment
    {
        $routing = app(CloudflareRouting::class);
        $url = $routing->siteUrl($site->slug, $name, $purchase->worker_connection_id, $site->cloudflare_zone_id);
        if ($url === null) {
            throw new RuntimeException(Copy::text('messages.users.site-creation.cloudflare-required'));
        }
        $routing->ensureWorkerTunnel($purchase->worker_connection_id);

        return DB::transaction(function () use ($purchase, $site, $name, $held, $routing, $url): SiteEnvironment {
            Models::organization()::whereKey($purchase->organization_id)->lockForUpdate()->firstOrFail();
            $site = Site::whereKey($site->id)->lockForUpdate()->firstOrFail();
            if ($routing->siteUrl($site->slug, $name, $purchase->worker_connection_id, $site->cloudflare_zone_id) !== $url) {
                throw new RuntimeException('Routing policy changed.');
            }
            $environment = $site->environments()->create(['name' => $name, 'worker_site_slug' => $held['slug'],
                'worker_connection_id' => $purchase->worker_connection_id, 'worker_claim_confirmed' => false,
                'status' => 'provisioning', 'pending_url' => $url, 'resource_allocation' => $held['resources'],
                'size_snapshot' => ['id' => $purchase->siteRequest->plan_snapshot['environments'][$name]['id'] ?? null,
                    'name' => $purchase->siteRequest->plan_snapshot['environments'][$name]['name'], 'allocation' => $held['resources']]]);
            if ($url !== null) {
                app(SiteEnvironmentOperations::class)->reserveAddress($environment, $url);
            }

            return $environment;
        });
    }

    /**
     * Confirm a worker response against the exact held identity and allocation.
     *
     * @param  SiteEnvironment  $environment  Local reservation.
     * @param  array<string, mixed>  $status  Verified worker status.
     * @param  array<string, mixed>  $held  Expected reservation.
     * @param  string|null  $source  Expected parent slug.
     * @param  bool  $preservePending  Retain the routing fence until publication succeeds.
     * @return void
     */
    private function confirmEnvironment(SiteEnvironment $environment, array $status, array $held, ?string $source = null, bool $preservePending = false): void
    {
        if (($status['slug'] ?? null) !== $held['slug'] || ($status['environment'] ?? null) !== $environment->name
            || ($status['resources'] ?? null) != $held['resources']
            || (isset($held['size_id']) && ($status['size_id'] ?? null) !== $held['size_id'])
            || ($source !== null && ($status['source_site_slug'] ?? null) !== $source)) {
            throw new RuntimeException('Worker environment does not match the held reservation.');
        }
        $environment->forceFill(['worker_claim_confirmed' => true, 'port' => $status['port'], 'url' => $status['url'],
            'status' => $status['status'], 'error' => $status['error'],
            'pending_url' => $preservePending ? $environment->pending_url : null])->saveOrFail();
    }

    /**
     * Observe accepted environments without treating acceptance as readiness.
     *
     * @param  PortalPurchase  $purchase  Submitted order.
     * @return void
     */
    private function observe(PortalPurchase $purchase): void
    {
        $site = Site::with('environments')->findOrFail($purchase->siteRequest->site_id);
        $worker = AerisWorker::forConnection(WorkerConnection::findOrFail($purchase->worker_connection_id));
        $ready = true;
        foreach ($site->environments as $environment) {
            $status = $worker->getSite($environment->worker_site_slug);
            $this->confirmEnvironment($environment, $status, $purchase->hold_environments[$environment->name],
                $environment->id === $site->rootEnvironment?->id ? null : $site->rootEnvironment?->worker_site_slug);
            if ($status['status'] === 'failed') {
                throw new RuntimeException('An environment failed.');
            }
            $ready = $ready && $status['status'] === 'ready'
                && (! $this->needsRoute($environment->fresh()) || $this->publish($purchase, $environment->fresh()));
        }
        if ($ready && $site->environments->count() === count($purchase->hold_environments)) {
            $purchase->update(['state' => 'ready', 'reserved_slug' => null]);
            $request = $purchase->siteRequest;
            $subscription = $request->subscription;
            $startBilling = $request->paysByInvoice() && in_array($subscription->billing_status, [null, 'not_configured'], true);
            $request->update(['status' => 'ready'] + ($startBilling ? ['billing_retry_at' => now()] : []));
            if ($startBilling) {
                $subscription->update(['billing_status' => 'setup_pending',
                    'invoice_due_days' => $subscription->invoice_due_days ?? $this->invoiceDueDays()]);
            } elseif ($subscription->isComplimentary() && in_array($subscription->billing_status, [null, 'not_configured'], true)) {
                $subscription->update(['billing_status' => 'active']);
            }
        }
    }

    /**
     * Publish an environment's managed address, leaving a visible route issue when Cloudflare cannot confirm it.
     *
     * @param  PortalPurchase  $purchase  Order being fulfilled.
     * @param  SiteEnvironment  $environment  Worker-confirmed environment.
     * @return bool Whether the address was published.
     */
    private function publish(PortalPurchase $purchase, SiteEnvironment $environment): bool
    {
        try {
            app(CloudflareRouting::class)->publishSite($environment);
            $environment->forceFill(['pending_url' => null])->saveOrFail();

            return true;
        } catch (RuntimeException $exception) {
            CustomerFailureLog::record('fulfillment.route', $exception, $purchase->id, $environment->id);

            return false;
        }
    }

    /**
     * Determine whether a managed address still needs publishing.
     *
     * @param  SiteEnvironment  $environment  Worker-confirmed environment.
     * @return bool Whether publishing must be attempted.
     */
    private function needsRoute(SiteEnvironment $environment): bool
    {
        return $environment->pending_url !== null || (str_starts_with($environment->url ?? '', 'https://')
            && ! CloudflareRoute::where('site_environment_id', $environment->id)->where('kind', 'site')->where('state', 'configured')->exists());
    }

    /**
     * Record a paid failure and release remaining unused capacity where possible.
     *
     * @param  PortalPurchase  $purchase  Failed paid order.
     * @param  string  $note  Non-sensitive recovery guidance.
     * @return void
     */
    private function recover(PortalPurchase $purchase, string $note): void
    {
        if ($purchase->siteRequest->paidWithoutCheckout()) {
            $note = 'Provisioning could not be completed. Inspect the worker and recover or cancel this invoice order; no invoice has been issued.';
        }
        $purchase->update(['state' => 'refund_required', 'admin_password' => null, 'checkout_url' => null,
            'recovery_note' => $note, 'hold_release_pending' => true]);
        $purchase->siteRequest->update(['status' => 'recovery_required', 'review_note' => $note]);
        $this->release($purchase);
    }

    /**
     * Release unused worker capacity, retaining visible retry state on failure.
     *
     * @param  PortalPurchase  $purchase  Order holding capacity.
     * @return void
     */
    private function release(PortalPurchase $purchase): void
    {
        try {
            if ($purchase->worker_connection_id !== null) {
                AerisWorker::forConnection(WorkerConnection::findOrFail($purchase->worker_connection_id))->releaseResourceHold($purchase->hold_id);
            }
            PortalPurchase::whereKey($purchase->id)->update(['hold_release_pending' => false]);
            $released = PortalPurchase::whereKey($purchase->id)->whereIn('state', ['release_pending', 'hold_release_pending'])
                ->update(['state' => 'released', 'reserved_slug' => null, 'admin_password' => null]);
            if ($released) {
                $purchase->siteRequest()->whereIn('status', ['checkout', 'expired'])->update(['status' => 'expired']);
            }
        } catch (Throwable $exception) {
            CustomerFailureLog::record('fulfillment.release_hold', $exception, $purchase->id);
            $note = $purchase->recovery_note;
            $releaseNote = 'The worker did not confirm capacity release. Retry is pending.';
            $purchase->update(['hold_release_pending' => true,
                'recovery_note' => $note && str_contains($note, $releaseNote) ? $note : ($note ? $note.' ' : '').$releaseNote]);
        }
    }

    /**
     * Alert operators to paid failures without including provisioning credentials.
     *
     * @param  PortalPurchase  $purchase  Order requiring recovery.
     * @return void
     */
    private function notifyRecovery(PortalPurchase $purchase): void
    {
        try {
            $recipients = Models::user()::where('role', 'super_admin')->pluck('email')->all();
            if ($recipients === []) {
                throw new RuntimeException('No operator recipients.');
            }
            $url = route('billing-recovery.show', $purchase->id);
            $invoice = $purchase->siteRequest?->paidWithoutCheckout() === true;
            $body = $invoice ? "A customer invoice order needs attention. No invoice has been issued; resume or cancel it once the issue is fixed:\n\n"
                : "A paid customer order requires recovery or refund:\n\n";
            app(PortalMail::class)->raw('operator', $body.$url, fn ($message) => $message->to($recipients)
                ->subject($invoice ? 'Customer order needs attention' : 'Customer payment recovery required'));
            $purchase->update(['notification_status' => 'sent']);
        } catch (Throwable $exception) {
            CustomerFailureLog::record('fulfillment.notify_recovery', $exception, $purchase->id);
            $purchase->update(['notification_status' => 'failed']);
        }
    }

    /**
     * Retry durable work without depending on the customer UI feature flag.
     *
     * @return void
     */
    public function runPending(): void
    {
        foreach (PortalPurchase::whereIn('state', ['paid', 'provisioning', 'waiting_root', 'submitted', 'release_pending', 'hold_release_pending'])
            ->orWhere(fn ($query) => $query->whereIn('state', ['selecting', 'holding', 'checkout', 'checkout_uncertain'])
                ->where('checkout_expires_at', '<=', now()))
            ->orWhere(fn ($query) => $query->where('state', 'awaiting_setup')->whereNull('payment_confirmed_at')
                ->where('checkout_expires_at', '<=', now()))
            ->orWhere(fn ($query) => $query->where('state', 'refund_required')->where('notification_status', '!=', 'sent'))
            ->orWhere('hold_release_pending', true)->orderBy('updated_at')->limit(100)->pluck('id') as $id) {
            $this->advance($id);
        }
    }

    /**
     * Read the operator's invoice payment deadline, falling back to 14 days.
     *
     * @return int Days until each emailed invoice is due.
     */
    private function invoiceDueDays(): int
    {
        $days = app(CustomerSettings::class)->values()['invoice_due_days'] ?? 14;

        return is_numeric($days) && (int) $days >= 1 && (int) $days <= 90 ? (int) $days : 14;
    }
}
