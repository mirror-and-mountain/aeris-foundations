<?php

namespace MM\Aeris\Api\Controllers;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use MM\Aeris\Api\Models\ApiToken;
use MM\Aeris\Api\Support\ApiResources;
use MM\Aeris\Forms\FormFields;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Organizations\Controllers\OrganizationManagementController;
use MM\Aeris\Organizations\Controllers\OrganizationSiteController;
use MM\Aeris\Organizations\Controllers\OrganizationWorkerController;
use MM\Aeris\Organizations\Services\OrganizationAccess;
use MM\Aeris\Organizations\Services\OrganizationLifecycle;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Sites\Controllers\SiteController;
use MM\Aeris\Sites\Models\SiteRecovery;
use MM\Aeris\Sites\Models\SiteSyncRun;
use MM\Aeris\Sites\Services\CreateLocalSite;
use MM\Aeris\Sites\Services\LocalSiteOperations;
use MM\Aeris\Sites\Services\LocalSiteRegistry;
use MM\Aeris\Sites\Services\SiteEnvironmentOperations;
use MM\Aeris\Sites\Services\SiteRecoveries;
use MM\Aeris\Support\Models;
use MM\Aeris\Workers\Services\WorkerUsage;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class PortalApiController extends Controller
{
    /**
     * Read one synchronization only within the token's authorized site.
     *
     * @param  Request  $request  Site-read API request.
     * @param  int  $site  Logical site identifier.
     * @param  string  $run  Synchronization identifier.
     * @return JsonResponse
     */
    public function synchronization(Request $request, int $site, string $run): JsonResponse
    {
        $this->token($request)->sitesQuery()->findOrFail($site);

        return response()->json(['data' => ApiResources::sync(SiteSyncRun::where('site_id', $site)->findOrFail($run))]);
    }

    /**
     * Read one recovery only within the token's authorized site.
     *
     * @param  Request  $request  Site-read API request.
     * @param  int  $site  Logical site identifier.
     * @param  string  $recovery  Recovery identifier.
     * @return JsonResponse
     */
    public function recovery(Request $request, int $site, string $recovery): JsonResponse
    {
        $this->token($request)->sitesQuery()->findOrFail($site);

        return response()->json(['data' => ApiResources::recovery(SiteRecovery::where('site_id', $site)->findOrFail($recovery))]);
    }

    /**
     * Queue a confirmed clone through the shared recovery safety checks.
     *
     * @param  Request  $request  Site-write API request.
     * @param  int  $site  Logical site identifier.
     * @param  SiteRecoveries  $recoveries  Recovery coordinator.
     * @return JsonResponse
     */
    public function cloneEnvironment(Request $request, int $site, SiteRecoveries $recoveries): JsonResponse
    {
        $current = $this->token($request)->sitesQuery()->findOrFail($site);
        $data = $request->validate([
            'source' => ['required', 'in:development,staging,production'],
            'destination' => ['required', 'in:development,staging,production', 'different:source'],
            'confirmation' => ['required', 'in:overwrite'], 'worker_connection_id' => ['nullable', 'integer'], 'site_id' => ['prohibited'],
        ]);
        if (isset($data['worker_connection_id'])) {
            $this->token($request)->workersQuery()->findOrFail($data['worker_connection_id']);
        }
        try {
            $recovery = isset($data['worker_connection_id'])
                ? $recoveries->clone($current, $data['source'], $data['destination'], (int) $data['worker_connection_id'])
                : $recoveries->clone($current, $data['source'], $data['destination']);
        } catch (ModelNotFoundException|HttpException $exception) {
            throw $exception;
        } catch (RuntimeException $exception) {
            report($exception);

            return response()->json(['message' => $exception->getMessage()], 409);
        }

        return response()->json(['data' => ApiResources::recovery($recovery)], 202);
    }

    /**
     * List domain claims and their DNS instructions within an authorized organization.
     *
     * @param  Request  $request  The domains-read request.
     * @param  int  $organization  The organization identifier.
     * @return JsonResponse
     */
    public function domains(Request $request, int $organization): JsonResponse
    {
        $owner = $this->token($request)->organizationsQuery()->findOrFail($organization);

        return response()->json($owner->domains()->with('cloudflareHostname')->orderBy('id')
            ->paginate($this->perPage($request))->through(ApiResources::domain(...)));
    }

    /**
     * Read ownership, routing and certificate records without contacting DNS providers.
     *
     * @param  Request  $request  The domains-read request.
     * @param  int  $organization  The organization identifier.
     * @param  int  $domain  The domain claim identifier.
     * @return JsonResponse
     */
    public function domain(Request $request, int $organization, int $domain): JsonResponse
    {
        $owner = $this->token($request)->organizationsQuery()->findOrFail($organization);

        return response()->json(['data' => ApiResources::domain($owner->domains()->with('cloudflareHostname')->findOrFail($domain))]);
    }

    /**
     * List portal users without disclosing their authentication secrets.
     *
     * @param  Request  $request  The users-read request.
     * @return JsonResponse
     */
    public function users(Request $request): JsonResponse
    {
        return response()->json(Models::user()::query()->orderBy('id')->paginate($this->perPage($request))->through(ApiResources::user(...)));
    }

    /**
     * Read one portal user.
     *
     * @param  int  $user  The account identifier.
     * @return JsonResponse
     */
    public function user(int $user): JsonResponse
    {
        return response()->json(['data' => ApiResources::user(Models::user()::query()->findOrFail($user))]);
    }

    /**
     * List only registered workers visible to this credential.
     *
     * @param  Request  $request  The workers-read request.
     * @return JsonResponse
     */
    public function workers(Request $request): JsonResponse
    {
        return response()->json($this->token($request)->workersQuery()->orderBy('id')->paginate($this->perPage($request))->through(ApiResources::worker(...)));
    }

    /**
     * Read an assigned worker without exposing its private connection credentials.
     *
     * @param  Request  $request  The workers-read request.
     * @param  int  $worker  The registered worker identifier.
     * @return JsonResponse
     */
    public function worker(Request $request, int $worker): JsonResponse
    {
        return response()->json(['data' => ApiResources::worker($this->token($request)->workersQuery()->findOrFail($worker))]);
    }

    /**
     * List portal-wide organizations or the one organization owning this key.
     *
     * @param  Request  $request  The organizations-read request.
     * @return JsonResponse
     */
    public function organizations(Request $request): JsonResponse
    {
        return response()->json($this->token($request)->organizationsQuery()->orderBy('id')->paginate($this->perPage($request))->through(ApiResources::organization(...)));
    }

    /**
     * Read one organization inside the credential's boundary.
     *
     * @param  Request  $request  The organizations-read request.
     * @param  int  $organization  The organization identifier.
     * @return JsonResponse
     */
    public function organization(Request $request, int $organization): JsonResponse
    {
        return response()->json(['data' => ApiResources::organization($this->token($request)->organizationsQuery()->findOrFail($organization))]);
    }

    /**
     * Create an organization using the same validation and extension fields as the UI.
     *
     * @param  Request  $request  The portal-wide organizations-write request.
     * @param  OrganizationLifecycle  $lifecycle  Shared organization validation.
     * @return JsonResponse
     */
    public function createOrganization(Request $request, OrganizationLifecycle $lifecycle): JsonResponse
    {
        abort_unless($this->token($request)->organization_id === null, 403);
        $data = $lifecycle->details($request);
        $organization = DB::transaction(function () use ($data) {
            $organization = new (Models::organization());
            app(FormFields::class)->save($organization, $data);

            return $organization;
        });

        return response()->json(['data' => ApiResources::organization($organization)], 201);
    }

    /**
     * Update only the selected organization's metadata through its shared lifecycle.
     *
     * @param  Request  $request  The organizations-write request.
     * @param  int  $organization  The organization identifier.
     * @param  OrganizationLifecycle  $lifecycle  Shared mutation safeguards.
     * @return JsonResponse
     */
    public function updateOrganization(Request $request, int $organization, OrganizationLifecycle $lifecycle): JsonResponse
    {
        $current = $this->token($request)->organizationsQuery()->findOrFail($organization);
        $lifecycle->update($current->id, null, $lifecycle->details($request, $current->id));

        return response()->json(['data' => ApiResources::organization($current->fresh())]);
    }

    /**
     * Delete an empty, confirmed organization while retaining portal accounts.
     *
     * @param  Request  $request  The organizations-write request.
     * @param  int  $organization  The organization identifier.
     * @param  OrganizationLifecycle  $lifecycle  Shared deletion safeguards.
     * @return JsonResponse
     */
    public function deleteOrganization(Request $request, int $organization, OrganizationLifecycle $lifecycle): JsonResponse
    {
        $current = $this->token($request)->organizationsQuery()->findOrFail($organization);
        $data = $request->validate(['confirmation' => ['required', 'string']]);
        $lifecycle->delete($current->id, null, $data['confirmation']);

        return response()->json(['deleted' => true]);
    }

    /**
     * List logical sites within this credential's ownership boundary.
     *
     * @param  Request  $request  The sites-read request.
     * @return JsonResponse
     */
    public function sites(Request $request): JsonResponse
    {
        return response()->json($this->token($request)->sitesQuery()->with('environments')->orderBy('id')->paginate($this->perPage($request))->through(ApiResources::site(...)));
    }

    /**
     * Read a site together with its current environment reservations and state.
     *
     * @param  Request  $request  The sites-read request.
     * @param  int  $site  The logical-site identifier.
     * @return JsonResponse
     */
    public function site(Request $request, int $site): JsonResponse
    {
        return response()->json(['data' => ApiResources::site($this->token($request)->sitesQuery()->with('environments')->findOrFail($site))]);
    }

    /**
     * Provision a site using existing worker, ownership and complete-plan admission.
     *
     * @param  Request  $request  The sites-write request.
     * @param  OrganizationSiteController  $organizations  Shared organization provisioning.
     * @param  OrganizationAccess  $access  Shared ownership checks.
     * @return JsonResponse
     */
    public function createSite(Request $request, OrganizationSiteController $organizations, OrganizationAccess $access): JsonResponse
    {
        $data = $request->validate(['organization_id' => ['nullable', 'integer', 'min:1']]);
        $token = $this->token($request);
        $id = isset($data['organization_id']) ? (int) $data['organization_id'] : $token->organization_id;
        if ($token->organization_id !== null) {
            abort_unless($id === $token->organization_id, 404);
        }
        if ($id !== null) {
            abort_unless(PortalSetting::current()->organizationsEnabled(), 404);
            $token->organizationsQuery()->findOrFail($id);

            return $organizations->store($request, $id, $access);
        }
        $site = app(CreateLocalSite::class)->create($request->all(), app(LocalSiteRegistry::class));

        return response()->json(['data' => ApiResources::site($site)], 202);
    }

    /**
     * Assign a registered worker using the existing cross-resource locking protocol.
     *
     * @param  Request  $request  The portal-wide organizations-write request.
     * @param  int  $organization  The organization identifier.
     * @return JsonResponse
     */
    public function assignWorker(Request $request, int $organization): JsonResponse
    {
        abort_unless($this->token($request)->organization_id === null, 403);
        $current = $this->token($request)->organizationsQuery()->findOrFail($organization);

        return app(OrganizationWorkerController::class)->store($request, $current, app(OrganizationAccess::class));
    }

    /**
     * Remove an unused assignment without granting worker mutations to the credential.
     *
     * @param  Request  $request  The portal-wide organizations-write request.
     * @param  int  $organization  The organization identifier.
     * @param  int  $worker  The registered worker identifier.
     * @return JsonResponse
     */
    public function unassignWorker(Request $request, int $organization, int $worker): JsonResponse
    {
        abort_unless($this->token($request)->organization_id === null, 403);
        $current = $this->token($request)->organizationsQuery()->findOrFail($organization);

        return app(OrganizationWorkerController::class)->destroy($request, $current, $worker, app(OrganizationAccess::class), app(WorkerUsage::class));
    }

    /**
     * Change operator-defined organization limits only with a portal-wide credential.
     *
     * @param  Request  $request  The portal-wide organizations-write request.
     * @param  int  $organization  The organization identifier.
     * @return JsonResponse
     */
    public function organizationLimits(Request $request, int $organization): JsonResponse
    {
        abort_unless($this->token($request)->organization_id === null, 403);
        $current = $this->token($request)->organizationsQuery()->findOrFail($organization);

        return app(OrganizationManagementController::class)->updateLimits($request, $current, app(OrganizationAccess::class));
    }

    /**
     * Delete a confirmed site's final environment using its existing cleanup workflow.
     *
     * @param  Request  $request  The sites-write request with slug confirmation.
     * @param  int  $site  The logical-site identifier.
     * @return JsonResponse
     */
    public function deleteSite(Request $request, int $site): JsonResponse
    {
        $current = $this->token($request)->sitesQuery()->with('rootEnvironment')->findOrFail($site);
        if ($current->organization_id !== null) {
            return app(OrganizationSiteController::class)->destroy($request, $current->organization_id, $site, app(OrganizationAccess::class));
        }

        return app(SiteController::class)->destroy($request, $current, app(LocalSiteOperations::class));
    }

    /**
     * List environments only through an authorized logical site.
     *
     * @param  Request  $request  The sites-read request.
     * @param  int  $site  The logical-site identifier.
     * @return JsonResponse
     */
    public function environments(Request $request, int $site): JsonResponse
    {
        $current = $this->token($request)->sitesQuery()->findOrFail($site);

        return response()->json(['data' => $current->environments()->orderBy('id')->get()->map(ApiResources::environment(...))->all()]);
    }

    /**
     * Read an environment without accepting another site's environment identifier.
     *
     * @param  Request  $request  The sites-read request.
     * @param  int  $site  The logical-site identifier.
     * @param  int  $environment  The environment identifier.
     * @return JsonResponse
     */
    public function environment(Request $request, int $site, int $environment): JsonResponse
    {
        $current = $this->token($request)->sitesQuery()->findOrFail($site);

        return response()->json(['data' => ApiResources::environment($current->environments()->findOrFail($environment))]);
    }

    /**
     * Expose compatible configured address choices before a confirmed cutover.
     *
     * @param  Request  $request  The sites-read request.
     * @param  int  $site  The logical-site identifier.
     * @param  int  $environment  The environment identifier.
     * @param  SiteEnvironmentOperations  $operations  Shared compatibility checks.
     * @return JsonResponse
     */
    public function addresses(Request $request, int $site, int $environment, SiteEnvironmentOperations $operations): JsonResponse
    {
        $current = $this->token($request)->sitesQuery()->findOrFail($site);
        $target = $current->environments()->findOrFail($environment);

        return response()->json(['supported' => $operations->canChangeAddress($current),
            'addresses' => $operations->managedAddressOptions($target, true)]);
    }

    /**
     * Validate bounded list pagination rather than accepting unbounded inventories.
     *
     * @param  Request  $request  The list request.
     * @return int
     */
    private function perPage(Request $request): int
    {
        return (int) ($request->validate(['per_page' => ['sometimes', 'integer', 'between:1,100']])['per_page'] ?? 50);
    }

    /**
     * Resolve the independent API principal set only by Bearer authentication.
     *
     * @param  Request  $request  The authenticated request.
     * @return ApiToken
     */
    private function token(Request $request): ApiToken
    {
        $token = $request->attributes->get(ApiToken::class);
        abort_unless($token instanceof ApiToken, 401);

        return $token;
    }
}
