<?php

namespace MM\Aeris\Http\Controllers;

use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Jobs\RunSiteRecovery;
use MM\Aeris\Models\Site;
use MM\Aeris\Models\SiteBackup;
use MM\Aeris\Models\SiteRecovery;
use MM\Aeris\Services\OrganizationAccess;
use MM\Aeris\Services\SiteRecoveries;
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
        abort_if($request->routeIs('user.*'), 403);

        return $this->operate($request, function (Site $site) use ($request, $recoveries): void {
            $recovery = SiteRecovery::where('site_id', $site->id)->findOrFail($request->route('recovery'));
            $recoveries->pause($recovery);
        }, Copy::text('sites.recovery-status.retries-paused'));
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
        abort_if($request->routeIs('user.*'), 403);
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
            'confirmation' => ['required', 'in:overwrite'], 'worker_connection_id' => ['prohibited'], 'site_id' => ['prohibited']]);

        return $this->operate($request, function (Site $site) use ($request, $recoveries, $data): void {
            if ($request->routeIs('user.*') && ! $site->environments()->where('name', $data['destination'])->exists()) {
                abort_unless(config('aeris.user_site_provisioning_enabled'), 403);
            }
            $recoveries->clone($site, $data['source'], $data['destination']);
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
        abort_if($request->routeIs('user.*'), 403);
        $data = $request->validate(['worker_connection_id' => ['required', 'integer', 'exists:worker_connections,id'],
            'confirmation' => ['required', 'in:move'], 'downtime' => ['accepted'], 'address_changes' => ['sometimes', 'accepted'],
            'address_plan' => ['nullable', 'string', 'size:64']]);

        return $this->operate($request, fn (Site $site) => $recoveries->migrate($site, (int) $data['worker_connection_id'],
            $request->boolean('address_changes'), $data['address_plan'] ?? null));
    }

    /**
     * Confirm manually managed routing only after the destination has been restored.
     *
     * @param  Request  $request  Portal-only routing confirmation.
     * @return RedirectResponse Resumed migration.
     */
    public function confirmRouting(Request $request): RedirectResponse
    {
        abort_if($request->routeIs('user.*'), 403);
        $request->validate(['confirmation' => ['required', 'in:routing']]);

        return $this->operate($request, function (Site $site) use ($request): void {
            $recovery = SiteRecovery::where('site_id', $site->id)->lockForUpdate()->findOrFail($request->route('recovery'));
            abort_unless($recovery->kind === 'migration' && $recovery->state === 'running' && $recovery->phase === 'awaiting_routing', 409);
            $recovery->update(['manual_routing_confirmed' => true, 'phase' => 'routing']);
            RunSiteRecovery::dispatch($recovery->id)->afterCommit();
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
        abort_if($request->routeIs('user.*'), 403);
        $request->validate(['confirmation' => ['required', 'in:inspect']]);

        return $this->operate($request, function (Site $site) use ($request): void {
            $recovery = SiteRecovery::where('site_id', $site->id)->lockForUpdate()->findOrFail($request->route('recovery'));
            abort_unless($recovery->state === 'unknown', 409);
            $recovery->update(['state' => 'running', 'error' => null]);
            RunSiteRecovery::dispatch($recovery->id)->afterCommit();
        });
    }

    /**
     * Serialize site ownership and administrative membership with the reservation.
     *
     * @param  Request  $request  Scoped customer or portal request.
     * @param  Closure  $operation  Authorized site mutation.
     * @param  string|null  $status  Optional action-specific confirmation.
     * @return RedirectResponse Concise result on the source site.
     */
    private function operate(Request $request, Closure $operation, ?string $status = null): RedirectResponse
    {
        try {
            DB::transaction(function () use ($request, $operation): void {
                $organizationId = $request->route('organization');
                if ($organizationId !== null) {
                    $access = app(OrganizationAccess::class);
                    $organization = $access->lockForManagement((int) $organizationId, $access->actor($request));
                    $site = $organization->sites()->lockForUpdate()->findOrFail($request->route('site'));
                } else {
                    abort_unless($request->user('management')?->role === PortalRole::SuperAdmin, 403);
                    $site = Site::whereNull('organization_id')->lockForUpdate()->findOrFail($request->route('site'));
                }
                $operation($site);
            });
        } catch (ModelNotFoundException|HttpException $exception) {
            throw $exception;
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['recovery' => $exception->getMessage()]);
        }

        return back()->with('status', $status ?? Copy::text('messages.site-recovery-controller.request-recorded-progress-appears-on-the-site-e9c12b7'));
    }
}
