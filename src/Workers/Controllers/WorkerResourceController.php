<?php

namespace MM\Aeris\Workers\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Api\Models\ApiToken;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Organizations\Services\OrganizationAccess;
use MM\Aeris\Sites\Services\EnvironmentSizes;
use MM\Aeris\Sites\Services\ResourcePlans;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Services\AerisWorker;
use RuntimeException;

class WorkerResourceController extends Controller
{
    /**
     * Return the portal-defined sizes without querying or reserving worker capacity.
     *
     * @param  Request  $request  Authenticated API request.
     * @return JsonResponse The complete catalog or one environment's sizes.
     */
    public function catalog(Request $request): JsonResponse
    {
        $data = $request->validate(['environment' => ['sometimes', 'required', 'in:development,staging,production']]);
        $catalog = EnvironmentSizes::current();

        return response()->json(['data' => isset($data['environment']) ? $catalog[$data['environment']] : $catalog])
            ->header('Cache-Control', 'no-store');
    }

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
     * Inspect portal sizes and capacity without placing or reserving an environment.
     *
     * @param  Request  $request  Authenticated API request.
     * @param  int  $worker  Registered worker visible to the token.
     * @return JsonResponse Sizes and current capacity verdicts.
     */
    public function sizes(Request $request, int $worker): JsonResponse
    {
        $token = $request->attributes->get(ApiToken::class);
        abort_unless($token instanceof ApiToken, 401);
        $connection = $token->workersQuery()->findOrFail($worker);
        $data = $request->validate([
            'environment' => ['required', 'in:development,staging,production'],
            'disk_mb' => ['prohibited'],
            'site_id' => ['sometimes', 'ulid'],
        ]);
        $site = null;
        if (isset($data['site_id'])) {
            abort_unless($token->allows('sites:read'), 403);
            $site = $token->sitesQuery()->with('rootEnvironment', 'environments')->findOrFail($data['site_id']);
        }
        $environment = $data['environment'];
        $sameWorker = $site?->rootEnvironment !== null
            && (int) $site->rootEnvironment->worker_connection_id === (int) $connection->id;
        $hasGroup = $site?->environments->contains('worker_connection_id', $connection->id) ?? false;
        $workerClient = AerisWorker::forConnection($connection);
        $status = ResourcePlans::status($workerClient, $site?->id);
        $placementSupported = $site === null || $sameWorker;
        if ($site !== null && ! $sameWorker) {
            try {
                if ($site->rootEnvironment === null || $site->rootEnvironment->worker_connection_id === null) {
                    throw new RuntimeException('The source environment has no assigned worker.');
                }
                AerisWorker::forConnection(WorkerConnection::findOrFail($site->rootEnvironment->worker_connection_id))->checkThemeSeedSupport();
                $workerClient->checkThemeSeedSupport(group: $hasGroup);
                $placementSupported = true;
            } catch (RuntimeException $exception) {
                report($exception);
            }
        }
        $sizes = EnvironmentSizes::withCapacity($environment, $status);
        $assigned = $site === null ? null
            : $site->organization->workerAssignments()->where('worker_connection_id', $worker)->exists();

        return response()->json([
            'environment' => $environment, 'site_id' => $site?->id, 'worker_assigned' => $assigned,
            'placement_supported' => $placementSupported,
            'capacity' => ResourcePlans::publicStatus($status), 'sizes' => $sizes,
        ])->header('Cache-Control', 'no-store');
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
        $token = $request->attributes->get(ApiToken::class);
        if ($token instanceof ApiToken) {
            $token->workersQuery()->findOrFail($worker);
        }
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
        $capacity = ResourcePlans::publicStatus($status);
        if ($token instanceof ApiToken) {
            return response()->json(['capacity' => $capacity])->header('Cache-Control', 'no-store');
        }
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
