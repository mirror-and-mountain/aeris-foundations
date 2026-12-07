<?php

namespace MM\Aeris\Sites\Livewire;

use Illuminate\View\View;
use Livewire\Component;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Sites\Services\CreateLocalSite;
use MM\Aeris\Sites\Services\LocalSiteRegistry;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Models\WorkerConnection;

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
        session()->flash('status', Copy::text('messages.shared.runtime.site-provisioning-started'));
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
