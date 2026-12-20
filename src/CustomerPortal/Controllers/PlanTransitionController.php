<?php

namespace MM\Aeris\CustomerPortal\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MM\Aeris\CustomerPortal\Models\PortalPlan;
use MM\Aeris\Features\Features;
use MM\Aeris\Features\ServiceType;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Support\Copy;

class PlanTransitionController extends Controller
{
    /**
     * Show explicit change policies for a service type.
     *
     * @param  string  $serviceType  Service type identifier.
     * @return View
     */
    public function edit(string $serviceType): View
    {
        $type = $this->serviceType($serviceType);
        $this->requireSchema();
        $transitions = DB::table('plan_transitions')->where('service_type', $type->id)
            ->orderBy('id')->get(['from_plan_id', 'to_plan_id', 'timing'])
            ->map(fn ($row): array => ['from' => (string) $row->from_plan_id, 'to' => (string) $row->to_plan_id,
                'timing' => $row->timing])->all();

        return view('aeris::customer.plan-transitions', [
            'serviceType' => $type,
            'plans' => PortalPlan::where('service_type', $type->id)->orderBy('name')->get(),
            'transitions' => $transitions,
        ]);
    }

    /**
     * Save allowed directions atomically without changing any billing or running sites.
     *
     * @param  Request  $request  Operator catalog input.
     * @param  string  $serviceType  Service type identifier.
     * @return RedirectResponse
     */
    public function update(Request $request, string $serviceType): RedirectResponse
    {
        $type = $this->serviceType($serviceType);
        $this->requireSchema();
        $data = $request->validate([
            'catalog_ready' => ['accepted'],
            'transitions' => ['sometimes', 'array', 'max:200'],
            'transitions.*' => ['required', 'array:from,to,timing'],
            'transitions.*.from' => ['required', 'integer', Rule::exists('portal_plans', 'id')->where('service_type', $type->id)],
            'transitions.*.to' => ['required', 'integer', Rule::exists('portal_plans', 'id')->where('service_type', $type->id)],
            'transitions.*.timing' => ['required', Rule::in(['immediate', 'renewal'])],
        ]);
        $rows = $data['transitions'] ?? [];
        $seen = [];
        foreach ($rows as $row) {
            $from = (int) $row['from'];
            $to = (int) $row['to'];
            $key = $from.':'.$to;
            if ($from === $to || isset($seen[$key])) {
                throw ValidationException::withMessages(['transitions' => Copy::text('pages.services.plan-transitions.unique')]);
            }
            $seen[$key] = true;
        }

        DB::transaction(function () use ($type, $rows): void {
            PortalSetting::query()->whereKey(1)->lockForUpdate()->firstOrFail();
            $planIds = collect($rows)->flatMap(fn ($row): array => [(int) $row['from'], (int) $row['to']])->unique()->sort()->values();
            $plans = PortalPlan::where('service_type', $type->id)->whereIn('id', $planIds)->orderBy('id')->lockForUpdate()->pluck('id');
            if ($plans->count() !== $planIds->count()) {
                throw ValidationException::withMessages(['transitions' => Copy::text('pages.services.plan-transitions.changed')]);
            }
            DB::table('plan_transitions')->where('service_type', $type->id)->delete();
            $now = now();
            foreach ($rows as $row) {
                DB::table('plan_transitions')->insert(['service_type' => $type->id, 'from_plan_id' => (int) $row['from'],
                    'to_plan_id' => (int) $row['to'], 'timing' => $row['timing'], 'created_at' => $now, 'updated_at' => $now]);
            }
        });

        return redirect()->route('customer-plans.transitions', $type->id)
            ->with('status', Copy::text('pages.services.plan-transitions.saved'));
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
     * Explain how to complete an upgrade before reading or writing its new table.
     *
     * @return void
     */
    private function requireSchema(): void
    {
        if (! Schema::hasTable('plan_transitions')) {
            abort(response(Copy::text('pages.services.plan-transitions.migration-required'), 503)
                ->header('Content-Type', 'text/plain; charset=UTF-8'));
        }
    }
}
