<?php

namespace MM\Aeris\Sites\Livewire\Concerns;

use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Services\LocalSiteOperations;
use MM\Aeris\Support\Copy;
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
            $this->notice = Copy::text('messages.shared.runtime.site-operation-completed');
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
            $this->notice = Copy::text('messages.shared.runtime.site-information-updated');
        } catch (RuntimeException $exception) {
            report($exception);
            $this->addError('worker', $exception->getMessage());
        }
    }
}
