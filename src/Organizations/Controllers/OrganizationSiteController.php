<?php

namespace MM\Aeris\Organizations\Controllers;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MM\Aeris\Api\Models\ApiToken;
use MM\Aeris\Api\Support\ApiResources;
use MM\Aeris\Features\Features;
use MM\Aeris\Forms\FormFields;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Integrations\Cloudflare\Exceptions\CloudflareHostnameConflict;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareApi;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareRouting;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareWorkerCompatibility;
use MM\Aeris\Organizations\Services\OrganizationAccess;
use MM\Aeris\Portal\Services\OperationTelemetry;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Services\EnvironmentDeletionCleanup;
use MM\Aeris\Sites\Services\EnvironmentSizes;
use MM\Aeris\Sites\Services\EnvironmentUptime;
use MM\Aeris\Sites\Services\ResourcePlans;
use MM\Aeris\Sites\Services\SiteEnvironmentOperations;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\Models;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Services\AerisWorker;
use RuntimeException;

class OrganizationSiteController extends Controller
{
    /**
     * Run a user site lifecycle operation with a durable uncertainty reservation.
     *
     * @param  Request  $request
     * @param  int  $organization
     * @param  int  $site
     * @param  OrganizationAccess  $access
     * @return RedirectResponse
     */
    public function lifecycle(Request $request, int $organization, int $site, OrganizationAccess $access): RedirectResponse
    {
        $data = $request->validate(['action' => ['required', 'in:start,stop,remove']]);
        $org = $access->lockForManagement($organization, $access->actor($request));
        $candidate = $org->sites()->with('rootEnvironment')->findOrFail($site);
        $workerId = $candidate->rootEnvironment?->worker_connection_id;
        abort_unless($workerId !== null, 404);

        [$connection, $environmentId, $revision, $slug, $url, $port, $previousStatus] = DB::connection()->transaction(function () use ($request, $data, $organization, $site, $workerId, $access): array {
            $connection = WorkerConnection::query()->lockForUpdate()->findOrFail($workerId);

            return DB::transaction(function () use ($request, $data, $organization, $site, $workerId, $access, $connection): array {
                $org = $access->lockForManagement($organization, $access->actor($request));
                abort_unless($org->workerAssignments()->where('worker_connection_id', $workerId)->exists(), 404);
                $current = $org->sites()->lockForUpdate()->findOrFail($site);
                $environment = $current->rootEnvironment()->lockForUpdate()->firstOrFail();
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
        } catch (RuntimeException $exception) {
            OperationTelemetry::lifecycle('failed', $data['action'], $site, $environmentId, $workerId);
            report($exception);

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
                'status_revision' => $revision + 1,
            ]);
        });
        OperationTelemetry::lifecycle('succeeded', $data['action'], $site, $environmentId, $workerId);

        return back()->with('status', $result['status'] === 'failed'
            ? Copy::text('messages.users.site-creation.the-worker-operation-completed-but-the-site')
            : Copy::text('messages.users.site-creation.worker-operation-completed-public-dns-tls-and'));
    }

    /**
     * Refresh a confirmed site's worker status without claiming public readiness.
     *
     * @param  Request  $request
     * @param  int  $organization
     * @param  int  $site
     * @param  OrganizationAccess  $access
     * @return RedirectResponse
     */
    public function refresh(Request $request, int $organization, int $site, OrganizationAccess $access): RedirectResponse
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

        return back()->with('status', $wordpress
            ? Copy::text('messages.users.site-creation.site-information-updated-the-worker-site-identifier')
            : Copy::text('messages.users.site-creation.worker-status-refreshed-public-dns-tls-and'));
    }

    /**
     * Permanently delete a confirmed worker site after explicit confirmation.
     *
     * @param  Request  $request
     * @param  int  $organization
     * @param  int  $site
     * @param  OrganizationAccess  $access
     * @return RedirectResponse|JsonResponse
     */
    public function destroy(Request $request, int $organization, int $site, OrganizationAccess $access): RedirectResponse|JsonResponse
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
     * @param  int  $organization
     * @param  OrganizationAccess  $access
     * @return View
     */
    public function create(Request $request, int $organization, OrganizationAccess $access): View
    {
        $organization = $access->lockForManagement($organization, $access->actor($request));
        $workerIds = $organization->workerAssignments()->orderBy('id')->pluck('worker_connection_id');

        return view('aeris::organizations.site-create', [
            'organization' => $organization,
            'workers' => WorkerConnection::query()->whereIn('id', $workerIds)->orderBy('name')->get(),
            'defaultWorkerId' => null,
            'automaticDomains' => app(CloudflareApi::class)->automaticDomains(),
            'creationForm' => app(Features::class)->form('site', $request),
        ]);
    }

    /**
     * Check only a hosting worker this actor is authorized to use for this organization.
     *
     * @param  Request  $request  Organization administrator request.
     * @param  int  $organization  Authorized organization.
     * @param  int  $worker  Selected assigned worker.
     * @param  OrganizationAccess  $access  Organization authorization.
     * @param  CloudflareWorkerCompatibility  $compatibility  Worker capability checks.
     * @return JsonResponse Capability result without worker credentials or tunnel identifiers.
     */
    public function checkDomainWorker(Request $request, int $organization, int $worker, OrganizationAccess $access, CloudflareWorkerCompatibility $compatibility): JsonResponse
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
     * @param  int  $organization
     * @param  OrganizationAccess  $access
     * @return RedirectResponse|JsonResponse
     */
    public function store(Request $request, int $organization, OrganizationAccess $access): RedirectResponse|JsonResponse
    {
        $access->lockForManagement($organization, $access->actor($request));
        $data = $request->validate([
            'slug' => ['required', 'string', 'regex:/\A[a-z0-9][a-z0-9_-]{0,40}\z/'],
            'title' => ['required', 'string', 'max:160', 'not_regex:/[\r\n]/'],
            'domain_id' => ['prohibited'],
            'environment' => ['sometimes', 'required', 'in:development,staging,production'],
            'reserve_all_environments' => ['prohibited'],
            'uptime_enabled' => ['sometimes', 'boolean'],
            'worker_connection_id' => ['required', 'integer', 'min:1'],
            'admin_user' => ['required', 'string', 'max:60', 'not_regex:/[\r\n]/'],
            'admin_email' => ['required', 'email:rfc', 'max:254'],
            'password' => ['required', 'string', 'min:12', 'max:256', 'confirmed', 'not_regex:/[\r\n]/'],
        ], ['domain_id.prohibited' => 'Create the site first, then connect a custom domain through the enabled Cloudflare Domains & Tunnels service.']);
        $data['environment'] ??= 'development';
        $extensions = app(FormFields::class)->validate('site', 'create', $request);
        foreach (['title' => 160, 'admin_user' => 60, 'admin_email' => 254, 'password' => 256] as $field => $limit) {
            if (strlen($data[$field]) > $limit) {
                throw ValidationException::withMessages([$field => "This field must be at most $limit bytes."]);
            }
        }
        $workerId = (int) $data['worker_connection_id'];
        $organizationRecord = Models::organization()::findOrFail($organization);
        abort_unless($organizationRecord->workerAssignments()->where('worker_connection_id', $workerId)->exists(), 404);
        $plan = ResourcePlans::fromInput($request->all(), $data['environment']);
        $allocation = $plan[$data['environment']];
        if ($organizationRecord->site_limit !== null && $organizationRecord->sites()->count() >= $organizationRecord->site_limit) {
            throw ValidationException::withMessages(['site' => Copy::text('messages.users.site-creation.this-organization-has-reached-its-site-limit')]);
        }
        if (Site::where('slug', $data['slug'])->exists()) {
            throw ValidationException::withMessages(['site' => Copy::text('messages.users.site-creation.the-site-slug-or-domain-is-already')]);
        }
        $status = ResourcePlans::status(AerisWorker::forConnection(WorkerConnection::findOrFail($workerId)));
        $size = EnvironmentSizes::assertAvailable($allocation, $data['environment'], $request->input('size'));
        ResourcePlans::assertCapacity($status, $plan, states: [$data['environment'] => 'provisioning']);
        try {
            $publicUrl = app(CloudflareRouting::class)->siteUrl($data['slug'], $data['environment'], $workerId);
            if ($publicUrl !== null) {
                app(CloudflareRouting::class)->ensureWorkerTunnel($workerId);
            }
        } catch (RuntimeException $exception) {
            report($exception);
            throw ValidationException::withMessages(['domain_id' => $exception->getMessage()]);
        }
        try {
            [$connection, $site] = DB::connection()->transaction(function () use ($request, $data, $organization, $workerId, $access, $publicUrl, $allocation, $plan, $size, $extensions): array {
                $connection = WorkerConnection::query()->lockForUpdate()->findOrFail($workerId);
                if (app(CloudflareRouting::class)->siteUrl($data['slug'], $data['environment'], $workerId) !== $publicUrl) {
                    throw ValidationException::withMessages(['worker_connection_id' => Copy::text('pages.workers.routing.errors.policy-changed')]);
                }
                $site = DB::transaction(function () use ($request, $data, $organization, $workerId, $access, $publicUrl, $allocation, $plan, $size, $extensions): Site {
                    $org = $access->lockForManagement($organization, $access->actor($request));
                    abort_unless($org->workerAssignments()->where('worker_connection_id', $workerId)->exists(), 404);
                    if ($org->site_limit !== null && $org->sites()->count() >= $org->site_limit) {
                        throw ValidationException::withMessages(['site' => Copy::text('messages.users.site-creation.this-organization-has-reached-its-site-limit')]);
                    }
                    $site = new Site(['slug' => $data['slug'], 'title' => $data['title'], 'resource_plan' => $plan]);
                    $org->sites()->save($site);
                    if ($extensions !== []) {
                        app(FormFields::class)->save($site, $extensions);
                    }
                    $environment = $site->environments()->create([
                        'name' => $data['environment'], 'worker_site_slug' => $data['slug'], 'worker_connection_id' => $workerId,
                        'status' => 'provisioning', 'worker_claim_confirmed' => false,
                        'pending_url' => $publicUrl,
                        'resource_allocation' => $allocation,
                        'size_snapshot' => ['name' => $size['name'], 'allocation' => $allocation],
                    ]);
                    app(EnvironmentUptime::class)->setEnabled($environment, (bool) ($data['uptime_enabled'] ?? false));
                    if ($publicUrl !== null) {
                        app(SiteEnvironmentOperations::class)->reserveAddress($environment, $publicUrl);
                    }

                    return $site;
                });

                return [$connection, $site];
            });
        } catch (UniqueConstraintViolationException $exception) {
            if (! Site::where('slug', $data['slug'])->exists()) {
                throw $exception;
            }
            report($exception);
            throw ValidationException::withMessages(['site' => Copy::text('messages.users.site-creation.the-site-slug-or-domain-is-already')]);
        }

        try {
            $worker = AerisWorker::forConnection($connection);
            $payload = [
                'slug' => $data['slug'], 'title' => $data['title'], 'port' => 0, 'auto_port' => true,
                'environment' => $data['environment'],
                'admin_user' => $data['admin_user'],
                'admin_email' => $data['admin_email'], 'admin_password' => $data['password'],
                'resources' => $allocation,
            ];
            if ($publicUrl !== null) {
                $payload += ['public_url' => $publicUrl, 'managed_ingress' => true];
            }
            $result = $worker->createSite($payload);
            if ($data['environment'] !== 'development' && ($result['environment'] ?? null) !== $data['environment']) {
                throw new RuntimeException(Copy::text('messages.users.site-creation.the-worker-did-not-confirm-the-requested'));
            }
        } catch (RuntimeException $exception) {
            report($exception);
            DB::transaction(function () use ($site): void {
                $site->rootEnvironment()->where('worker_claim_confirmed', false)->lockForUpdate()->first()?->update([
                    'status' => 'failed', 'error' => Copy::text('messages.users.site-creation.the-request-failed-or-its-outcome-is-unknown-do-not-retry-until-the-outcome-is-known'),
                ]);
            });

            if ($request->expectsJson()) {
                return response()->json([
                    'message' => Copy::text('messages.users.site-creation.the-request-failed-or-its-outcome-is-unknown-the-reservation-was-retained-do-not-retry-until-the-outcome-is-known'),
                ], 409);
            }

            return redirect()->route('organizations.show', $organization)
                ->withErrors(['worker' => Copy::text('messages.users.site-creation.the-request-failed-or-its-outcome-is-unknown-the-reservation-was-retained-do-not-retry-until-the-outcome-is-known')]);
        }
        DB::transaction(function () use ($organization, $site, $result): void {
            $locked = Models::organization()::query()->lockForUpdate()->findOrFail($organization);
            $current = $locked->sites()->lockForUpdate()->findOrFail($site->id);
            $environment = $current->rootEnvironment()->lockForUpdate()->firstOrFail();
            abort_unless(! $environment->worker_claim_confirmed && $environment->worker_site_slug === $result['slug'], 409);
            $environment->update([
                'port' => $result['port'], 'url' => $result['url'], 'status' => $result['status'],
                'error' => $result['error'], 'worker_claim_confirmed' => true,
                'pending_url' => null,
            ]);
        });

        if ($publicUrl !== null) {
            try {
                app(CloudflareRouting::class)->publishSite($site->rootEnvironment()->firstOrFail());
            } catch (RuntimeException $exception) {
                report($exception);
                $message = ($exception instanceof CloudflareHostnameConflict ? $exception->getMessage().' ' : '')
                    .Copy::text('messages.shared.runtime.site-route-unconfirmed');

                return $request->expectsJson() ? response()->json(['message' => $message], 409) : back()->withErrors(['routing' => $message]);
            }
        }
        $message = $publicUrl === null
            ? Copy::text('messages.shared.runtime.site-provision-local')
            : Copy::text('messages.shared.runtime.site-provision-routed');
        $siteUrl = route('organizations.sites.show', [$organization, $site->id]);
        if ($request->expectsJson()) {
            if ($request->attributes->get(ApiToken::class) instanceof ApiToken) {
                return response()->json(['data' => ApiResources::site($site->fresh()), 'message' => $message], 202);
            }
            $request->session()->flash('status', $message);

            return response()->json(['message' => $message, 'redirect_url' => $siteUrl], 202);
        }

        return redirect()->to($siteUrl)->with('status', $message);
    }
}
