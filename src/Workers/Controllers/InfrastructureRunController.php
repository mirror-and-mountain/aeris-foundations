<?php

namespace MM\Aeris\Workers\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MM\Aeris\Alerts\AlertType;
use MM\Aeris\Alerts\Services\AlertEvents;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Integrations\GitHub\Services\InfrastructureActions;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Models\WorkerPool;
use MM\Aeris\Workers\Services\InfrastructureProvisioning;
use MM\Aeris\Workers\Services\WorkerPools;

class InfrastructureRunController extends Controller
{
    /**
     * Show the configured target and recent preparation runs for one pool.
     *
     * @param  WorkerPool  $pool  Selected policy.
     * @param  InfrastructureActions  $github  Configured GitHub App.
     * @return View
     */
    public function index(WorkerPool $pool, InfrastructureActions $github): View
    {
        abort_unless(app(WorkerPools::class)->enabled(), 404);
        $runs = DB::table('infrastructure_runs')->where('worker_pool_id', $pool->id)->latest()->limit(25)->get();
        $events = Schema::hasTable('infrastructure_run_events')
            ? DB::table('infrastructure_run_events')->whereIn('infrastructure_run_id', $runs->pluck('id'))
                ->orderBy('created_at')->get()->groupBy('infrastructure_run_id')
            : collect();

        return view('aeris::workers.pools.runs', [
            'pool' => $pool,
            'profiles' => $pool->profiles()->get(),
            'connectors' => Schema::hasTable('provisioning_connectors')
                ? DB::table('provisioning_connectors')->get()->keyBy('id') : collect(),
            'runs' => $runs, 'events' => $events,
            'operatorFailureAvailable' => Schema::hasColumn('infrastructure_runs', 'operator_failed_at'),
            'workers' => Schema::hasColumn('infrastructure_runs', 'worker_connection_id')
                ? WorkerConnection::whereIn('id', $runs->pluck('worker_connection_id')->filter())->get()->keyBy('id') : collect(),
        ]);
    }

    /**
     * Journal each attempt before dispatch so an ambiguous result remains visible.
     *
     * @param  Request  $request  Operator preparation inputs.
     * @param  WorkerPool  $pool  Selected policy.
     * @param  InfrastructureActions  $github  Configured GitHub App.
     * @param  InfrastructureProvisioning  $provisioning  Shared run dispatcher.
     * @return RedirectResponse
     */
    public function store(Request $request, WorkerPool $pool, InfrastructureActions $github, InfrastructureProvisioning $provisioning): RedirectResponse
    {
        abort_unless(app(WorkerPools::class)->enabled() && $pool->enabled, 404);
        $data = $request->validate([
            'profile_id' => ['required', 'integer', 'min:1'],
            'operation' => ['required', 'string', 'in:preview,preflight,provision'],
            'private_address' => ['bail', 'required', 'string', 'max:18', function ($attribute, $value, $fail): void {
                if (! InfrastructureProvisioning::validAddress($value)) {
                    $fail(Copy::text('messages.infrastructure-runs.address'));
                }
            }],
        ]);
        $provisioning->dispatch($pool->id, $github, $data['operation'], (int) $data['profile_id'], $data['private_address']);

        return to_route('infrastructure.runs.index', $pool)->with('status', Copy::text('messages.infrastructure-runs.sent'));
    }

    /**
     * Refresh GitHub status from the recorded repository and installation without changing pool membership or readiness.
     *
     * @param  WorkerPool  $pool  Owning pool.
     * @param  string  $run  Local request UUID.
     * @param  InfrastructureActions  $github  Configured GitHub App.
     * @return RedirectResponse
     */
    public function refresh(WorkerPool $pool, string $run, InfrastructureActions $github): RedirectResponse
    {
        abort_unless(app(WorkerPools::class)->enabled(), 404);
        $record = DB::table('infrastructure_runs')->where('worker_pool_id', $pool->id)->where('id', $run)->first();
        abort_unless($record && $record->run_id, 404);
        $remote = $github->run((int) $record->run_id, $github->target($record));
        DB::table('infrastructure_runs')->where('id', $run)->update(['status' => $remote['status'], 'updated_at' => now()]
            + ($remote['commit'] !== null && Schema::hasColumn('infrastructure_runs', 'commit_sha')
                && ($record->commit_sha ?? null) === null ? ['commit_sha' => $remote['commit']] : []));
        if (in_array($remote['status'], ['failure', 'cancelled', 'timed_out', 'startup_failure'], true)) {
            app(AlertEvents::class)->infrastructure($run, AlertType::InfrastructureFailed);
        }

        return to_route('infrastructure.runs.index', $pool);
    }

    /**
     * Record an inspected provisioning failure without changing the GitHub result or external resources.
     *
     * @param  Request  $request  Operator confirmation and reason.
     * @param  WorkerPool  $pool  Owning pool.
     * @param  string  $run  Local request UUID.
     * @return RedirectResponse
     */
    public function markFailed(Request $request, WorkerPool $pool, string $run): RedirectResponse
    {
        abort_unless(app(WorkerPools::class)->enabled(), 404);
        abort_unless(Schema::hasColumn('infrastructure_runs', 'operator_failed_at'), 503);
        $data = $request->validate([
            'confirmation' => ['required', 'string', 'in:'.$run],
            'reason' => ['required', 'string', 'max:500'],
        ]);
        DB::transaction(function () use ($request, $pool, $run, $data): void {
            $record = DB::table('infrastructure_runs')->where('worker_pool_id', $pool->id)
                ->where('id', $run)->lockForUpdate()->first();
            abort_unless($record, 404);
            if ($record->operation !== 'provision' || $record->status !== 'success' || $record->operator_failed_at !== null) {
                throw ValidationException::withMessages(['confirmation' => Copy::text('messages.infrastructure-runs.failure-unavailable')]);
            }
            DB::table('infrastructure_runs')->where('id', $run)->update([
                'operator_failed_at' => now(),
                'operator_failure_reason' => $data['reason'],
                'operator_failure_by' => (string) $request->user('web')->getAuthIdentifier(),
                'updated_at' => now(),
            ]);
        });
        app(AlertEvents::class)->infrastructure($run, AlertType::InfrastructureFailed);

        return to_route('infrastructure.runs.index', $pool)->with('status', Copy::text('messages.infrastructure-runs.failure-recorded'));
    }
}
