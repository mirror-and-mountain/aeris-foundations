<?php

namespace MM\Aeris\Livewire;

use Illuminate\View\View;
use Livewire\Component;
use MM\Aeris\Models\PortalSetting;
use MM\Aeris\Models\WorkerConnection;
use MM\Aeris\Services\CreateLocalSite;
use MM\Aeris\Services\LocalSiteRegistry;
use MM\Aeris\Support\Copy;

class CreateLocalSiteForm extends Component
{
    /**
     * Request provisioning without keeping credentials in the Livewire snapshot.
     *
     * @param  array<string, mixed>  $input
     * @param  CreateLocalSite  $creator
     * @param  LocalSiteRegistry  $registry
     * @return void
     */
    public function createSite(array $input, CreateLocalSite $creator, LocalSiteRegistry $registry): void
    {
        $this->resetErrorBag();
        $creator->create($input, $registry);
        session()->flash('status', Copy::text('messages.runtime.site-provisioning-started'));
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

        $workers = WorkerConnection::query()->orderBy('name')->get();
        $defaultWorker = $workers->firstWhere('name', config('aeris.local_default_worker'));

        return view('aeris::livewire.create-local-site-form', [
            'workers' => $workers,
            'defaultWorkerId' => $defaultWorker?->id,
        ]);
    }
}
