<?php

namespace MM\Aeris\Workers\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Api\Models\ApiToken;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Organizations\Services\OrganizationAccess;
use MM\Aeris\Sites\Services\ResourcePlans;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Services\AerisWorker;
use RuntimeException;

class WorkerResourceController extends Controller
{
    /**
     * Configure the worker's durable, authoritative environment ceiling.
     *
     * @param  Request  $request  Operator request or portal-wide API token.
     * @param  int  $worker  Registered worker identifier.
     * @return JsonResponse|RedirectResponse Updated capacity or an explicit error.
     */
    public function updateLimit(Request $request, int $worker): JsonResponse|RedirectResponse
    {
        $token = $request->attributes->get(ApiToken::class);
        if ($token instanceof ApiToken) {
            abort_unless($token->organization_id === null && $token->allows('workers:write'), 403);
        }
        $data = $request->validate(['limit' => ['present', 'nullable', 'integer', 'min:1', 'max:100000']]);
        $limit = $data['limit'] === null ? null : (int) $data['limit'];
        try {
            $status = DB::transaction(function () use ($worker, $limit): array {
                $connection = WorkerConnection::whereKey($worker)->lockForUpdate()->firstOrFail();
                $client = AerisWorker::forConnection($connection);
                $client->setEnvironmentLimit($limit);
                $status = $client->resourceStatus();
                $connection->forceFill(['resource_status' => $status, 'checked_at' => now()])->saveOrFail();

                return $status;
            });
        } catch (RuntimeException $exception) {
            $message = 'The worker limit could not be confirmed. Refresh the connection before retrying. '.$exception->getMessage();
            if ($token instanceof ApiToken) {
                return response()->json(['message' => $message], 502);
            }

            return redirect()->route('workers.show', $worker)->withErrors(['worker' => $message]);
        }
        if ($token instanceof ApiToken) {
            return response()->json(['capacity' => ResourcePlans::publicStatus($status)])->header('Cache-Control', 'no-store');
        }

        return redirect()->route('workers.show', $worker)->with('status', 'Worker environment limit updated.');
    }

    /**
     * Inspect advertised sizes and capacity without placing or reserving an environment.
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
            'disk_mb' => ['sometimes', 'integer', 'min:0', 'max:1048576'],
            'site_id' => ['sometimes', 'integer', 'min:1'],
        ]);
        $site = null;
        if (isset($data['site_id'])) {
            abort_unless($token->allows('sites:read'), 403);
            $site = $token->sitesQuery()->with('rootEnvironment', 'environments')->findOrFail($data['site_id']);
        }
        $environment = $data['environment'];
        $disk = (int) ($data['disk_mb'] ?? 0);
        $sameWorker = $site?->rootEnvironment !== null
            && (int) $site->rootEnvironment->worker_connection_id === (int) $connection->id;
        $hasGroup = $site?->environments->contains('worker_connection_id', $connection->id) ?? false;
        $workerClient = AerisWorker::forConnection($connection);
        $status = ResourcePlans::status($workerClient);
        $placementSupported = $site === null || $sameWorker;
        if ($site !== null && ! $sameWorker && $site->organization_id !== null && ! $site->reserve_all_environments) {
            try {
                $workerClient->checkThemeSeedSupport(group: $hasGroup);
                $placementSupported = true;
            } catch (RuntimeException $exception) {
                report($exception);
            }
        }
        $sizes = [];
        foreach (ResourcePlans::advertisedProfiles($status) as $name => $plan) {
            $allocation = $plan[$environment];
            $allocation['disk_mb'] = $disk;
            $errors = [];
            try {
                if ($site !== null && ($hasGroup || ! $site->reserve_all_environments)) {
                    ResourcePlans::assertSlotCapacity($status, $site, $allocation, $environment, newSite: ! $hasGroup);
                } else {
                    ResourcePlans::assertCapacity($status, [$environment => $allocation]);
                }
            } catch (ValidationException $exception) {
                $errors = $exception->errors();
            }
            $sizes[] = ['name' => $name, 'resources' => $allocation, 'available' => $errors === [], 'errors' => $errors];
        }
        $assigned = $site?->organization_id === null ? null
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
            $organization = $access->lockForManagement((int) $request->route('organization'), $access->actor($request));
            abort_unless($organization->workerAssignments()->where('worker_connection_id', $worker)->exists(), 404);
        }
        $data = $request->validate([
            'environment' => ['sometimes', 'required', 'in:development,staging,production'],
            'reserve_all_environments' => ['sometimes', 'boolean'],
        ]);
        $environment = $data['environment'] ?? 'development';
        $reserveAll = $request->boolean('reserve_all_environments');
        $status = ResourcePlans::status(AerisWorker::forConnection(WorkerConnection::findOrFail($worker)));
        $capacity = ResourcePlans::publicStatus($status);
        $profiles = ResourcePlans::advertisedProfiles($status);
        try {
            $plan = ResourcePlans::suggest(ResourcePlans::profiles()['standard'], $status,
                states: [$environment => 'provisioning'], reserveAll: $reserveAll);
        } catch (ValidationException $exception) {
            return response()->json(['capacity' => $capacity, 'profiles' => $profiles, 'errors' => $exception->errors()], 422)
                ->header('Cache-Control', 'no-store');
        }

        return response()->json(['capacity' => $capacity, 'profiles' => $profiles, 'suggested_plan' => $plan])->header('Cache-Control', 'no-store');
    }
}
