<?php

namespace MM\Aeris\Sites\Livewire;

use Illuminate\View\View;
use Livewire\Component;
use MM\Aeris\Sites\Livewire\Concerns\OperatesLocalSites;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Sites\Services\LocalSiteOperations;
use MM\Aeris\Sites\Services\LocalSiteRegistry;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Services\AerisWorker;
use RuntimeException;

class SiteList extends Component
{
    use OperatesLocalSites;

    /**
     * Run a non-destructive lifecycle operation for a local site.
     *
     * @param  int  $siteId  The local site identifier.
     * @param  string  $action  The worker lifecycle action.
     * @param  LocalSiteOperations  $operations  The local site operations service.
     * @return void
     */
    public function operate(int $siteId, string $action, LocalSiteOperations $operations): void
    {
        $this->operateLocalSite(Site::findOrFail($siteId), $action, $operations);
    }

    /**
     * Update a local site's title and URL from WordPress.
     *
     * @param  int  $siteId  The local site identifier.
     * @param  LocalSiteOperations  $operations  The local site operations service.
     * @return void
     */
    public function updateSiteInformation(int $siteId, LocalSiteOperations $operations): void
    {
        $this->updateLocalSiteInformation(Site::findOrFail($siteId), $operations);
    }

    /**
     * Refresh the local worker's sites and show their development status.
     *
     * @return View
     */
    public function render(): View
    {
        $registry = app(LocalSiteRegistry::class);
        $remoteWorkerErrors = [];
        $workerIds = SiteEnvironment::query()->where('name', 'development')->whereNotNull('worker_connection_id')
            ->whereHas('site', fn ($query) => $query->whereNull('organization_id'))->distinct()->pluck('worker_connection_id');
        foreach ($workerIds as $workerId) {
            $connection = WorkerConnection::find($workerId);
            if ($connection === null) {
                $remoteWorkerErrors[] = "Worker connection $workerId is missing; its site records were preserved.";

                continue;
            }
            try {
                $knownSlugs = SiteEnvironment::query()->where('name', 'development')->where('worker_connection_id', $workerId)
                    ->where('worker_claim_confirmed', true)
                    ->whereHas('site', fn ($query) => $query->whereNull('organization_id'))->pluck('worker_site_slug')->all();
                $workerSites = AerisWorker::forConnection($connection)->sites();
                foreach ($workerSites as $site) {
                    if (in_array($site['slug'], $knownSlugs, true)) {
                        $registry->sync($site, $workerId);
                    }
                }
                $registry->markMissing(array_column($workerSites, 'slug'), $workerId);
            } catch (RuntimeException $exception) {
                report($exception);
                $remoteWorkerErrors[] = $connection->name.': '.$exception->getMessage();
            }
        }

        return view('aeris::livewire.site-list', [
            'sites' => Site::whereNull('organization_id')->with('environments', 'rootEnvironment.workerConnection')->orderBy('title')->get(),
            'hasWorkers' => WorkerConnection::query()->exists(),
            'remoteWorkerErrors' => $remoteWorkerErrors,
        ]);
    }
}
