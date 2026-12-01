<?php

namespace MM\Aeris\Livewire;

use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;
use MM\Aeris\Livewire\Concerns\OperatesLocalSites;
use MM\Aeris\Models\PortalSetting;
use MM\Aeris\Models\Site;
use MM\Aeris\Services\LocalSiteOperations;
use MM\Aeris\Services\SiteEnvironmentOperations;

class LocalSiteRecord extends Component
{
    use OperatesLocalSites;

    #[Locked]
    public int $siteId;

    /**
     * Select the local site shown by this component.
     *
     * @param  int  $siteId  The local site identifier.
     * @return void
     */
    public function mount(int $siteId): void
    {
        $this->siteId = $siteId;
    }

    /**
     * Run a lifecycle operation only for the displayed local site.
     *
     * @param  int  $siteId  The requested site identifier.
     * @param  string  $action  The worker lifecycle action.
     * @param  LocalSiteOperations  $operations  The local site operations service.
     * @return void
     */
    public function operate(int $siteId, string $action, LocalSiteOperations $operations): void
    {
        abort_unless($siteId === $this->siteId, 404);
        $this->operateLocalSite(Site::whereNull('organization_id')->findOrFail($this->siteId), $action, $operations);
    }

    /**
     * Update the displayed site's title and URL from WordPress.
     *
     * @param  int  $siteId  The requested site identifier.
     * @param  LocalSiteOperations  $operations  The local site operations service.
     * @return void
     */
    public function updateSiteInformation(int $siteId, LocalSiteOperations $operations): void
    {
        abort_unless($siteId === $this->siteId, 404);
        $this->updateLocalSiteInformation(Site::whereNull('organization_id')->findOrFail($this->siteId), $operations);
    }

    /**
     * Render the current local site record and actions.
     *
     * @return View
     */
    public function render(): View
    {
        return view('aeris::livewire.local-site-record', [
            'backUrl' => route(PortalSetting::current()->organizationsEnabled() ? 'sites.local' : 'sites.index'),
        ] + app(SiteEnvironmentOperations::class)->recordData(Site::whereNull('organization_id')->findOrFail($this->siteId)));
    }
}
