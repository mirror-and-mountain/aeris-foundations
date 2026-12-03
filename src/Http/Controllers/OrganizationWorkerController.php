<?php

namespace MM\Aeris\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Models\Organization;
use MM\Aeris\Models\SiteEnvironment;
use MM\Aeris\Models\SiteRecovery;
use MM\Aeris\Models\WorkerConnection;
use MM\Aeris\Services\OrganizationAccess;

class OrganizationWorkerController extends Controller
{
    /**
     * Assign a saved worker while preserving the cross-database deletion guard.
     *
     * @param  Request  $request
     * @param  Organization  $organization
     * @param  OrganizationAccess  $access
     * @return RedirectResponse
     */
    public function store(Request $request, Organization $organization, OrganizationAccess $access): RedirectResponse
    {
        $data = $request->validate(['worker_connection_id' => ['required', 'integer', 'min:1']]);
        $workerId = (int) $data['worker_connection_id'];
        DB::connection()->transaction(function () use ($organization, $access, $workerId): void {
            WorkerConnection::query()->lockForUpdate()->findOrFail($workerId);
            DB::transaction(function () use ($organization, $access, $workerId): void {
                $organization = $access->lockForManagement($organization->id, null);
                if ($organization->workerAssignments()->where('worker_connection_id', $workerId)->exists()) {
                    throw ValidationException::withMessages(['worker_connection_id' => 'This worker is already assigned to the organization.']);
                }
                $organization->workerAssignments()->create(['worker_connection_id' => $workerId]);
            });
        });

        return back()->with('status', 'Worker assigned. This does not yet allocate or isolate user sites.');
    }

    /**
     * Remove an assignment only when no organization environment references it.
     *
     * @param  Organization  $organization
     * @param  int  $worker
     * @param  OrganizationAccess  $access
     * @return RedirectResponse
     */
    public function destroy(Organization $organization, int $worker, OrganizationAccess $access): RedirectResponse
    {
        DB::connection()->transaction(function () use ($organization, $worker, $access): void {
            WorkerConnection::query()->lockForUpdate()->find($worker);
            DB::transaction(function () use ($organization, $worker, $access): void {
                $organization = $access->lockForManagement($organization->id, null);
                $assignment = $organization->workerAssignments()->where('worker_connection_id', $worker)->lockForUpdate()->firstOrFail();
                if (SiteEnvironment::where('worker_connection_id', $worker)
                    ->whereHas('site', fn ($query) => $query->where('organization_id', $organization->id))->exists()
                    || SiteRecovery::where('destination_worker_id', $worker)->whereIn('site_id', $organization->sites()->select('id'))
                        ->whereIn('state', ['queued', 'running', 'unknown', 'failed'])->exists()) {
                    throw ValidationException::withMessages(['worker_connection_id' => 'This organization still has environments assigned to the worker.']);
                }
                $assignment->deleteOrFail();
            });
        });

        return back()->with('status', 'Worker assignment removed. No worker or site data was changed.');
    }
}
