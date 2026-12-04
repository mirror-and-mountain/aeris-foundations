<?php

namespace MM\Aeris\Services;

use Illuminate\Support\Facades\DB;
use MM\Aeris\Models\Site;
use MM\Aeris\Models\WorkerConnection;
use MM\Aeris\Support\Copy;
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
        $result = $this->workerFor($site)->operateSite($site->slug, $action);
        $this->registry->sync($result, $site->rootEnvironment->worker_connection_id);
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
            throw new RuntimeException(Copy::text('messages.local-site-operations.the-site-must-be-running-to-update-b0ba614'));
        }
        $result = $this->workerFor($site)->updateSiteInformation($site->slug);
        if ($result['port'] !== $environment->port) {
            throw new RuntimeException(Copy::text('messages.local-site-operations.the-worker-returned-a-site-with-an-0df3e5e'));
        }
        DB::transaction(function () use ($site, $environment, $result): void {
            $current = Site::whereNull('organization_id')->lockForUpdate()->findOrFail($site->id);
            $currentEnvironment = $current->rootEnvironment()->lockForUpdate()->firstOrFail();
            if ($current->slug !== $result['slug'] || $currentEnvironment->id !== $environment->id
                || ! $currentEnvironment->worker_claim_confirmed || $currentEnvironment->status !== 'ready'
                || $currentEnvironment->worker_connection_id !== $environment->worker_connection_id
                || $currentEnvironment->worker_site_slug !== $result['slug']
                || $currentEnvironment->url !== $environment->url || $currentEnvironment->port !== $environment->port) {
                throw new RuntimeException(Copy::text('messages.local-site-operations.the-site-changed-during-refresh-check-its-1350211'));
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
            throw new RuntimeException(Copy::text('messages.local-site-operations.this-site-has-no-assigned-worker-no-fa29f0b'));
        }
        $connection = WorkerConnection::find($id);
        if ($connection === null) {
            throw new RuntimeException(Copy::text('messages.local-site-operations.the-assigned-worker-connection-is-missing-no-e0815a8'));
        }

        return AerisWorker::forConnection($connection);
    }
}
