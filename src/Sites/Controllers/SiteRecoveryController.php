<?php

namespace MM\Aeris\Sites\Controllers;

use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use MM\Aeris\Applications\Meros\Services\SiteThemeSeeds;
use MM\Aeris\Backups\Models\SiteBackup;
use MM\Aeris\CustomerPortal\Services\CustomerAccess;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Organizations\Services\OrganizationAccess;
use MM\Aeris\Portal\Services\OperationTelemetry;
use MM\Aeris\Sites\Jobs\RunSiteRecovery;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Models\SiteRecovery;
use MM\Aeris\Sites\Services\ResourcePlans;
use MM\Aeris\Sites\Services\SiteRecoveries;
use MM\Aeris\Support\Copy;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class SiteRecoveryController extends Controller
{
    /**
     * Pause repeated monitoring failures without cancelling work on the worker.
     *
     * @param  Request  $request  The portal operator's scoped request.
     * @param  SiteRecoveries  $recoveries  Recovery state and concurrency guards.
     * @return RedirectResponse The paused operation or an explicit failure.
     */
    public function pause(Request $request, SiteRecoveries $recoveries): RedirectResponse
    {

        return $this->operate($request, function (Site $site) use ($request, $recoveries): void {
            $recovery = SiteRecovery::where('site_id', $site->id)->findOrFail($request->route('recovery'));
            $recoveries->pause($recovery);
        }, Copy::text('pages.sites.show.recovery-status.retries-paused'));
    }

    /**
     * Release only an inspected, settled failure without repeating worker mutations.
     *
     * @param  Request  $request  Portal-only inspection confirmation.
     * @param  SiteRecoveries  $recoveries  Recovery gateway.
     * @return RedirectResponse Inspection result.
     */
    public function release(Request $request, SiteRecoveries $recoveries): RedirectResponse
    {
        $request->validate(['confirmation' => ['required', 'in:release'], 'inspected' => ['accepted']]);

        return $this->operate($request, function (Site $site) use ($request, $recoveries): void {
            $recovery = SiteRecovery::where('site_id', $site->id)->findOrFail($request->route('recovery'));
            $recoveries->release($recovery);
        });
    }

    /**
     * Restore a completed snapshot without accepting an unrelated site or worker.
     *
     * @param  Request  $request  Scoped overwrite confirmation.
     * @param  SiteRecoveries  $recoveries  Recovery gateway.
     * @return RedirectResponse Durable request result.
     */
    public function restore(Request $request, SiteRecoveries $recoveries): RedirectResponse
    {
        $data = $request->validate(['destination' => ['required', 'in:development,staging,production'],
            'confirmation' => ['required', 'in:overwrite'], 'worker_connection_id' => ['prohibited'], 'site_id' => ['prohibited']]);

        return $this->operate($request, function (Site $site) use ($request, $recoveries, $data): void {
            if ($request->routeIs('customer.*')) {
                abort_unless($site->environments()->where('name', $data['destination'])->exists(), 404);
            }
            $backup = SiteBackup::where('site_id', $site->id)->where('organization_id', $site->organization_id)
                ->findOrFail($request->route('backup'));
            $recoveries->restore($site, $backup, $data['destination']);
        });
    }

    /**
     * Clone into an existing or unused environment of the authorized source site.
     *
     * @param  Request  $request  Scoped clone confirmation.
     * @param  SiteRecoveries  $recoveries  Recovery gateway.
     * @return RedirectResponse Durable request result.
     */
    public function clone(Request $request, SiteRecoveries $recoveries): RedirectResponse
    {
        $data = $request->validate(['source' => ['required', 'in:development,staging,production'],
            'destination' => ['required', 'in:development,staging,production', 'different:source'],
            'confirmation' => ['required', 'in:overwrite'], 'site_id' => ['prohibited'],
            'worker_connection_id' => $request->routeIs('customer.*') ? ['prohibited'] : ['nullable', 'integer']]);

        return $this->operate($request, function (Site $site) use ($request, $recoveries, $data): void {
            if ($request->routeIs('customer.*')) {
                abort_unless($site->environments()->where('name', $data['destination'])->exists(), 404);
            }
            if (isset($data['worker_connection_id'])) {
                $recoveries->clone($site, $data['source'], $data['destination'], (int) $data['worker_connection_id']);
            } else {
                $recoveries->clone($site, $data['source'], $data['destination']);
            }
        });
    }

    /**
     * Allow only portal operators to move the complete site to another worker.
     *
     * @param  Request  $request  Portal-only migration confirmation.
     * @param  SiteRecoveries  $recoveries  Recovery gateway.
     * @return RedirectResponse Durable request result.
     */
    public function migrate(Request $request, SiteRecoveries $recoveries): RedirectResponse
    {
        $data = $request->validate(['worker_connection_id' => ['required', 'integer', 'exists:worker_connections,id'],
            'confirmation' => ['required', 'in:move'], 'downtime' => ['accepted'], 'address_changes' => ['sometimes', 'accepted'],
            'address_plan' => ['nullable', 'string', 'size:64'], 'resource_changes' => ['sometimes', 'accepted'],
            'resource_fingerprint' => ['nullable', 'string', 'size:64']]);
        $resourcePlan = $request->exists('resource_plan') ? ResourcePlans::fromInput($request->all(), 'development', allowPartial: true) : null;

        return $this->operate($request, fn (Site $site) => $recoveries->migrate($site, (int) $data['worker_connection_id'],
            $request->boolean('address_changes'), $data['address_plan'] ?? null, $request->boolean('resource_changes'),
            $data['resource_fingerprint'] ?? null, $resourcePlan));
    }

    /**
     * Preview an assigned destination without reserving or changing any environments.
     *
     * @param  Request  $request  Scoped destination selection and optional custom limits.
     * @param  SiteRecoveries  $recoveries  Fresh source and destination resource checks.
     * @return JsonResponse Complete plan requiring explicit approval when changed.
     */
    public function resources(Request $request, SiteRecoveries $recoveries): JsonResponse
    {
        $data = $request->validate([
            'worker_connection_id' => ['required', 'integer', 'exists:worker_connections,id'],
            'resource_plan' => ['sometimes', 'required'],
            'fit' => ['sometimes', 'boolean', 'prohibits:resource_plan'],
        ]);
        $site = $this->authorizedSite($request);
        $plan = array_key_exists('resource_plan', $data) ? ResourcePlans::fromInput($data, 'development', allowPartial: true) : null;
        try {
            $preview = $recoveries->migrationResources($site, (int) $data['worker_connection_id'], $plan, $request->boolean('fit'));
        } catch (RuntimeException $exception) {
            report($exception);

            return response()->json(['message' => $exception->getMessage()], 409)->header('Cache-Control', 'no-store');
        }

        return response()->json($preview)->header('Cache-Control', 'no-store');
    }

    /**
     * Resolve the same collection ownership rules for previews and mutations.
     *
     * @param  Request  $request  Scoped operator request.
     * @return Site Authorized collection.
     */
    private function authorizedSite(Request $request): Site
    {
        $organizationId = $request->route('organization');
        if ($organizationId !== null && $request->routeIs('customer.*')) {
            return app(CustomerAccess::class)->managedSite($request, (int) $organizationId, $request->route('site'));
        }
        if ($organizationId !== null) {
            $access = app(OrganizationAccess::class);
            $organization = $access->lockForManagement((int) $organizationId, $access->actor($request));

            return $organization->sites()->lockForUpdate()->findOrFail($request->route('site'));
        }
        abort_unless($request->user('web')?->role === PortalRole::SuperAdmin, 403);

        return Site::whereNull('organization_id')->lockForUpdate()->findOrFail($request->route('site'));
    }

    /**
     * Confirm manually managed routing only after the destination has been restored.
     *
     * @param  Request  $request  Portal-only routing confirmation.
     * @return RedirectResponse Resumed migration.
     */
    public function confirmRouting(Request $request): RedirectResponse
    {
        $request->validate(['confirmation' => ['required', 'in:routing']]);

        return $this->operate($request, function (Site $site) use ($request): void {
            abort_if($site->emergency_stop_requested_at !== null, 409);
            $recovery = SiteRecovery::where('site_id', $site->id)->lockForUpdate()->findOrFail($request->route('recovery'));
            abort_unless($recovery->kind === 'migration' && $recovery->state === 'running' && $recovery->phase === 'awaiting_routing', 409);
            $recovery->update(['manual_routing_confirmed' => true, 'phase' => 'routing']);
            RunSiteRecovery::dispatch($recovery->id, $recovery->operation_generation)->afterCommit();
            OperationTelemetry::model($recovery, 'queued');
        });
    }

    /**
     * Resume an uncertain operation using its original idempotent identities.
     *
     * @param  Request  $request  Portal operator's inspection confirmation.
     * @return RedirectResponse Resumed monitoring result.
     */
    public function resume(Request $request): RedirectResponse
    {
        $request->validate(['confirmation' => ['required', 'in:inspect']]);

        $response = $this->operate($request, function (Site $site) use ($request): void {
            abort_if($site->emergency_stop_requested_at !== null, 409);
            $recovery = SiteRecovery::where('site_id', $site->id)->lockForUpdate()->findOrFail($request->route('recovery'));
            abort_unless($recovery->state === 'unknown', 409);
            abort_if($recovery->kind === 'fresh' && $recovery->phase === 'creating', 409);
            $recovery->update(['state' => 'running', 'error' => null]);
            if ($recovery->kind === 'fresh') {
                app(SiteThemeSeeds::class)->queue($recovery);
            } else {
                RunSiteRecovery::dispatch($recovery->id, $recovery->operation_generation)->afterCommit();
            }
            OperationTelemetry::model($recovery, 'queued');
        });
        DB::afterCommit(function () use ($request, $response): void {
            $recovery = SiteRecovery::find($request->route('recovery'));
            if ($recovery?->kind === 'fresh' && $recovery->state === 'unknown') {
                $request->session()->forget('status');
                $response->withErrors(['recovery' => $recovery->error]);
            }
        });

        return $response;
    }

    /**
     * Serialize site ownership and administrative membership with the reservation.
     *
     * @param  Request  $request  Scoped operator request.
     * @param  Closure  $operation  Authorized site mutation.
     * @param  string|null  $status  Optional action-specific confirmation.
     * @return RedirectResponse Concise result on the source site.
     */
    private function operate(Request $request, Closure $operation, ?string $status = null): RedirectResponse
    {
        try {
            DB::transaction(function () use ($request, $operation): void {
                $operation($this->authorizedSite($request));
            });
        } catch (ModelNotFoundException|HttpException $exception) {
            throw $exception;
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['recovery' => $exception->getMessage()]);
        }

        return back()->with('status', $status ?? Copy::text('messages.sites.recovery.actions.request-recorded-progress-appears-on-the-site'));
    }
}
