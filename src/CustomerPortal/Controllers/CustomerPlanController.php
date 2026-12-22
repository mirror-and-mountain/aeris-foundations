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
use MM\Aeris\Features\Features;
use MM\Aeris\Features\ServiceType;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Portal\Services\InstanceCurrency;
use MM\Aeris\Support\Copy;
use RuntimeException;

class CustomerPlanController extends Controller
{
    /**
     * Open the first service type's plan catalogue.
     *
     * @return RedirectResponse
     */
    public function home(): RedirectResponse
    {
        $type = array_key_first(app(Features::class)->serviceTypes());
        abort_if($type === null, 404);

        return redirect()->route('customer-plans.index', $type);
    }

    /**
     * List one service type's plan catalogue.
     *
     * @param  string  $serviceType  Service type identifier.
     * @return View
     */
    public function index(string $serviceType): View
    {
        $type = $this->serviceType($serviceType);
        $catalog = app(StripePlanCatalog::class);

        return view('aeris::customer.operator-plans', ['plans' => PortalPlan::where('service_type', $type->id)
            ->with(['providerSize', 'locations'])
            ->withExists(['subscriptions', 'orders', 'offers'])->orderBy('name')->get(),
            'serviceType' => $type, 'serviceTypes' => app(Features::class)->serviceTypes(),
            'stripeAvailable' => $catalog->available(), 'catalog' => $catalog,
            'instanceCurrency' => app(InstanceCurrency::class)->current()->currency]);
    }

    /**
     * Show a new plan form for a service type.
     *
     * @param  string  $serviceType  Service type identifier.
     * @return View
     */
    public function create(string $serviceType): View
    {
        return $this->form(new PortalPlan(['service_type' => $this->serviceType($serviceType)->id]));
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
     * @param  string  $serviceType  Service type identifier.
     * @return RedirectResponse
     */
    public function store(Request $request, string $serviceType): RedirectResponse
    {
        $type = $this->serviceType($serviceType);
        $data = ['service_type' => $type->id] + $this->validatePlan($request, $type);
        $this->requireStripe();
        $this->publish(function () use ($data): void {
            DB::transaction(function () use ($data): void {
                $plan = PortalPlan::create($data);
                $plan->forceFill(app(StripePlanCatalog::class)->sync($plan, $data))->save();
            });
        });

        return redirect()->route('customer-plans.index', $type->id)->with('status', Copy::text('messages.plans.created'));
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
        $data = $this->validatePlan($request, $record->serviceType());
        $this->requireStripe();
        $this->publish(function () use ($record, $data): void {
            $record->forceFill($data + app(StripePlanCatalog::class)->sync($record, $data))->save();
        });

        return redirect()->route('customer-plans.index', $record->service_type)->with('status', Copy::text('messages.plans.updated'));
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
        if ($record->currency !== app(InstanceCurrency::class)->current(true)->currency) {
            throw ValidationException::withMessages(['currency' => Copy::text('pages.instance-currency.plan-reprice')]);
        }
        $this->requireStripe();
        $this->publish(function () use ($record): void {
            $terms = ['name' => $record->serviceType()->planName($record->name)]
                + $record->attributesToArray();
            $record->forceFill(['name' => $terms['name']] + app(StripePlanCatalog::class)->sync($record, $terms, true))->save();
        });

        return redirect()->route('customer-plans.index', $record->service_type)->with('status', Copy::text('messages.plans.linked'));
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

        return redirect()->route('customer-plans.index', $record->service_type)->with('status', Copy::text('messages.plans.archived'));
    }

    /**
     * Delete an unused plan after deactivating its linked Stripe product.
     *
     * @param  int  $plan  Plan identifier.
     * @return RedirectResponse
     */
    public function destroy(int $plan): RedirectResponse
    {
        $type = DB::transaction(function () use ($plan): string {
            $record = PortalPlan::lockForUpdate()->findOrFail($plan);
            if ($record->subscriptions()->exists() || $record->orders()->exists() || $record->offers()->exists()) {
                throw ValidationException::withMessages(['plan' => Copy::text('messages.plans.in-use')]);
            }
            if ($record->stripe_product_id !== null) {
                $this->requireStripe();
                $catalog = app(StripePlanCatalog::class);
                if (! $catalog->linked($record)) {
                    throw ValidationException::withMessages(['stripe' => Copy::text('messages.plans.delete-stripe-mode')]);
                }
                $this->publish(fn () => $catalog->archive($record));
            }
            $record->delete();

            return $record->service_type;
        });

        return redirect()->route('customer-plans.index', $type)->with('status', Copy::text('messages.plans.deleted'));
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
     * Resolve an enabled service type from the route.
     *
     * @param  string  $id  Service type identifier.
     * @return ServiceType
     */
    private function serviceType(string $id): ServiceType
    {
        return app(Features::class)->serviceTypes()[$id] ?? abort(404);
    }

    /**
     * Validate the common name and prices, then the service type's own specification.
     *
     * @param  Request  $request  Catalogue input.
     * @param  ServiceType  $type  Plan service type.
     * @return array<string, mixed>
     */
    private function validatePlan(Request $request, ServiceType $type): array
    {
        $maxName = 100 - mb_strlen($type->prefix) - 2;
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'], 'enabled' => ['required', 'boolean'],
            'currency' => ['required', 'string', 'regex:/\A[A-Za-z]{3}\z/'],
            'monthly_price' => ['nullable', 'integer', 'min:1', 'max:1000000000'],
            'yearly_price' => ['nullable', 'integer', 'min:1', 'max:1000000000'],
        ]);
        $name = $type->baseName($data['name']);
        if ($name === '' || mb_strlen($name) > $maxName) {
            throw ValidationException::withMessages(['name' => Copy::text('messages.plans.name-length', ['max' => $maxName])]);
        }
        if (blank($data['monthly_price'] ?? null) && blank($data['yearly_price'] ?? null)) {
            throw ValidationException::withMessages(['monthly_price' => Copy::text('messages.plans.price-required')]);
        }
        $data['name'] = $type->planName($name);
        $currency = app(InstanceCurrency::class)->current(true)->currency;
        if (isset($data['currency']) && strtoupper($data['currency']) !== $currency) {
            throw ValidationException::withMessages(['currency' => Copy::text('pages.instance-currency.changed')]);
        }
        $data['currency'] = $currency;
        foreach (['monthly_price', 'yearly_price'] as $field) {
            $data[$field] = filled($data[$field] ?? null) ? (int) $data[$field] : null;
        }

        return $data + ($type->validate)($request);
    }

    /**
     * Prepare the plan form with its service type's specification fields.
     *
     * @param  PortalPlan  $plan  Existing or new record.
     * @return View
     */
    private function form(PortalPlan $plan): View
    {
        $type = $plan->serviceType();

        return view('aeris::customer.operator-plan-form', ['plan' => $plan, 'serviceType' => $type,
            'instanceCurrency' => app(InstanceCurrency::class)->current()->currency,
            'stripeAvailable' => app(StripePlanCatalog::class)->available()]
            + ($type->formData === null ? [] : ($type->formData)($plan)));
    }
}
