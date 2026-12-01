<?php

namespace MM\Aeris\Livewire;

use Illuminate\View\View;
use Livewire\Component;
use MM\Aeris\Models\PortalSetting;
use MM\Aeris\Models\WorkerConnection;
use MM\Aeris\Services\AerisWorker;
use MM\Aeris\Services\CreateLocalSite;
use MM\Aeris\Services\LocalSiteRegistry;

class CreateLocalSiteForm extends Component
{
    /**
     * Request provisioning without keeping credentials in the Livewire snapshot.
     *
     * @param  array<string, mixed>  $input
     * @param  CreateLocalSite  $creator
     * @param  AerisWorker  $worker
     * @param  LocalSiteRegistry  $registry
     * @return void
     */
    public function createSite(array $input, CreateLocalSite $creator, AerisWorker $worker, LocalSiteRegistry $registry): void
    {
        $this->resetErrorBag();
        $creator->create($input, $worker, $registry);
        session()->flash('status', 'Site provisioning has started.');
        $this->redirectRoute(PortalSetting::current()->organizationsEnabled() ? 'sites.local' : 'sites.index', navigate: true);
    }

    /**
     * Show available workers.
     *
     * @return View
     */
    public function render(): View
    {
        abort_unless(PortalSetting::current()->localSiteCreationEnabled(), 404);

        return view('aeris::livewire.create-local-site-form', [
            'workers' => WorkerConnection::query()->orderBy('name')->get(['id', 'name']),
        ]);
    }
}
