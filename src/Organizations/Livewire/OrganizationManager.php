<?php

namespace MM\Aeris\Organizations\Livewire;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Livewire\Component;
use Livewire\WithPagination;
use MM\Aeris\Forms\FormFields;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Organizations\Services\BillingContact;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\Models;

class OrganizationManager extends Component
{
    use WithPagination;

    public string $name = '';

    public string $slug = '';

    public string $billingName = '';

    public string $billingEmail = '';

    public string $search = '';

    public string $siteFilter = '';

    public bool $creationOnly = false;

    /** @var array<string, mixed> */
    public array $extensionFields = [];

    /**
     * Initialize extension controls, including non-text defaults, for Livewire.
     *
     * @return void
     */
    public function mount(): void
    {
        foreach (app(FormFields::class)->fields('organization', 'create', request()) as $name => $field) {
            $this->extensionFields[$name] = $field['default'] ?? (($field['type'] ?? 'text') === 'checkbox' ? false : null);
        }
    }

    /**
     * Return to the first page when a filter changes.
     *
     * @return void
     */
    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    /**
     * Return to the first page when the site filter changes.
     *
     * @return void
     */
    public function updatedSiteFilter(): void
    {
        $this->resetPage();
    }

    /**
     * Recheck the feature on every component request.
     *
     * @return void
     */
    public function boot(): void
    {
        abort_unless(PortalSetting::current()->organizationsEnabled(), 404);
    }

    /**
     * Create an organization without assigning user accounts or sites.
     *
     * @return void
     */
    public function create(): void
    {
        $billingRequired = $this->billingContactRequired();
        $data = $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'string', 'max:63', 'regex:/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', Rule::unique('organizations', 'slug')],
            'billingName' => [$billingRequired ? 'required' : 'nullable', 'string', 'max:100'],
            'billingEmail' => [$billingRequired ? 'required' : 'nullable', 'email:rfc', 'max:254'],
        ]);
        $contact = app(BillingContact::class)->normalize(['billing_name' => $data['billingName'], 'billing_email' => $data['billingEmail']]);
        unset($data['billingName'], $data['billingEmail']);
        $extensions = app(FormFields::class)->validate('organization', 'create',
            Request::create('/organizations', 'POST', $this->extensionFields));
        $organization = DB::transaction(function () use ($data, $extensions, $contact): Organization {
            $organization = new (Models::organization())($data);
            $organization->forceFill(array_filter($contact) === [] ? [] : $contact + ['billing_contact_updated_at' => now()]);
            app(FormFields::class)->save($organization, $extensions);

            return $organization;
        });
        if ($this->creationOnly) {
            session()->flash('status', Copy::text('messages.shared.runtime.organization-created'));
            $this->redirectRoute('organizations.show', $organization, navigate: true);

            return;
        }
        $this->reset('name', 'slug', 'billingName', 'billingEmail', 'extensionFields');
        $this->mount();
        session()->flash('organization_created', Copy::text('messages.shared.runtime.organization-created'));
    }

    /**
     * Determine whether new organisations need a billing contact for Stripe.
     *
     * @return bool
     */
    private function billingContactRequired(): bool
    {
        return (bool) PortalSetting::current()->customer_portals_enabled;
    }

    /**
     * Show organizations and the creation form.
     *
     * @return View
     */
    public function render(): View
    {
        if ($this->creationOnly) {
            return view('aeris::livewire.organization-create', ['billingRequired' => $this->billingContactRequired()]);
        }
        $this->validate(['search' => ['string', 'max:100'], 'siteFilter' => ['in:,with,without']]);
        $query = Models::organization()::query()->withCount('sites');
        if ($this->search !== '') {
            $query->where(fn ($query) => $query->where('name', 'like', '%'.$this->search.'%')->orWhere('slug', 'like', '%'.$this->search.'%'));
        }
        if ($this->siteFilter === 'with') {
            $query->has('sites');
        } elseif ($this->siteFilter === 'without') {
            $query->doesntHave('sites');
        }

        return view('aeris::livewire.organization-manager', [
            'organizations' => $query->orderBy('name')->orderBy('id')->paginate(25),
        ]);
    }
}
