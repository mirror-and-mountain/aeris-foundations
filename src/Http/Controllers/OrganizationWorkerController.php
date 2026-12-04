<?php

namespace MM\Aeris\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Models\Organization;
use MM\Aeris\Models\WorkerConnection;
use MM\Aeris\Services\OrganizationAccess;
use MM\Aeris\Services\WorkerUsage;
use MM\Aeris\Support\Copy;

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
                    throw ValidationException::withMessages(['worker_connection_id' => Copy::text('messages.organization-worker-controller.this-worker-is-already-assigned-to-the-d2ff9fc')]);
                }
                $organization->workerAssignments()->create(['worker_connection_id' => $workerId]);
            });
        });

        return back()->with('status', Copy::text('messages.organization-worker-controller.worker-assigned-this-does-not-yet-allocate-a8864da'));
    }

    /**
     * Remove a confirmed assignment only when no organization site uses it.
     *
     * @param  Request  $request  Explicitly confirmed removal.
     * @param  Organization  $organization
     * @param  int  $worker
     * @param  OrganizationAccess  $access
     * @param  WorkerUsage  $usage
     * @return RedirectResponse
     */
    public function destroy(Request $request, Organization $organization, int $worker, OrganizationAccess $access, WorkerUsage $usage): RedirectResponse
    {
        DB::connection()->transaction(function () use ($request, $organization, $worker, $access, $usage): void {
            WorkerConnection::query()->lockForUpdate()->find($worker);
            DB::transaction(function () use ($request, $organization, $worker, $access, $usage): void {
                $organization = $access->lockForManagement($organization->id, null);
                $assignment = $organization->workerAssignments()->where('worker_connection_id', $worker)->lockForUpdate()->firstOrFail();
                if ($usage->hasSites($worker, $organization->id)) {
                    throw ValidationException::withMessages(['worker_connection_id' => Copy::text('messages.organization-worker-controller.this-organization-still-has-environments-assigned-to-e73a44b')]);
                }
                $request->validate(['confirmation' => ['required', 'accepted']]);
                $assignment->deleteOrFail();
            });
        });

        return back()->with('status', Copy::text('messages.organization-worker-controller.worker-assignment-removed-no-worker-or-site-60de47b'));
    }
}
