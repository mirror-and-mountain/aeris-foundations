<?php

namespace MM\Aeris\CustomerPortal\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MM\Aeris\CustomerPortal\Models\PortalPlan;
use MM\Aeris\CustomerPortal\Services\StripePlanCatalog;
use MM\Aeris\CustomerPortal\Services\StripeRequestFailed;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Sites\Services\EnvironmentSizes;
use MM\Aeris\Sites\Services\ResourcePlans;
use MM\Aeris\Support\Copy;
use RuntimeException;

class CustomerPlanController extends Controller
{
    /**
     * List the operator's plan catalogue.
     *
     * @return View
     */
    public function index(): View
    {
        $catalog = app(StripePlanCatalog::class);

        return view('aeris::customer.operator-plans', ['plans' => PortalPlan::orderBy('name')->get(),
            'stripeAvailable' => $catalog->available(), 'catalog' => $catalog]);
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
     * Save a new plan and publish it to Stripe as a product with recurring prices.
     *
     * @param  Request  $request  Catalogue input.
     * @return RedirectResponse
     */
    public function store(Request $request): RedirectResponse
    {
        $data = $this->validatePlan($request);
        $this->requireStripe();
        $this->publish(function () use ($data): void {
            DB::transaction(function () use ($data): void {
                $plan = PortalPlan::create($data);
                $plan->forceFill(app(StripePlanCatalog::class)->sync($plan, $data))->save();
            });
        });

        return redirect()->route('customer-plans.index')->with('status', Copy::text('messages.plans.created'));
    }

    /**
     * Update future terms in Stripe and Aeris without modifying existing snapshots or subscriptions.
     *
     * @param  Request  $request  Catalogue input.
     * @param  int  $plan  Plan identifier.
     * @return RedirectResponse
     */
    public function update(Request $request, int $plan): RedirectResponse
    {
        $record = PortalPlan::findOrFail($plan);
        abort_if($record->archived_at !== null, 409);
        $data = $this->validatePlan($request);
        $this->requireStripe();
        $this->publish(function () use ($record, $data): void {
            $record->forceFill($data + app(StripePlanCatalog::class)->sync($record, $data))->save();
        });

        return redirect()->route('customer-plans.index')->with('status', Copy::text('messages.plans.updated'));
    }

    /**
     * Link an existing plan to Stripe, or repair its product and prices in the configured mode.
     *
     * @param  int  $plan  Plan identifier.
     * @return RedirectResponse
     */
    public function link(int $plan): RedirectResponse
    {
        $record = PortalPlan::findOrFail($plan);
        abort_if($record->archived_at !== null, 409);
        $this->requireStripe();
        $this->publish(function () use ($record): void {
            $record->forceFill(app(StripePlanCatalog::class)->sync($record, $record->only(['name', 'currency',
                'monthly_price', 'yearly_price', 'environments', 'included_domains']), true))->save();
        });

        return redirect()->route('customer-plans.index')->with('status', Copy::text('messages.plans.linked'));
    }

    /**
     * Archive a plan and its Stripe product while retaining prior requests and subscriptions.
     *
     * @param  int  $plan  Plan identifier.
     * @return RedirectResponse
     */
    public function archive(int $plan): RedirectResponse
    {
        $record = PortalPlan::findOrFail($plan);
        $catalog = app(StripePlanCatalog::class);
        if ($catalog->linked($record)) {
            $this->publish(fn () => $catalog->archive($record));
        }
        $record->update(['enabled' => false, 'archived_at' => now()]);

        return redirect()->route('customer-plans.index')->with('status', Copy::text('messages.plans.archived'));
    }

    /**
     * Refuse plan changes while Stripe is not configured, so plans and products stay linked.
     *
     * @return void
     */
    private function requireStripe(): void
    {
        if (! app(StripePlanCatalog::class)->available()) {
            throw ValidationException::withMessages(['stripe' => Copy::text('messages.plans.stripe-required')]);
        }
    }

    /**
     * Run a Stripe catalogue change, reporting Stripe's refusal without saving partial plan changes.
     *
     * @param  callable  $change  Catalogue change.
     * @return void
     */
    private function publish(callable $change): void
    {
        try {
            $change();
        } catch (StripeRequestFailed $exception) {
            report($exception);
            throw ValidationException::withMessages(['stripe' => Copy::text('messages.plans.stripe-failed', ['reason' => $exception->summary()])]);
        } catch (RuntimeException $exception) {
            report($exception);
            throw ValidationException::withMessages(['stripe' => Copy::text('messages.plans.stripe-failed', ['reason' => $exception->getMessage()])]);
        }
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
        foreach (['monthly_price', 'yearly_price'] as $field) {
            $data[$field] = filled($data[$field] ?? null) ? (int) $data[$field] : null;
        }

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
            'sizes' => EnvironmentSizes::current(), 'environments' => ResourcePlans::ENVIRONMENTS,
            'stripeAvailable' => app(StripePlanCatalog::class)->available()]);
    }
}
