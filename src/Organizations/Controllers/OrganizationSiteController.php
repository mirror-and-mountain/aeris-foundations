<?php

namespace MM\Aeris\Organizations\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MM\Aeris\Applications\ApplicationRegistry;
use MM\Aeris\CustomerPortal\Models\PortalMembership;
use MM\Aeris\CustomerPortal\Services\CustomerBillingGate;
use MM\Aeris\Features\Features;
use MM\Aeris\Forms\FormFields;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareApi;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareWorkerCompatibility;
use MM\Aeris\Organizations\Services\OrganizationAccess;
use MM\Aeris\Portal\Services\OperationTelemetry;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Services\EnvironmentDeletionCleanup;
use MM\Aeris\Sites\Services\EnvironmentIssues;
use MM\Aeris\Sites\Services\EnvironmentSizes;
use MM\Aeris\Sites\Services\OrganizationSiteProvisioner;
use MM\Aeris\Sites\Services\ResourcePlans;
use MM\Aeris\Sites\Services\SiteEnvironmentOperations;
use MM\Aeris\Sites\Services\SiteProvisioningFailed;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\Models;
use MM\Aeris\Workers\Exceptions\WorkerCapacityRejected;
use MM\Aeris\Workers\Exceptions\WorkerRejected;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Services\AerisWorker;
use RuntimeException;

class OrganizationSiteController extends Controller
{
    /**
     * Run a user site lifecycle operation with a durable uncertainty reservation.
     *
     * @param  Request  $request
     * @param  string  $organization
     * @param  string  $site
     * @param  OrganizationAccess  $access
     * @return RedirectResponse
     */
    public function lifecycle(Request $request, string $organization, string $site, OrganizationAccess $access,
        CustomerBillingGate $billingGate): RedirectResponse
    {
        $data = $request->validate(['action' => ['required', 'in:start,stop,remove']]);
        $org = $access->lockForManagement($organization, $access->actor($request));
        $candidate = $org->sites()->with('rootEnvironment')->findOrFail($site);
        $workerId = $candidate->rootEnvironment?->worker_connection_id;
        abort_unless($workerId !== null, 404);

        [$connection, $environmentId, $revision, $slug, $url, $port, $previousStatus] = DB::connection()->transaction(function () use ($request, $data, $organization, $site, $workerId, $access, $billingGate): array {
            $connection = WorkerConnection::query()->lockForUpdate()->findOrFail($workerId);

            return DB::transaction(function () use ($request, $data, $organization, $site, $workerId, $access, $connection, $billingGate): array {
                $org = $access->lockForManagement($organization, $access->actor($request));
                abort_unless($org->workerAssignments()->where('worker_connection_id', $workerId)->exists(), 404);
                $current = $org->sites()->lockForUpdate()->findOrFail($site);
                $environment = $current->rootEnvironment()->lockForUpdate()->firstOrFail();
                if ($data['action'] === 'start') {
                    $billingGate->assertCanStart($current->id);
                }
                abort_unless($environment->worker_claim_confirmed
                    && ! $environment->worker_deletion_pending && $environment->worker_action_pending === null
                    && $environment->worker_connection_id === $workerId && $environment->worker_site_slug === $current->slug
                    && $environment->url !== null && $environment->port !== null, 409);
                $allowed = match ($data['action']) {
                    'start' => ['stopped', 'removed'],
                    'stop' => ['ready', 'failed', 'stopped'],
                    'remove' => ['ready', 'failed', 'stopped', 'removed'],
                };
                abort_unless(in_array($environment->status, $allowed, true), 409);
                $revision = $environment->status_revision + 1;
                $environment->update(['worker_action_pending' => $data['action'], 'status_revision' => $revision]);

                return [$connection, $environment->id, $revision, $current->slug, $environment->url, $environment->port, $environment->status];
            });
        });

        OperationTelemetry::lifecycle('requested', $data['action'], $site, $environmentId, $workerId);
        try {
            $result = AerisWorker::forConnection($connection)->operateSite($slug, $data['action']);
            if ($result['url'] !== $url || $result['port'] !== $port) {
                throw new RuntimeException(Copy::text('messages.users.site-creation.the-worker-returned-a-site-with-an'));
            }
            $expectedStatuses = match ($data['action']) {
                'start' => ['ready'],
                'stop' => $previousStatus === 'failed' ? ['failed'] : ['stopped'],
                'remove' => $previousStatus === 'failed' ? ['failed'] : ['removed'],
            };
            if (! in_array($result['status'], $expectedStatuses, true)) {
                throw new RuntimeException(Copy::text('messages.users.site-creation.the-worker-returned-an-unexpected-lifecycle-status'));
            }
        } catch (WorkerRejected $exception) {
            OperationTelemetry::lifecycle('failed', $data['action'], $site, $environmentId, $workerId);
            EnvironmentIssues::recordRejected($environmentId, $data['action'], $revision, $exception->reason());

            return back()->withErrors($exception instanceof WorkerCapacityRejected
                ? ['resources' => $exception->getMessage()]
                : ['worker' => EnvironmentIssues::rejectionMessage($data['action'], $exception->reason())]);
        } catch (RuntimeException $exception) {
            OperationTelemetry::lifecycle('failed', $data['action'], $site, $environmentId, $workerId);
            report($exception);
            EnvironmentIssues::recordUnconfirmed($environmentId, $data['action'], $revision);

            return back()->withErrors(['worker' => Copy::text('messages.users.site-creation.the-worker-operation-could-not-be-confirmed')]);
        }

        DB::transaction(function () use ($request, $organization, $site, $workerId, $environmentId, $revision, $slug, $url, $port, $data, $result, $access): void {
            $org = $access->lockForManagement($organization, $access->actor($request));
            $current = $org->sites()->lockForUpdate()->findOrFail($site);
            $environment = $current->rootEnvironment()->lockForUpdate()->firstOrFail();
            abort_unless($environment->id === $environmentId && $environment->worker_claim_confirmed
                && ! $environment->worker_deletion_pending && $environment->worker_action_pending === $data['action']
                && $environment->status_revision === $revision && $environment->worker_connection_id === $workerId
                && $environment->worker_site_slug === $slug && $environment->url === $url && $environment->port === $port, 409);
            $environment->update([
                'worker_action_pending' => null, 'status' => $result['status'], 'error' => $result['error'],
                'status_revision' => $revision + 1, ...EnvironmentIssues::CLEARED,
            ]);
        });
        OperationTelemetry::lifecycle('succeeded', $data['action'], $site, $environmentId, $workerId);

        if ($result['error'] !== null && $result['status'] !== 'failed') {
            return back()->withErrors(['worker' => Copy::text('messages.sites.environments.actions.lifecycle-reported-error')]);
        }

        return back()->with('status', SiteEnvironmentOperations::lifecycleNotice($data['action'], $result['status']));
    }

    /**
     * Refresh a confirmed site's worker status without claiming public readiness.
     *
     * @param  Request  $request
     * @param  string  $organization
     * @param  string  $site
     * @param  OrganizationAccess  $access
     * @return RedirectResponse
     */
    public function refresh(Request $request, string $organization, string $site, OrganizationAccess $access): RedirectResponse
    {
        $data = $request->validate(['source' => ['nullable', 'in:wordpress']]);
        $wordpress = ($data['source'] ?? null) === 'wordpress';
        $org = $access->lockForManagement($organization, $access->actor($request));
        $site = $org->sites()->with('rootEnvironment')->findOrFail($site);
        $environment = $site->rootEnvironment;
        abort_unless($environment && $environment->worker_claim_confirmed && ! $environment->worker_deletion_pending && $environment->worker_action_pending === null && $environment->worker_connection_id !== null
            && is_string($environment->worker_site_slug) && $environment->worker_site_slug === $site->slug, 404);
        abort_if($wordpress && $environment->status !== 'ready', 409);
        $connection = WorkerConnection::query()->findOrFail($environment->worker_connection_id);
        try {
            $worker = AerisWorker::forConnection($connection);
            $result = $wordpress ? $worker->updateSiteInformation($environment->worker_site_slug) : $worker->getSite($environment->worker_site_slug);
            if ((! $wordpress && $result['url'] !== $environment->url) || $result['port'] !== $environment->port) {
                throw new RuntimeException(Copy::text('messages.users.site-creation.the-worker-returned-a-site-with-an'));
            }
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['worker' => Copy::text('messages.users.site-creation.could-not-refresh-the-worker-site-ask')]);
        }
        DB::transaction(function () use ($request, $organization, $site, $environment, $result, $access, $wordpress): void {
            $org = $access->lockForManagement($organization, $access->actor($request));
            $current = $org->sites()->lockForUpdate()->findOrFail($site->id);
            $currentEnvironment = $current->rootEnvironment()->lockForUpdate()->firstOrFail();
            abort_unless($currentEnvironment->id === $environment->id && $currentEnvironment->worker_claim_confirmed
                && ! $currentEnvironment->worker_deletion_pending
                && $currentEnvironment->worker_action_pending === null
                && $currentEnvironment->worker_connection_id === $environment->worker_connection_id
                && $currentEnvironment->worker_site_slug === $result['slug']
                && $current->slug === $result['slug']
                && $currentEnvironment->url === $environment->url && $currentEnvironment->port === $environment->port
                && $currentEnvironment->status_revision === $environment->status_revision, 409);
            $currentEnvironment->update([
                'status' => $result['status'], 'error' => $result['error'],
                'status_revision' => $currentEnvironment->status_revision + 1,
            ]);
            if ($wordpress) {
                $current->update(['title' => $result['title']]);
                $currentEnvironment->update(['url' => $result['url']]);
            }
        });

        return back()->with('status', Copy::text(match (true) {
            $wordpress => 'messages.users.site-creation.site-information-updated-the-worker-site-identifier',
            $environment->status === 'provisioning' && $result['status'] === 'ready' && $result['error'] === null => 'messages.shared.runtime.site-provisioned',
            default => 'messages.sites.environments.actions.environment-status-refreshed',
        }));
    }

    /**
     * Permanently delete a confirmed worker site after explicit confirmation.
     *
     * @param  Request  $request
     * @param  string  $organization
     * @param  string  $site
     * @param  OrganizationAccess  $access
     * @return RedirectResponse
     */
    public function destroy(Request $request, string $organization, string $site, OrganizationAccess $access): RedirectResponse
    {
        $data = $request->validate(['confirmation' => ['required', 'string']]);
        $org = $access->lockForManagement($organization, $access->actor($request));
        $candidate = $org->sites()->with('rootEnvironment')->findOrFail($site);
        app(SiteEnvironmentOperations::class)->assertSyncIdle($candidate);
        $workerId = $candidate->rootEnvironment?->worker_connection_id;
        abort_unless($workerId !== null, 404);
        $fence = 'cleanup:'.Str::uuid();
        [$connection, $environmentId, $slug] = DB::connection()->transaction(function () use ($request, $data, $organization, $site, $workerId, $access, $fence): array {
            $connection = WorkerConnection::query()->lockForUpdate()->findOrFail($workerId);

            return DB::transaction(function () use ($request, $data, $organization, $site, $workerId, $access, $connection, $fence): array {
                $org = $access->lockForManagement($organization, $access->actor($request));
                $current = $org->sites()->lockForUpdate()->findOrFail($site);
                if (PortalMembership::where('organization_id', $org->id)->where('role', 'site_admin')
                    ->whereHas('sites', fn ($query) => $query->where('sites.id', $current->id))->exists()) {
                    throw ValidationException::withMessages(['site' => 'Remove customer site administrator assignments before deleting this site.']);
                }
                if ($data['confirmation'] !== $current->slug) {
                    throw ValidationException::withMessages(['confirmation' => Copy::text('messages.users.site-creation.enter-the-site-slug-to-confirm-permanent')]);
                }
                $environment = $current->rootEnvironment()->lockForUpdate()->firstOrFail();
                abort_unless($environment->worker_claim_confirmed
                    && ! $environment->worker_deletion_pending && $environment->worker_action_pending === null && $environment->status !== 'unknown'
                    && $environment->pending_url === null
                    && $environment->worker_connection_id === $workerId
                    && $environment->worker_site_slug === $current->slug && $current->environments()->count() === 1, 409);
                $environment->update([
                    'worker_action_pending' => $fence,
                    'status_revision' => $environment->status_revision + 1,
                ]);

                return [$connection, $environment->id, $current->slug];
            });
        });
        try {
            app(EnvironmentDeletionCleanup::class)->prepareWorkerDeletion($environmentId, $fence);
            AerisWorker::forConnection($connection)->deleteSite($slug, $slug);
        } catch (RuntimeException $exception) {
            report($exception);

            return $this->mutationError($request, ['worker' => Copy::text('messages.users.site-creation.deletion-could-not-be-confirmed-ask-management')], route('organizations.show', $organization));
        }
        DB::transaction(function () use ($organization, $site, $environmentId): void {
            $org = Models::organization()::query()->lockForUpdate()->findOrFail($organization);
            $current = $org->sites()->lockForUpdate()->findOrFail($site);
            $environment = $current->rootEnvironment()->lockForUpdate()->firstOrFail();
            abort_unless($environment->id === $environmentId && $environment->worker_deletion_pending
                && $current->environments()->count() === 1, 409);
            $environment->deleteOrFail();
            $current->deleteOrFail();
        });

        return $this->mutationSuccess($request, Copy::text('messages.users.site-creation.site-worker-data-and-owned-cloudflare-routing'), route('organizations.show', $organization));
    }

    /**
     * Show site creation and assigned workers to organization administrators.
     *
     * @param  Request  $request
     * @param  string  $organization
     * @param  OrganizationAccess  $access
     * @return View
     */
    public function create(Request $request, string $organization, OrganizationAccess $access): View
    {
        abort_unless(app(Features::class)->enabled('aeris.web-hosting'), 404);
        $organization = $access->lockForManagement($organization, $access->actor($request));
        $workerIds = $organization->workerAssignments()->orderBy('id')->pluck('worker_connection_id');

        return view('aeris::organizations.site-create', [
            'organization' => $organization,
            'workers' => WorkerConnection::query()->whereIn('id', $workerIds)->orderBy('name')->get(),
            'defaultWorkerId' => null,
            'automaticDomains' => app(CloudflareApi::class)->automaticDomains(),
            'creationForm' => app(Features::class)->form('site', $request),
            'applications' => app(ApplicationRegistry::class)->all(),
        ]);
    }

    /**
     * Check only a hosting worker this actor is authorized to use for this organization.
     *
     * @param  Request  $request  Organization administrator request.
     * @param  string  $organization  Authorized organization.
     * @param  int  $worker  Selected assigned worker.
     * @param  OrganizationAccess  $access  Organization authorization.
     * @param  CloudflareWorkerCompatibility  $compatibility  Worker capability checks.
     * @return JsonResponse Capability result without worker credentials or tunnel identifiers.
     */
    public function checkDomainWorker(Request $request, string $organization, int $worker, OrganizationAccess $access, CloudflareWorkerCompatibility $compatibility): JsonResponse
    {
        $organization = $access->lockForManagement($organization, $access->actor($request));
        abort_unless($organization->workerAssignments()->where('worker_connection_id', $worker)->exists(), 404);
        $result = $compatibility->check(WorkerConnection::findOrFail($worker));

        return response()->json($result, $result['compatible'] === null ? 503 : 200)->header('Cache-Control', 'no-store');
    }

    /**
     * Reserve a site and request provisioning without retaining its administrator password.
     *
     * @param  Request  $request
     * @param  string  $organization
     * @param  OrganizationAccess  $access
     * @return RedirectResponse|JsonResponse
     */
    public function store(Request $request, string $organization, OrganizationAccess $access): RedirectResponse|JsonResponse
    {
        $access->lockForManagement($organization, $access->actor($request));
        $applications = app(ApplicationRegistry::class);
        $application = $request->input('application', $applications->ids()[0]);
        $data = $request->validate([
            'slug' => ['required', 'string', 'regex:/\A[a-z0-9][a-z0-9_-]{0,40}\z/'],
            'application' => ['sometimes', 'required', 'string', Rule::in(app(ApplicationRegistry::class)->ids())],
            'title' => ['required', 'string', 'max:160', 'not_regex:/[\r\n]/'],
            'domain_id' => ['prohibited'],
            'cloudflare_zone_id' => ['nullable', 'string', 'regex:/\A[a-f0-9]{32}\z/'],
            'environment' => ['sometimes', 'required', 'in:development,staging,production'],
            'reserve_all_environments' => ['prohibited'],
            'uptime_enabled' => ['sometimes', 'boolean'],
            'worker_connection_id' => ['required', 'integer', 'min:1'],
            'backup_location' => ['sometimes', 'required', 'string'],
        ] + $applications->administratorRules(is_string($application) ? $application : null), ['domain_id.prohibited' => 'Create the site first, then connect a custom domain through the enabled Cloudflare Domains & Tunnels service.']);
        $data['environment'] ??= 'development';
        $data['application'] ??= $applications->ids()[0];
        $extensions = app(FormFields::class)->validate('site', 'create', $request);
        foreach (['title' => 160, 'admin_user' => 60, 'admin_email' => 254, 'password' => 256] as $field => $limit) {
            if (isset($data[$field]) && strlen($data[$field]) > $limit) {
                throw ValidationException::withMessages([$field => "This field must be at most $limit bytes."]);
            }
        }
        $organizationRecord = Models::organization()::findOrFail($organization);
        $plan = ResourcePlans::fromInput($request->all(), $data['environment']);
        if (! isset($plan[$data['environment']])) {
            throw ValidationException::withMessages(['resources' => Copy::text('messages.sites.environments.plan.initial-not-included')]);
        }
        $size = EnvironmentSizes::assertAvailable($plan[$data['environment']], $data['environment'], $request->input('size'));
        if ($request->input('size') === null) {
            unset($size['id']);
        }
        try {
            $site = app(OrganizationSiteProvisioner::class)->create(
                $organizationRecord, $data, $plan, $size, $extensions,
                fn () => $access->lockForManagement($organization, $access->actor($request)));
        } catch (SiteProvisioningFailed $exception) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $exception->getMessage()], 409);
            }

            return $exception->routing ? back()->withErrors(['routing' => $exception->getMessage()])
                : redirect()->route('organizations.show', $organization)->withErrors(['worker' => $exception->getMessage()]);
        }
        $environment = $site->rootEnvironment;
        $message = Copy::text($environment?->status === 'ready' && $environment->error === null
            ? 'messages.shared.runtime.site-provisioned' : 'messages.shared.runtime.site-provision-routed');
        $siteUrl = route('organizations.sites.show', [$organization, $site->id]);
        if ($request->expectsJson()) {
            $request->session()->flash('status', $message);

            return response()->json(['message' => $message, 'redirect_url' => $siteUrl], 202);
        }

        return redirect()->to($siteUrl)->with('status', $message);
    }
}
