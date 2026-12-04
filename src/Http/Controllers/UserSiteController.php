<?php

namespace MM\Aeris\Http\Controllers;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MM\Aeris\Models\Organization;
use MM\Aeris\Models\Site;
use MM\Aeris\Models\WorkerConnection;
use MM\Aeris\Services\AerisWorker;
use MM\Aeris\Services\CloudflareApi;
use MM\Aeris\Services\CloudflareRouting;
use MM\Aeris\Services\CloudflareWorkerCompatibility;
use MM\Aeris\Services\EnvironmentDeletionCleanup;
use MM\Aeris\Services\OrganizationAccess;
use MM\Aeris\Services\SiteEnvironmentOperations;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\Models;
use RuntimeException;

class UserSiteController extends Controller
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
        abort_unless(! $request->routeIs('user.*') || config('aeris.user_site_provisioning_enabled'), 404);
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

        try {
            $result = AerisWorker::forConnection($connection)->operateSite($slug, $data['action']);
            if ($result['url'] !== $url || $result['port'] !== $port) {
                throw new RuntimeException(Copy::text('messages.user-site-controller.the-worker-returned-a-site-with-an-468bb7f'));
            }
            $expectedStatuses = match ($data['action']) {
                'start' => ['ready'],
                'stop' => $previousStatus === 'failed' ? ['failed'] : ['stopped'],
                'remove' => $previousStatus === 'failed' ? ['failed'] : ['removed'],
            };
            if (! in_array($result['status'], $expectedStatuses, true)) {
                throw new RuntimeException(Copy::text('messages.user-site-controller.the-worker-returned-an-unexpected-lifecycle-status-32d1010'));
            }
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['worker' => Copy::text('messages.user-site-controller.the-worker-operation-could-not-be-confirmed-69fbbe9')]);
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

        return back()->with('status', $result['status'] === 'failed'
            ? Copy::text('messages.user-site-controller.the-worker-operation-completed-but-the-site-1405de1')
            : Copy::text('messages.user-site-controller.worker-operation-completed-public-dns-tls-and-0b354f5'));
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
        abort_unless(! $request->routeIs('user.*') || config('aeris.user_site_provisioning_enabled'), 404);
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
                throw new RuntimeException(Copy::text('messages.user-site-controller.the-worker-returned-a-site-with-an-468bb7f'));
            }
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['worker' => Copy::text('messages.user-site-controller.could-not-refresh-the-worker-site-ask-2279511')]);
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
            ? Copy::text('messages.user-site-controller.site-information-updated-the-worker-site-identifier-868bf2e')
            : Copy::text('messages.user-site-controller.worker-status-refreshed-public-dns-tls-and-46108e4'));
    }

    /**
     * Permanently delete a confirmed worker site after explicit confirmation.
     *
     * @param  Request  $request
     * @param  int  $organization
     * @param  int  $site
     * @param  OrganizationAccess  $access
     * @return RedirectResponse
     */
    public function destroy(Request $request, int $organization, int $site, OrganizationAccess $access): RedirectResponse
    {
        abort_unless(! $request->routeIs('user.*') || config('aeris.user_site_provisioning_enabled'), 404);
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
                    throw ValidationException::withMessages(['confirmation' => Copy::text('messages.user-site-controller.enter-the-site-slug-to-confirm-permanent-f433b37')]);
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

            return redirect()->route($request->routeIs('user.*') ? 'user.organizations.show' : 'organizations.show', $organization)
                ->withErrors(['worker' => Copy::text('messages.user-site-controller.deletion-could-not-be-confirmed-ask-management-473355c')]);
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

        return redirect()->route($request->routeIs('user.*') ? 'user.organizations.show' : 'organizations.show', $organization)
            ->with('status', Copy::text('messages.user-site-controller.site-worker-data-and-owned-cloudflare-routing-fbca642'));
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
        abort_unless(! $request->routeIs('user.*') || config('aeris.user_site_provisioning_enabled'), 404);
        $organization = $access->lockForManagement($organization, $access->actor($request));
        $workerIds = $organization->workerAssignments()->orderBy('id')->pluck('worker_connection_id');

        return view('aeris::user.site-create', [
            'organization' => $organization,
            'workers' => WorkerConnection::query()->whereIn('id', $workerIds)->orderBy('name')->get(),
            'defaultWorkerId' => $request->routeIs('user.*') ? $workerIds->first() : null,
            'automaticDomains' => app(CloudflareApi::class)->automaticDomains(),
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
        abort_if($request->routeIs('user.*')
            && $organization->workerAssignments()->orderBy('id')->value('worker_connection_id') !== $worker, 404);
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
        abort_unless(! $request->routeIs('user.*') || config('aeris.user_site_provisioning_enabled'), 404);
        $access->lockForManagement($organization, $access->actor($request));
        $data = $request->validate([
            'slug' => ['required', 'string', 'regex:/\A[a-z0-9][a-z0-9_-]{0,40}\z/'],
            'title' => ['required', 'string', 'max:160', 'not_regex:/[\r\n]/'],
            'domain_id' => ['prohibited'],
            'environment' => ['sometimes', 'required', 'in:development,staging,production'],
            'worker_connection_id' => $request->routeIs('user.*') ? ['prohibited'] : ['required', 'integer', 'min:1'],
            'admin_user' => ['required', 'string', 'max:60', 'not_regex:/[\r\n]/'],
            'admin_email' => ['required', 'email:rfc', 'max:254'],
            'password' => ['required', 'string', 'min:12', 'max:256', 'confirmed', 'not_regex:/[\r\n]/'],
        ], ['domain_id.prohibited' => 'Create the site first, then connect a custom domain through the enabled Cloudflare Domains & Tunnels service.']);
        $data['environment'] ??= 'development';
        foreach (['title' => 160, 'admin_user' => 60, 'admin_email' => 254, 'password' => 256] as $field => $limit) {
            if (strlen($data[$field]) > $limit) {
                throw ValidationException::withMessages([$field => "This field must be at most $limit bytes."]);
            }
        }
        $workerId = $request->routeIs('user.*')
            ? Models::organization()::findOrFail($organization)->workerAssignments()->orderBy('id')->value('worker_connection_id')
            : (int) $data['worker_connection_id'];
        abort_if($workerId === null, 404, Copy::text('messages.guards.ask-your-portal-operator-to-configure-a-43d3eb2'));
        $workerId = (int) $workerId;
        $organizationRecord = Models::organization()::findOrFail($organization);
        abort_unless($organizationRecord->workerAssignments()->where('worker_connection_id', $workerId)->exists(), 404);
        if ($organizationRecord->site_limit !== null && $organizationRecord->sites()->count() >= $organizationRecord->site_limit) {
            throw ValidationException::withMessages(['site' => Copy::text('messages.user-site-controller.this-organization-has-reached-its-site-limit-db88816')]);
        }
        if (Site::where('slug', $data['slug'])->exists()) {
            throw ValidationException::withMessages(['site' => Copy::text('messages.user-site-controller.the-site-slug-or-domain-is-already-d363486')]);
        }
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
            [$connection, $site] = DB::connection()->transaction(function () use ($request, $data, $organization, $workerId, $access, $publicUrl): array {
                $connection = WorkerConnection::query()->lockForUpdate()->findOrFail($workerId);
                if (app(CloudflareRouting::class)->siteUrl($data['slug'], $data['environment'], $workerId) !== $publicUrl) {
                    throw ValidationException::withMessages(['worker_connection_id' => Copy::text('workers.routing.errors.policy-changed')]);
                }
                $site = DB::transaction(function () use ($request, $data, $organization, $workerId, $access, $publicUrl): Site {
                    $org = $access->lockForManagement($organization, $access->actor($request));
                    abort_unless($org->workerAssignments()->where('worker_connection_id', $workerId)->exists(), 404);
                    if ($org->site_limit !== null && $org->sites()->count() >= $org->site_limit) {
                        throw ValidationException::withMessages(['site' => Copy::text('messages.user-site-controller.this-organization-has-reached-its-site-limit-db88816')]);
                    }
                    $site = new Site(['slug' => $data['slug'], 'title' => $data['title']]);
                    $org->sites()->save($site);
                    $environment = $site->environments()->create([
                        'name' => $data['environment'], 'worker_site_slug' => $data['slug'], 'worker_connection_id' => $workerId,
                        'status' => 'provisioning', 'worker_claim_confirmed' => false,
                        'pending_url' => $publicUrl,
                    ]);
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
            throw ValidationException::withMessages(['site' => Copy::text('messages.user-site-controller.the-site-slug-or-domain-is-already-d363486')]);
        }

        try {
            $worker = AerisWorker::forConnection($connection);
            $payload = [
                'slug' => $data['slug'], 'title' => $data['title'], 'port' => 0, 'auto_port' => true,
                'environment' => $data['environment'],
                'admin_user' => $data['admin_user'],
                'admin_email' => $data['admin_email'], 'admin_password' => $data['password'],
            ];
            if ($publicUrl !== null) {
                $payload += ['public_url' => $publicUrl, 'managed_ingress' => true];
            }
            $result = $worker->createSite($payload);
            if ($data['environment'] !== 'development' && ($result['environment'] ?? null) !== $data['environment']) {
                throw new RuntimeException(Copy::text('messages.user-site-controller.the-worker-did-not-confirm-the-requested-1cd4eae'));
            }
        } catch (RuntimeException $exception) {
            report($exception);
            $site->rootEnvironment()->where('worker_claim_confirmed', false)->update([
                'status' => 'failed', 'error' => Copy::text('messages.user-site-controller.the-worker-request-failed-or-its-outcome-05c19c7'),
            ]);

            if ($request->expectsJson()) {
                return response()->json([
                    'message' => Copy::text('messages.user-site-controller.the-worker-request-failed-or-its-outcome-0d30cac'),
                ], 409);
            }

            return redirect()->route($request->routeIs('user.*') ? 'user.organizations.show' : 'organizations.show', $organization)
                ->withErrors(['worker' => Copy::text('messages.user-site-controller.the-worker-request-failed-or-its-outcome-0d30cac')]);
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
                $message = Copy::text('messages.runtime.site-route-unconfirmed');

                return $request->expectsJson() ? response()->json(['message' => $message], 409) : back()->withErrors(['routing' => $message]);
            }
        }
        $message = $publicUrl === null
            ? Copy::text('messages.runtime.site-provision-local')
            : Copy::text('messages.runtime.site-provision-routed');
        $siteUrl = route($request->routeIs('user.*') ? 'user.organizations.sites.show' : 'organizations.sites.show', [$organization, $site->id]);
        if ($request->expectsJson()) {
            $request->session()->flash('status', $message);

            return response()->json(['message' => $message, 'redirect_url' => $siteUrl], 202);
        }

        return redirect()->to($siteUrl)->with('status', $message);
    }
}
