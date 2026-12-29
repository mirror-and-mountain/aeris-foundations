<?php

namespace MM\Aeris\Workers\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Organizations\Services\OrganizationAccess;
use MM\Aeris\Sites\Services\ResourcePlans;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Services\AerisWorker;
use RuntimeException;

class WorkerResourceController extends Controller
{
    /**
     * Refresh a worker's running container usage without saving a stale snapshot.
     *
     * @param  int  $worker  Registered worker identifier.
     * @return JsonResponse Validated usage or an explicit unavailable response.
     */
    public function usage(int $worker): JsonResponse
    {
        try {
            $rows = AerisWorker::forConnection(WorkerConnection::findOrFail($worker))->usage();
        } catch (RuntimeException $exception) {
            report($exception);

            return response()->json(['message' => $exception->getMessage()], 502)->header('Cache-Control', 'no-store');
        }

        return response()->json(['environments' => $rows])->header('Cache-Control', 'no-store');
    }

    /**
     * Preview only an authorized worker's capacity without reserving any resources.
     *
     * @param  Request  $request  Authenticated operator's capacity request.
     * @param  OrganizationAccess  $access  Organization access and assignment guards.
     * @return JsonResponse Capacity and a complete suggestion, or explicit validation errors.
     */
    public function preview(Request $request, OrganizationAccess $access): JsonResponse
    {
        $worker = (int) $request->route('worker');
        if ($request->route('organization') !== null) {
            $organization = $access->lockForManagement((string) $request->route('organization'), $access->actor($request));
            abort_unless($organization->workerAssignments()->where('worker_connection_id', $worker)->exists(), 404);
        }
        $data = $request->validate([
            'environment' => ['sometimes', 'required', 'in:development,staging,production'],
            'reserve_all_environments' => ['prohibited'],
        ]);
        $environment = $data['environment'] ?? 'development';
        $status = ResourcePlans::status(AerisWorker::forConnection(WorkerConnection::findOrFail($worker)));
        $status = ResourcePlans::placementCapacity($status, 1);
        $capacity = ResourcePlans::publicStatus($status);
        $profiles = ResourcePlans::profiles();
        try {
            $plan = ResourcePlans::suggest(ResourcePlans::profiles()['standard'], $status,
                states: [$environment => 'provisioning']);
        } catch (ValidationException $exception) {
            return response()->json(['capacity' => $capacity, 'profiles' => $profiles, 'errors' => $exception->errors()], 422)
                ->header('Cache-Control', 'no-store');
        }

        return response()->json(['capacity' => $capacity, 'profiles' => $profiles, 'suggested_plan' => $plan])->header('Cache-Control', 'no-store');
    }
}
