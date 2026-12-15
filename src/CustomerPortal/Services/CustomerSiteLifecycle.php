<?php

namespace MM\Aeris\CustomerPortal\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use MM\Aeris\Backups\Models\SiteBackup;
use MM\Aeris\Backups\Services\SiteBackups;
use MM\Aeris\CustomerPortal\Models\PortalSiteRequest;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Sites\Services\EnvironmentDeletionCleanup;
use MM\Aeris\Sites\Services\SiteEnvironmentOperations;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Services\AerisWorker;
use RuntimeException;
use Throwable;

class CustomerSiteLifecycle
{
    /**
     * Stop, recover or permanently remove sites whose billing policy is due.
     *
     * @return void
     */
    public function run(): void
    {
        PortalSiteRequest::query()->whereNotNull('site_id')
            ->where(fn (Builder $query) => $query->whereHas('subscription', fn (Builder $subscription) => $subscription
                ->whereNotNull('billing_issue_at')->orWhere('cancellation_effective_at', '<=', now()))
                ->orWhereNotNull('billing_stopped_environments')
                ->orWhere('billing_deletion_at', '<=', now()))
            ->orderBy('id')->chunkById(50, function ($requests): void {
                foreach ($requests as $request) {
                    if ($request->billing_deletion_at?->isPast()) {
                        app(CustomerBillingLifecycle::class)->reconcile($request->id);
                    }
                    $this->process($request->id);
                }
            });
    }

    /**
     * Apply the current billing state to one site's environments.
     *
     * @param  int  $requestId  Site request identifier.
     * @return void
     */
    public function process(int $requestId): void
    {
        $lease = (string) Str::uuid();
        $record = DB::transaction(function () use ($requestId, $lease): ?PortalSiteRequest {
            $request = PortalSiteRequest::whereKey($requestId)->lockForUpdate()->first();
            if (! $request || $request->site_id === null || ($request->billing_lease_expires_at?->isFuture() ?? false)) {
                return null;
            }
            $request->billing_lease_token = $lease;
            $request->billing_lease_expires_at = now()->addMinutes(10);
            $request->saveOrFail();

            return $request->fresh();
        });
        if (! $record) {
            return;
        }

        try {
            $record->refresh();
            if ($this->mustStop($record) && $record->billing_stopped_at === null) {
                $this->stopSite($record);
                $record->refresh();
            } elseif ($record->billing_stop_reason === 'payment_issue' && $record->billing_stopped_environments !== null
                && $record->subscription?->billing_issue_at === null) {
                $this->restartSite($record);
                $record->refresh();
            }
            if ($this->mustDelete($record)) {
                $this->deleteSite($record);
            }
        } catch (Throwable $exception) {
            PortalSiteRequest::whereKey($record->id)->where('billing_lease_token', $lease)
                ->update(['billing_recovery_note' => 'Site lifecycle cleanup needs reconciliation.']);
            CustomerFailureLog::record('request-billing.site-lifecycle', $exception);
        } finally {
            PortalSiteRequest::whereKey($record->id)->where('billing_lease_token', $lease)
                ->update(['billing_lease_token' => null, 'billing_lease_expires_at' => null]);
        }
    }

    /**
     * Stop each environment and record which ones Aeris may restart after payment recovery.
     *
     * @param  PortalSiteRequest  $record  Billing-locked request.
     * @return void
     */
    private function stopSite(PortalSiteRequest $record): void
    {
        $site = Site::with('environments.workerConnection')->findOrFail($record->site_id);
        app(SiteEnvironmentOperations::class)->assertSyncIdle($site);
        foreach ($site->environments()->orderByDesc('id')->get() as $environment) {
            $this->stopEnvironment($record, $environment);
        }
        $paymentIssue = $record->subscription?->billing_issue_at !== null;
        $record->subscription?->update(['billing_status' => $paymentIssue ? 'payment_issue' : 'cancelled']);
        PortalSiteRequest::whereKey($record->id)->update([
            'billing_stopped_at' => now(),
            'billing_stop_reason' => $paymentIssue ? 'payment_issue' : 'cancellation',
        ]);
    }

    /**
     * Stop one environment behind the same durable worker fence used by operator lifecycle actions.
     *
     * @param  PortalSiteRequest  $record  Billing-locked request.
     * @param  SiteEnvironment  $environment  Environment being stopped.
     * @return void
     */
    private function stopEnvironment(PortalSiteRequest $record, SiteEnvironment $environment): void
    {
        $marker = 'billing-stop:'.$record->id;
        $manifest = $record->billing_stopped_environments ?? [];
        $entry = collect($manifest)->firstWhere('environment_id', $environment->id);
        $before = $entry['status_before'] ?? $environment->status;
        if ($environment->worker_deletion_pending || in_array($environment->status, ['stopped', 'removed'], true)
            && $environment->worker_action_pending === null) {
            if ($entry === null) {
                $manifest[] = ['environment_id' => $environment->id, 'status_before' => $before, 'stopped_by_billing' => false];
                $record->update(['billing_stopped_environments' => $manifest]);
            }

            return;
        }
        if (! $environment->worker_claim_confirmed || $environment->worker_connection_id === null
            || ! is_string($environment->worker_site_slug)) {
            throw new RuntimeException('The billing stop could not be tied to a confirmed worker site.');
        }
        $this->saveManifestEntry($record, $environment->id, $before, false);
        $pending = $environment->worker_action_pending === $marker;
        if ($environment->worker_action_pending !== null && ! $pending) {
            throw new RuntimeException('Another worker operation must finish before billing can stop the site.');
        }
        $revision = DB::transaction(function () use ($environment, $marker, $pending): int {
            $current = SiteEnvironment::lockForUpdate()->findOrFail($environment->id);
            if ($current->worker_deletion_pending || $current->worker_action_pending !== ($pending ? $marker : null)) {
                throw new RuntimeException('The environment changed before billing could stop it.');
            }
            if (! $pending) {
                $current->update(['worker_action_pending' => $marker, 'status_revision' => $current->status_revision + 1]);
            }

            return $current->status_revision;
        });
        $worker = AerisWorker::forConnection(WorkerConnection::findOrFail($environment->worker_connection_id));
        if ($pending) {
            $observed = $worker->getSite($environment->worker_site_slug);
            $result = in_array($observed['status'], ['stopped', 'removed'], true)
                ? $observed : $worker->operateSite($environment->worker_site_slug, 'stop');
        } else {
            $result = $worker->operateSite($environment->worker_site_slug, 'stop');
        }
        if ($result['url'] !== $environment->url || $result['port'] !== $environment->port
            || ! SiteEnvironmentOperations::lifecycleResultMatches($environment->status, 'stop', $result['status'])) {
            throw new RuntimeException('The worker did not confirm the billing stop.');
        }
        DB::transaction(function () use ($environment, $revision, $marker, $result): void {
            $current = SiteEnvironment::lockForUpdate()->findOrFail($environment->id);
            if ($current->status_revision !== $revision || $current->worker_action_pending !== $marker) {
                throw new RuntimeException('The worker stop reservation changed before it could be recorded.');
            }
            $current->update(['worker_action_pending' => null, 'status' => $result['status'],
                'error' => $result['error'], 'status_revision' => $revision + 1]);
        });
        $stoppedByBilling = $before === 'ready' && $result['status'] === 'stopped';
        $this->saveManifestEntry($record, $environment->id, $before, $stoppedByBilling);
    }

    /**
     * Restart only environments confirmed as running before a resolved billing stop.
     *
     * @param  PortalSiteRequest  $record  Recovered request.
     * @return void
     */
    private function restartSite(PortalSiteRequest $record): void
    {
        $manifest = $record->billing_stopped_environments ?? [];
        foreach ($manifest as $entry) {
            if (($entry['stopped_by_billing'] ?? false) !== true) {
                continue;
            }
            $environment = SiteEnvironment::where('site_id', $record->site_id)->find($entry['environment_id'] ?? 0);
            if ($environment) {
                $this->startEnvironment($record, $environment);
            }
        }
        $record->subscription?->update(['billing_status' => 'active']);
        PortalSiteRequest::whereKey($record->id)->update(['billing_stopped_environments' => null,
            'billing_stopped_at' => null, 'billing_stop_reason' => null, 'billing_recovery_note' => null]);
    }

    /**
     * Restore one environment after rechecking payment and cancellation state.
     *
     * @param  PortalSiteRequest  $record  Recovered request.
     * @param  SiteEnvironment  $environment  Environment that Aeris stopped.
     * @return void
     */
    private function startEnvironment(PortalSiteRequest $record, SiteEnvironment $environment): void
    {
        $marker = 'billing-start:'.$record->id;
        $pending = $environment->worker_action_pending === $marker;
        if (! in_array($environment->status, ['stopped', 'removed'], true) && ! $pending) {
            return;
        }
        if ($environment->worker_deletion_pending || ! $environment->worker_claim_confirmed
            || $environment->worker_connection_id === null || ! is_string($environment->worker_site_slug)) {
            throw new RuntimeException('The recovered site environment is not safe to start.');
        }
        $revision = DB::transaction(function () use ($record, $environment, $marker, $pending): int {
            $request = PortalSiteRequest::whereKey($record->id)->lockForUpdate()->firstOrFail();
            $subscription = $request->subscription;
            if ($subscription?->billing_issue_at !== null || $subscription?->cancellation_effective_at?->isPast()
                || in_array($subscription?->billing_status, ['payment_issue', 'cancelled', 'deleted'], true)) {
                throw new RuntimeException('The billing issue was not resolved before restart.');
            }
            $current = SiteEnvironment::lockForUpdate()->findOrFail($environment->id);
            if ($current->worker_action_pending !== ($pending ? $marker : null) || $current->worker_deletion_pending) {
                throw new RuntimeException('Another worker operation must finish before payment recovery can restart the site.');
            }
            if (! $pending) {
                $current->update(['worker_action_pending' => $marker, 'status_revision' => $current->status_revision + 1]);
            }

            return $current->status_revision;
        });
        $worker = AerisWorker::forConnection(WorkerConnection::findOrFail($environment->worker_connection_id));
        if ($pending) {
            $observed = $worker->getSite($environment->worker_site_slug);
            $result = $observed['status'] === 'ready' ? $observed : $worker->operateSite($environment->worker_site_slug, 'start');
        } else {
            $result = $worker->operateSite($environment->worker_site_slug, 'start');
        }
        if ($result['url'] !== $environment->url || $result['port'] !== $environment->port || $result['status'] !== 'ready') {
            throw new RuntimeException('The worker did not confirm the payment recovery restart.');
        }
        DB::transaction(function () use ($environment, $revision, $marker, $result): void {
            $current = SiteEnvironment::lockForUpdate()->findOrFail($environment->id);
            if ($current->status_revision !== $revision || $current->worker_action_pending !== $marker) {
                throw new RuntimeException('The worker restart reservation changed before it could be recorded.');
            }
            $current->update(['worker_action_pending' => null, 'status' => 'ready', 'error' => $result['error'],
                'status_revision' => $revision + 1]);
        });
    }

    /**
     * Delete private backups and worker environments after payment and retention are rechecked.
     *
     * @param  PortalSiteRequest  $record  Request whose retention deadline passed.
     * @return void
     */
    private function deleteSite(PortalSiteRequest $record): void
    {
        if ($record->billing_retry_at?->isFuture() || $record->billing_recovery_note !== null
            || $record->billing_deletion_at === null || $record->billing_deletion_at->isFuture()
            || ($record->subscription?->billing_issue_at === null && ! $record->subscription?->cancellation_effective_at?->isPast())) {
            return;
        }
        $site = Site::with('environments.workerConnection')->findOrFail($record->site_id);
        app(SiteEnvironmentOperations::class)->assertSyncIdle($site);
        foreach ($site->environments()->orderByDesc('id')->get() as $environment) {
            $this->deleteEnvironment($environment);
        }
        foreach (SiteBackup::where('site_id', $site->id)->orderBy('id')->get() as $backup) {
            app(SiteBackups::class)->delete($backup);
        }
        DB::transaction(function () use ($record, $site): void {
            $request = PortalSiteRequest::whereKey($record->id)->lockForUpdate()->firstOrFail();
            if ($request->billing_deletion_at === null || $request->billing_deletion_at->isFuture()
                || ($request->subscription?->billing_issue_at === null && ! $request->subscription?->cancellation_effective_at?->isPast())) {
                throw new RuntimeException('The billing deletion policy changed before final cleanup.');
            }
            $current = Site::lockForUpdate()->findOrFail($site->id);
            if ($current->environments()->exists()) {
                throw new RuntimeException('Worker environments remain after billing cleanup.');
            }
            $current->deleteOrFail();
            $request->subscription?->update(['billing_status' => 'deleted']);
            $request->update(['site_id' => null, 'billing_deletion_at' => null,
                'billing_stopped_environments' => null, 'billing_recovery_note' => null]);
        });
    }

    /**
     * Remove one worker environment only after its routes and owned hostnames are cleaned.
     *
     * @param  SiteEnvironment  $environment  Environment being permanently deleted.
     * @return void
     */
    private function deleteEnvironment(SiteEnvironment $environment): void
    {
        $current = SiteEnvironment::findOrFail($environment->id);
        if ($current->worker_deletion_pending) {
            $revision = $current->status_revision;
        } else {
            $fence = $current->worker_action_pending;
            if ($fence === null) {
                $fence = 'billing-cleanup:'.Str::uuid();
                DB::transaction(function () use ($current, $fence): void {
                    $locked = SiteEnvironment::lockForUpdate()->findOrFail($current->id);
                    if ($locked->worker_action_pending !== null || $locked->worker_deletion_pending) {
                        throw new RuntimeException('Another environment operation must finish before billing deletion.');
                    }
                    $locked->update(['worker_action_pending' => $fence, 'status_revision' => $locked->status_revision + 1]);
                });
            } elseif (! str_starts_with($fence, 'billing-cleanup:')) {
                throw new RuntimeException('Another environment operation must finish before billing deletion.');
            }
            $revision = app(EnvironmentDeletionCleanup::class)->prepareWorkerDeletion($current->id, $fence, true);
        }
        if ($current->worker_connection_id === null || ! is_string($current->worker_site_slug)) {
            throw new RuntimeException('The original worker environment is unavailable for billing deletion.');
        }
        $worker = AerisWorker::forConnection(WorkerConnection::findOrFail($current->worker_connection_id));
        $worker->deleteSite($current->worker_site_slug, $current->worker_site_slug);
        DB::transaction(function () use ($current, $revision): void {
            $locked = SiteEnvironment::lockForUpdate()->findOrFail($current->id);
            if (! $locked->worker_deletion_pending || $locked->status_revision !== $revision
                || $locked->worker_connection_id !== $current->worker_connection_id
                || $locked->worker_site_slug !== $current->worker_site_slug) {
                throw new RuntimeException('The worker deletion reservation changed before it could be recorded.');
            }
            $locked->deleteOrFail();
        });
    }

    /**
     * Persist the original status and whether this process actually stopped an environment.
     *
     * @param  PortalSiteRequest  $record  Billing-locked request.
     * @param  int  $environmentId  Environment identifier.
     * @param  string  $before  Original worker status.
     * @param  bool  $stoppedByBilling  Whether payment recovery may restart it.
     * @return void
     */
    private function saveManifestEntry(PortalSiteRequest $record, int $environmentId, string $before, bool $stoppedByBilling): void
    {
        $current = PortalSiteRequest::whereKey($record->id)->firstOrFail();
        $manifest = $current->billing_stopped_environments ?? [];
        $found = false;
        foreach ($manifest as &$entry) {
            if (($entry['environment_id'] ?? null) === $environmentId) {
                $entry['status_before'] ??= $before;
                $entry['stopped_by_billing'] = ($entry['stopped_by_billing'] ?? false) || $stoppedByBilling;
                $found = true;
                break;
            }
        }
        unset($entry);
        if (! $found) {
            $manifest[] = ['environment_id' => $environmentId, 'status_before' => $before,
                'stopped_by_billing' => $stoppedByBilling];
        }
        $current->update(['billing_stopped_environments' => $manifest]);
        $record->billing_stopped_environments = $manifest;
    }

    /**
     * Determine whether a delinquency or effective cancellation requires stopping.
     *
     * @param  PortalSiteRequest  $record  Current request.
     * @return bool Whether all running environments must stop.
     */
    private function mustStop(PortalSiteRequest $record): bool
    {
        $subscription = $record->subscription;

        return $subscription?->billing_issue_at !== null || $subscription?->billing_status === 'cancelled'
            || ($subscription?->cancellation_effective_at !== null && $subscription->cancellation_effective_at->isPast());
    }

    /**
     * Confirm a due retention date still has an unresolved billing or cancellation cause.
     *
     * @param  PortalSiteRequest  $record  Current request.
     * @return bool Whether permanent deletion can proceed.
     */
    private function mustDelete(PortalSiteRequest $record): bool
    {
        return $record->billing_deletion_at !== null && $record->billing_deletion_at->isPast()
            && ($record->subscription?->billing_issue_at !== null || $record->subscription?->cancellation_effective_at?->isPast());
    }
}
