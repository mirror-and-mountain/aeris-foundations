<?php

namespace MM\Aeris\Livewire\Concerns;

use MM\Aeris\Models\Site;
use MM\Aeris\Services\LocalSiteOperations;
use RuntimeException;

trait OperatesLocalSites
{
    public ?string $notice = null;

    /**
     * Run a non-destructive lifecycle operation and report failures in place.
     *
     * @param  Site  $site  The local site to operate.
     * @param  string  $action  The worker lifecycle action.
     * @param  LocalSiteOperations  $operations  The local site operations service.
     * @return void
     */
    protected function operateLocalSite(Site $site, string $action, LocalSiteOperations $operations): void
    {
        $this->resetErrorBag('worker');
        $this->notice = null;
        $operations->assertLocalSite($site);
        try {
            $operations->operate($site, $action);
            $this->notice = 'Site operation completed.';
        } catch (RuntimeException $exception) {
            report($exception);
            $this->addError('worker', $exception->getMessage());
        }
    }

    /**
     * Update a local site's WordPress information and report failures in place.
     *
     * @param  Site  $site  The local site to refresh.
     * @param  LocalSiteOperations  $operations  The local site operations service.
     * @return void
     */
    protected function updateLocalSiteInformation(Site $site, LocalSiteOperations $operations): void
    {
        $this->resetErrorBag('worker');
        $this->notice = null;
        $operations->assertLocalSite($site);
        try {
            $operations->updateSiteInformation($site);
            $this->notice = 'Site information updated. The worker site identifier was not changed.';
        } catch (RuntimeException $exception) {
            report($exception);
            $this->addError('worker', $exception->getMessage());
        }
    }
}
