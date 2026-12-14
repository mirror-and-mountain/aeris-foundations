<?php

namespace MM\Aeris\CustomerPortal\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MM\Aeris\CustomerPortal\Models\PortalPlan;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Sites\Services\EnvironmentSizes;
use MM\Aeris\Sites\Services\ResourcePlans;

class CustomerPlanController extends Controller
{
    /**
     * List the operator's plan catalogue.
     *
     * @return View
     */
    public function index(): View
    {
        return view('aeris::customer.operator-plans', ['plans' => PortalPlan::orderBy('name')->get()]);
    }

    /**
     * Show a new plan form.
     *
     * @return View
     */
    public function create(): View
    {
        return $this->form(new PortalPlan);
    }

    /**
     * Show an existing plan form.
     *
     * @param  int  $plan  Plan identifier.
     * @return View
     */
    public function edit(int $plan): View
    {
        return $this->form(PortalPlan::findOrFail($plan));
    }

    /**
     * Save a new plan.
     *
     * @param  Request  $request  Catalogue input.
     * @return RedirectResponse
     */
    public function store(Request $request): RedirectResponse
    {
        PortalPlan::create($this->validatePlan($request));

        return redirect()->route('customer-plans.index')->with('status', 'Plan created.');
    }

    /**
     * Update future terms without modifying existing snapshots.
     *
     * @param  Request  $request  Catalogue input.
     * @param  int  $plan  Plan identifier.
     * @return RedirectResponse
     */
    public function update(Request $request, int $plan): RedirectResponse
    {
        $record = PortalPlan::findOrFail($plan);
        abort_if($record->archived_at !== null, 409);
        $record->update($this->validatePlan($request));

        return redirect()->route('customer-plans.index')->with('status', 'Plan updated. Existing requests retain their original terms.');
    }

    /**
     * Archive a plan while retaining prior requests.
     *
     * @param  int  $plan  Plan identifier.
     * @return RedirectResponse
     */
    public function archive(int $plan): RedirectResponse
    {
        PortalPlan::findOrFail($plan)->update(['enabled' => false, 'archived_at' => now()]);

        return redirect()->route('customer-plans.index')->with('status', 'Plan archived.');
    }

    /**
     * Validate prices in minor units and resolve each chosen current size.
     *
     * @param  Request  $request  Catalogue input.
     * @return array<string, mixed>
     */
    private function validatePlan(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'], 'enabled' => ['required', 'boolean'],
            'currency' => ['required', 'string', 'regex:/\A[A-Za-z]{3}\z/'],
            'monthly_price' => ['nullable', 'integer', 'min:1', 'max:1000000000'],
            'yearly_price' => ['nullable', 'integer', 'min:1', 'max:1000000000'],
            'environments' => ['required', 'array:development,staging,production'],
            'environments.*' => ['nullable', 'string', 'max:64'],
            'domain_enabled' => ['sometimes', 'array:development,staging,production'],
            'domain_enabled.*' => ['required', 'boolean'],
            'domain_prices' => ['prohibited'],
        ]);
        if (blank($data['monthly_price'] ?? null) && blank($data['yearly_price'] ?? null)) {
            throw ValidationException::withMessages(['monthly_price' => 'Enter at least one monthly or yearly price in minor currency units.']);
        }
        $environments = array_filter($data['environments'], fn ($id) => filled($id));
        if ($environments === []) {
            throw ValidationException::withMessages(['environments' => 'Select at least one environment and size.']);
        }
        foreach ($environments as $environment => $id) {
            EnvironmentSizes::find($environment, $id);
        }
        $includedDomains = [];
        foreach ($data['domain_enabled'] ?? [] as $environment => $enabled) {
            if (! $enabled) {
                continue;
            }
            if (! isset($environments[$environment])) {
                throw ValidationException::withMessages(["domain_enabled.$environment" => 'Select an environment size before enabling a custom domain.']);
            }
            $includedDomains[] = $environment;
        }
        $data['environments'] = $environments;
        $data['included_domains'] = $includedDomains;
        unset($data['domain_enabled']);
        $data['currency'] = strtoupper($data['currency']);

        return $data;
    }

    /**
     * Prepare the native plan form and configurable environment sizes.
     *
     * @param  PortalPlan  $plan  Existing or new record.
     * @return View
     */
    private function form(PortalPlan $plan): View
    {
        return view('aeris::customer.operator-plan-form', ['plan' => $plan,
            'sizes' => EnvironmentSizes::current(), 'environments' => ResourcePlans::ENVIRONMENTS]);
    }
}
