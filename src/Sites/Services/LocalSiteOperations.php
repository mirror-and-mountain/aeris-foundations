<?php

namespace MM\Aeris\Sites\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use MM\Aeris\Alerts\Services\AlertEvents;
use MM\Aeris\Portal\Services\OperationTelemetry;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Services\AerisWorker;
use RuntimeException;

class LocalSiteOperations
{
    /**
     * Create the service with its dependencies.
     *
     * @param  LocalSiteRegistry  $registry
     * @return void
     */
    public function __construct(private LocalSiteRegistry $registry) {}

    /**
     * Operate a confirmed local site and synchronize its original environment.
     *
     * @param  Site  $site
     * @param  string  $action
     * @return void
     */
    public function operate(Site $site, string $action): void
    {
        $this->assertLocalSite($site);
        $environment = $site->rootEnvironment;
        $operation = (string) Str::uuid();
        OperationTelemetry::lifecycle('requested', $action, $site->id, $environment->id, $environment->worker_connection_id);
        try {
            $result = $this->workerFor($site)->operateSite($site->slug, $action);
            $expected = $environment->status === 'failed' && $action !== 'start'
                ? 'failed' : ['start' => 'ready', 'stop' => 'stopped', 'remove' => 'removed'][$action];
            if (($environment->port !== null && $result['port'] !== $environment->port)
                || ($environment->url !== null && $result['url'] !== $environment->url) || $result['status'] !== $expected) {
                throw new RuntimeException(Copy::text('messages.sites.environments.actions.the-worker-returned-an-unexpected-environment-state'));
            }
            DB::transaction(function () use ($result, $environment, $action, $operation): void {
                $this->registry->sync($result, $environment->worker_connection_id);
                $current = $environment->fresh();
                if ($current === null || $current->worker_connection_id !== $environment->worker_connection_id
                    || $current->worker_site_slug !== $environment->worker_site_slug || $current->worker_action_pending
                    || $current->worker_deletion_pending || $current->status !== $result['status']) {
                    throw new RuntimeException(Copy::text('messages.sites.environments.actions.the-worker-returned-an-unexpected-environment-state'));
                }
                app(AlertEvents::class)->lifecycle($current, $action, true, $operation);
            });
        } catch (\Throwable $exception) {
            OperationTelemetry::lifecycle('failed', $action, $site->id, $environment->id, $environment->worker_connection_id);
            app(AlertEvents::class)->lifecycle($environment, $action, false, $operation);
            throw $exception;
        }
        OperationTelemetry::lifecycle('succeeded', $action, $site->id, $environment->id, $environment->worker_connection_id);
    }

    /**
     * Refresh a local site's WordPress title and URL from its assigned worker.
     *
     * @param  Site  $site  The local site to refresh.
     * @return void
     */
    public function updateSiteInformation(Site $site): void
    {
        $this->assertLocalSite($site);
        $environment = $site->rootEnvironment;
        if ($environment->status !== 'ready') {
            throw new RuntimeException(Copy::text('messages.sites.local.operations.the-site-must-be-running-to-update'));
        }
        $result = $this->workerFor($site)->updateSiteInformation($site->slug);
        if ($result['port'] !== $environment->port) {
            throw new RuntimeException(Copy::text('messages.sites.local.operations.the-worker-returned-a-site-with-an'));
        }
        DB::transaction(function () use ($site, $environment, $result): void {
            $current = Site::whereNull('organization_id')->lockForUpdate()->findOrFail($site->id);
            $currentEnvironment = $current->rootEnvironment()->lockForUpdate()->firstOrFail();
            if ($current->slug !== $result['slug'] || $currentEnvironment->id !== $environment->id
                || ! $currentEnvironment->worker_claim_confirmed || $currentEnvironment->status !== 'ready'
                || $currentEnvironment->worker_connection_id !== $environment->worker_connection_id
                || $currentEnvironment->worker_site_slug !== $result['slug']
                || $currentEnvironment->url !== $environment->url || $currentEnvironment->port !== $environment->port) {
                throw new RuntimeException(Copy::text('messages.sites.local.operations.the-site-changed-during-refresh-check-its'));
            }
            $current->update(['title' => $result['title']]);
            $currentEnvironment->update(['url' => $result['url']]);
        });
    }

    /**
     * Refuse operations on organization-owned or mismatched worker sites.
     *
     * @param  Site  $site
     * @return void
     */
    public function assertLocalSite(Site $site): void
    {
        abort_unless($site->organization_id === null
            && $site->rootEnvironment?->worker_site_slug === $site->slug
            && $site->rootEnvironment->worker_claim_confirmed, 404);
        abort_if($site->rootEnvironment->worker_action_pending || $site->rootEnvironment->worker_deletion_pending, 409);
    }

    /**
     * Resolve the saved worker for an associated site.
     *
     * @param  Site  $site
     * @return AerisWorker
     */
    public function workerFor(Site $site): AerisWorker
    {
        $id = $site->rootEnvironment->worker_connection_id;
        if ($id === null) {
            throw new RuntimeException(Copy::text('messages.sites.local.operations.this-site-has-no-assigned-worker-no'));
        }
        $connection = WorkerConnection::find($id);
        if ($connection === null) {
            throw new RuntimeException(Copy::text('messages.sites.local.operations.the-assigned-worker-connection-is-missing-no'));
        }

        return AerisWorker::forConnection($connection);
    }
}
