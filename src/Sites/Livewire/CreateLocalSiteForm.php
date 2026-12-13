<?php

namespace MM\Aeris\Sites\Livewire;

use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Features\Features;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Sites\Services\CreateLocalSite;
use MM\Aeris\Sites\Services\LocalSiteRegistry;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Models\WorkerConnection;

class CreateLocalSiteForm extends Component
{
    #[Locked]
    public bool $demoSource = false;

    /**
     * Select the source creation mode.
     *
     * @param  bool  $demoSource  Whether this form provisions the singleton demo source.
     * @return void
     */
    public function mount(bool $demoSource = false): void
    {
        $this->demoSource = $demoSource;
    }

    /**
     * Request provisioning without keeping credentials in the Livewire snapshot.
     *
     * @param  array<string, mixed>  $input
     * @param  CreateLocalSite  $creator
     * @param  LocalSiteRegistry  $registry
     * @return void
     */
    public function createSite(#[\SensitiveParameter] array $input, CreateLocalSite $creator, LocalSiteRegistry $registry): void
    {
        $this->resetErrorBag();
        abort_if($this->demoSource, 404);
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
        $settings = PortalSetting::current();
        if ($this->demoSource) {
            abort_unless(auth('web')->user()?->role === PortalRole::SuperAdmin && $settings->demo_site_enabled, 404);
            abort_if($settings->demo_source_site_id !== null, 404);
        } else {
            abort_unless($settings->localSiteCreationEnabled(), 404);
        }

        $workers = WorkerConnection::query()->orderBy('name')->get();
        $defaultWorker = $workers->firstWhere('name', config('aeris.local_default_worker'));

        return view('aeris::livewire.create-local-site-form', [
            'workers' => $workers,
            'defaultWorkerId' => $defaultWorker?->id,
            'creationForm' => app(Features::class)->form('site', request()),
        ]);
    }
}
