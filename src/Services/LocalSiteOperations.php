<?php

namespace MM\Aeris\Services;

use Illuminate\Support\Facades\DB;
use MM\Aeris\Models\Site;
use MM\Aeris\Models\WorkerConnection;
use RuntimeException;

class LocalSiteOperations
{
    /**
     * Create the service with its dependencies.
     *
     * @param  AerisWorker  $local
     * @param  LocalSiteRegistry  $registry
     * @return void
     */
    public function __construct(private AerisWorker $local, private LocalSiteRegistry $registry) {}

    /**
     * Operate a confirmed local site and synchronize its development environment.
     *
     * @param  Site  $site
     * @param  string  $action
     * @return void
     */
    public function operate(Site $site, string $action): void
    {
        $this->assertLocalSite($site);
        $result = $this->workerFor($site)->operateSite($site->slug, $action);
        $this->registry->sync($result, $site->developmentEnvironment->worker_connection_id);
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
        $environment = $site->developmentEnvironment;
        if ($environment->status !== 'ready') {
            throw new RuntimeException('The site must be running to update its information.');
        }
        $result = $this->workerFor($site)->updateSiteInformation($site->slug);
        if ($result['port'] !== $environment->port) {
            throw new RuntimeException('The worker returned a site with an unexpected port.');
        }
        DB::transaction(function () use ($site, $environment, $result): void {
            $current = Site::whereNull('organization_id')->lockForUpdate()->findOrFail($site->id);
            $currentEnvironment = $current->developmentEnvironment()->lockForUpdate()->firstOrFail();
            if ($current->slug !== $result['slug'] || $currentEnvironment->id !== $environment->id
                || ! $currentEnvironment->worker_claim_confirmed || $currentEnvironment->status !== 'ready'
                || $currentEnvironment->worker_connection_id !== $environment->worker_connection_id
                || $currentEnvironment->worker_site_slug !== $result['slug']
                || $currentEnvironment->url !== $environment->url || $currentEnvironment->port !== $environment->port) {
                throw new RuntimeException('The site changed during refresh. Check its state and try again.');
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
            && $site->developmentEnvironment?->worker_site_slug === $site->slug
            && $site->developmentEnvironment->worker_claim_confirmed, 404);
        abort_if($site->developmentEnvironment->worker_action_pending || $site->developmentEnvironment->worker_deletion_pending, 409);
    }

    /**
     * Resolve the saved worker for an associated site, retaining the local default.
     *
     * @param  Site  $site
     * @return AerisWorker
     */
    public function workerFor(Site $site): AerisWorker
    {
        $id = $site->developmentEnvironment->worker_connection_id;
        if ($id === null) {
            return $this->local;
        }
        $connection = WorkerConnection::find($id);
        if ($connection === null) {
            throw new RuntimeException('The assigned worker connection is missing; no operation was performed.');
        }

        return new AerisWorker($connection->url, $connection->token);
    }
}
