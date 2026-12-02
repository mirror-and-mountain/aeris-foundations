<?php

namespace MM\Aeris\Http\Controllers;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MM\Aeris\Models\CloudflareRoute;
use MM\Aeris\Models\Organization;
use MM\Aeris\Models\OrganizationDomain;
use MM\Aeris\Models\Site;
use MM\Aeris\Models\WorkerConnection;
use MM\Aeris\Services\AerisWorker;
use MM\Aeris\Services\CloudflareApi;
use MM\Aeris\Services\CloudflareRouting;
use MM\Aeris\Services\DomainDns;
use MM\Aeris\Services\OrganizationAccess;
use MM\Aeris\Services\SiteEnvironmentOperations;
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
        $candidate = $org->sites()->with('developmentEnvironment')->findOrFail($site);
        $workerId = $candidate->developmentEnvironment?->worker_connection_id;
        abort_unless($workerId !== null, 404);

        [$connection, $environmentId, $revision, $slug, $url, $port, $previousStatus] = DB::connection()->transaction(function () use ($request, $data, $organization, $site, $workerId, $access): array {
            $connection = WorkerConnection::query()->lockForUpdate()->findOrFail($workerId);

            return DB::transaction(function () use ($request, $data, $organization, $site, $workerId, $access, $connection): array {
                $org = $access->lockForManagement($organization, $access->actor($request));
                abort_unless($org->workerAssignments()->where('worker_connection_id', $workerId)->exists(), 404);
                $current = $org->sites()->lockForUpdate()->findOrFail($site);
                $environment = $current->developmentEnvironment()->lockForUpdate()->firstOrFail();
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
                throw new RuntimeException('The worker returned a site with an unexpected URL or port.');
            }
            $expectedStatuses = match ($data['action']) {
                'start' => ['ready'],
                'stop' => $previousStatus === 'failed' ? ['failed'] : ['stopped'],
                'remove' => $previousStatus === 'failed' ? ['failed'] : ['removed'],
            };
            if (! in_array($result['status'], $expectedStatuses, true)) {
                throw new RuntimeException('The worker returned an unexpected lifecycle status.');
            }
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['worker' => 'The worker operation could not be confirmed. Ask management to inspect the worker before retrying.']);
        }

        DB::transaction(function () use ($request, $organization, $site, $workerId, $environmentId, $revision, $slug, $url, $port, $data, $result, $access): void {
            $org = $access->lockForManagement($organization, $access->actor($request));
            $current = $org->sites()->lockForUpdate()->findOrFail($site);
            $environment = $current->developmentEnvironment()->lockForUpdate()->firstOrFail();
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
            ? 'The worker operation completed, but the site remains failed. Ask management to inspect the worker.'
            : 'Worker operation completed. Public DNS, TLS and routing were not checked.');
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
        $site = $org->sites()->with('developmentEnvironment')->findOrFail($site);
        $environment = $site->developmentEnvironment;
        abort_unless($environment && $environment->worker_claim_confirmed && ! $environment->worker_deletion_pending && $environment->worker_action_pending === null && $environment->worker_connection_id !== null
            && is_string($environment->worker_site_slug) && $environment->worker_site_slug === $site->slug, 404);
        abort_if($wordpress && $environment->status !== 'ready', 409);
        $connection = WorkerConnection::query()->findOrFail($environment->worker_connection_id);
        try {
            $worker = AerisWorker::forConnection($connection);
            $result = $wordpress ? $worker->updateSiteInformation($environment->worker_site_slug) : $worker->getSite($environment->worker_site_slug);
            if ((! $wordpress && $result['url'] !== $environment->url) || $result['port'] !== $environment->port) {
                throw new RuntimeException('The worker returned a site with an unexpected URL or port.');
            }
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['worker' => 'Could not refresh the worker site. Ask management to inspect the worker.']);
        }
        DB::transaction(function () use ($request, $organization, $site, $environment, $result, $access, $wordpress): void {
            $org = $access->lockForManagement($organization, $access->actor($request));
            $current = $org->sites()->lockForUpdate()->findOrFail($site->id);
            $currentEnvironment = $current->developmentEnvironment()->lockForUpdate()->firstOrFail();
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
            ? 'Site information updated. The worker site identifier was not changed.'
            : 'Worker status refreshed. Public DNS, TLS and routing were not checked.');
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
        $candidate = $org->sites()->with('developmentEnvironment')->findOrFail($site);
        $workerId = $candidate->developmentEnvironment?->worker_connection_id;
        abort_unless($workerId !== null, 404);
        [$connection, $environmentId, $slug] = DB::connection()->transaction(function () use ($request, $data, $organization, $site, $workerId, $access): array {
            $connection = WorkerConnection::query()->lockForUpdate()->findOrFail($workerId);

            return DB::transaction(function () use ($request, $data, $organization, $site, $workerId, $access, $connection): array {
                $org = $access->lockForManagement($organization, $access->actor($request));
                $current = $org->sites()->lockForUpdate()->findOrFail($site);
                if ($data['confirmation'] !== $current->slug) {
                    throw ValidationException::withMessages(['confirmation' => 'Enter the site slug to confirm permanent deletion.']);
                }
                $environment = $current->developmentEnvironment()->lockForUpdate()->firstOrFail();
                abort_unless($environment->worker_claim_confirmed
                    && ! $environment->worker_deletion_pending && $environment->worker_action_pending === null && $environment->status !== 'unknown'
                    && $environment->worker_connection_id === $workerId
                    && $environment->worker_site_slug === $current->slug && $current->environments()->count() === 1, 409);
                if ($current->organizationDomain?->cloudflareHostname()->exists()
                    || CloudflareRoute::where('site_environment_id', $environment->id)->exists()) {
                    throw ValidationException::withMessages(['site' => 'Ask management to resolve the Cloudflare hostname before deleting this site.']);
                }
                $environment->update([
                    'worker_deletion_pending' => true,
                    'status_revision' => $environment->status_revision + 1,
                ]);

                return [$connection, $environment->id, $current->slug];
            });
        });
        try {
            AerisWorker::forConnection($connection)->deleteSite($slug, $slug);
        } catch (RuntimeException $exception) {
            report($exception);

            return redirect()->route($request->routeIs('user.*') ? 'user.organizations.show' : 'organizations.show', $organization)
                ->withErrors(['worker' => 'Deletion could not be confirmed. Ask management to inspect the worker and DNS; the site reservation was retained.']);
        }
        DB::transaction(function () use ($organization, $site, $environmentId): void {
            $org = Models::organization()::query()->lockForUpdate()->findOrFail($organization);
            $current = $org->sites()->lockForUpdate()->findOrFail($site);
            $environment = $current->developmentEnvironment()->lockForUpdate()->firstOrFail();
            abort_unless($environment->id === $environmentId && $environment->worker_deletion_pending
                && $current->environments()->count() === 1, 409);
            $environment->deleteOrFail();
            $current->deleteOrFail();
        });

        return redirect()->route($request->routeIs('user.*') ? 'user.organizations.show' : 'organizations.show', $organization)
            ->with('status', 'Site and worker data deleted. DNS was not changed.');
    }

    /**
     * Show verified domains and assigned workers to organization administrators.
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
        $workerIds = $organization->workerAssignments()->pluck('worker_connection_id');

        return view('aeris::user.site-create', [
            'organization' => $organization,
            'domains' => $organization->domains()->whereNotNull('verified_at')
                ->whereColumn('verified_hostname', 'hostname')
                ->whereNotIn('id', Site::query()->whereNotNull('organization_domain_id')->select('organization_domain_id'))
                ->orderBy('hostname')->get(),
            'workers' => WorkerConnection::query()->whereIn('id', $workerIds)->orderBy('name')->get(['id', 'name', 'server_label']),
            'automaticDomains' => app(CloudflareApi::class)->automaticDomains(),
        ]);
    }

    /**
     * Reserve a site and request provisioning without retaining its administrator password.
     *
     * @param  Request  $request
     * @param  int  $organization
     * @param  OrganizationAccess  $access
     * @param  DomainDns  $dns
     * @return RedirectResponse|JsonResponse
     */
    public function store(Request $request, int $organization, OrganizationAccess $access, DomainDns $dns): RedirectResponse|JsonResponse
    {
        abort_unless(! $request->routeIs('user.*') || config('aeris.user_site_provisioning_enabled'), 404);
        $access->lockForManagement($organization, $access->actor($request));
        $data = $request->validate([
            'slug' => ['required', 'string', 'regex:/\A[a-z0-9][a-z0-9_-]{0,40}\z/'],
            'title' => ['required', 'string', 'max:160', 'not_regex:/[\r\n]/'],
            'domain_id' => ['nullable', 'integer', 'min:1'],
            'worker_connection_id' => $request->routeIs('user.*') ? ['prohibited'] : ['required', 'integer', 'min:1'],
            'admin_user' => ['required', 'string', 'max:60', 'not_regex:/[\r\n]/'],
            'admin_email' => ['required', 'email:rfc', 'max:254'],
            'password' => ['required', 'string', 'min:12', 'max:256', 'confirmed', 'not_regex:/[\r\n]/'],
        ]);
        foreach (['title' => 160, 'admin_user' => 60, 'admin_email' => 254, 'password' => 256] as $field => $limit) {
            if (strlen($data[$field]) > $limit) {
                throw ValidationException::withMessages([$field => "This field must be at most $limit bytes."]);
            }
        }
        $workerId = $request->routeIs('user.*')
            ? Models::organization()::findOrFail($organization)->workerAssignments()->orderBy('id')->value('worker_connection_id')
            : (int) $data['worker_connection_id'];
        abort_if($workerId === null, 404, 'Ask your portal operator to configure a hosting worker.');
        $workerId = (int) $workerId;
        if (filled($data['domain_id'] ?? null) && app(CloudflareApi::class)->automaticDomains()) {
            throw ValidationException::withMessages(['domain_id' => 'Create the site with its vanity domain, then prepare and confirm a custom domain on the site.']);
        }
        $organizationRecord = Models::organization()::findOrFail($organization);
        abort_unless($organizationRecord->workerAssignments()->where('worker_connection_id', $workerId)->exists(), 404);
        if ($organizationRecord->site_limit !== null && $organizationRecord->sites()->count() >= $organizationRecord->site_limit) {
            throw ValidationException::withMessages(['site' => 'This organization has reached its site limit. Contact your portal operator.']);
        }
        if (Site::where('slug', $data['slug'])->exists()) {
            throw ValidationException::withMessages(['site' => 'The site slug or domain is already in use.']);
        }
        $claim = filled($data['domain_id'] ?? null) ? OrganizationDomain::query()->where('organization_id', $organization)
            ->whereNotNull('verified_at')->whereColumn('verified_hostname', 'hostname')->findOrFail($data['domain_id']) : null;
        if ($claim !== null) {
            try {
                $records = $dns->txtRecords('_aeris-verification.'.$claim->hostname);
            } catch (RuntimeException $exception) {
                report($exception);

                if ($request->expectsJson()) {
                    throw ValidationException::withMessages(['domain_id' => $exception->getMessage()]);
                }

                return back()->withErrors(['domain_id' => $exception->getMessage()])->withInput($request->except('password', 'password_confirmation'));
            }
            if (! in_array('aeris-domain-verification='.$claim->verification_token, $records, true)) {
                throw ValidationException::withMessages(['domain_id' => 'The domain ownership TXT challenge is no longer visible.']);
            }
        }
        try {
            $publicUrl = $claim !== null ? 'https://'.$claim->hostname : app(CloudflareRouting::class)->siteUrl($data['slug'], 'development', $workerId);
            if ($claim === null && $publicUrl !== null) {
                app(CloudflareRouting::class)->ensureWorkerTunnel($workerId);
            }
        } catch (RuntimeException $exception) {
            report($exception);
            throw ValidationException::withMessages(['domain_id' => $exception->getMessage()]);
        }
        try {
            [$connection, $site] = DB::connection()->transaction(function () use ($request, $data, $organization, $workerId, $access, $claim, $publicUrl): array {
                $connection = WorkerConnection::query()->lockForUpdate()->findOrFail($workerId);
                $site = DB::transaction(function () use ($request, $data, $organization, $workerId, $access, $claim, $publicUrl): Site {
                    $org = $access->lockForManagement($organization, $access->actor($request));
                    abort_unless($org->workerAssignments()->where('worker_connection_id', $workerId)->exists(), 404);
                    $domain = $claim === null ? null : $org->domains()->lockForUpdate()->findOrFail($claim->id);
                    if ($domain !== null) {
                        abort_unless($domain->verified_at !== null && $domain->verified_hostname === $domain->hostname && $domain->hostname === $claim->hostname
                            && hash_equals($domain->verification_token, $claim->verification_token), 409);
                    }
                    if ($org->site_limit !== null && $org->sites()->count() >= $org->site_limit) {
                        throw ValidationException::withMessages(['site' => 'This organization has reached its site limit. Contact your portal operator.']);
                    }
                    $site = new Site(['slug' => $data['slug'], 'title' => $data['title']]);
                    $site->organization_domain_id = $domain?->id;
                    $org->sites()->save($site);
                    $environment = $site->environments()->create([
                        'name' => 'development', 'worker_site_slug' => $data['slug'], 'worker_connection_id' => $workerId,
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
            if (! Site::where('slug', $data['slug'])->exists()
                && ($claim === null || ! Site::where('organization_domain_id', $claim->id)->exists())) {
                throw $exception;
            }
            report($exception);
            throw ValidationException::withMessages(['site' => 'The site slug or domain is already in use.']);
        }

        try {
            $worker = AerisWorker::forConnection($connection);
            $payload = [
                'slug' => $data['slug'], 'title' => $data['title'], 'port' => 0, 'auto_port' => true,
                'admin_user' => $data['admin_user'],
                'admin_email' => $data['admin_email'], 'admin_password' => $data['password'],
            ];
            if ($publicUrl !== null) {
                $payload += ['public_url' => $publicUrl, 'managed_ingress' => $claim === null];
            }
            $result = $worker->createSite($payload);
        } catch (RuntimeException $exception) {
            report($exception);
            $site->developmentEnvironment()->where('worker_claim_confirmed', false)->update([
                'status' => 'failed', 'error' => 'The worker request failed or its outcome is unknown. Ask management to inspect the worker.',
            ]);

            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'The worker request failed or its outcome is unknown. The reservation was retained; ask management to inspect it.',
                ], 409);
            }

            return redirect()->route($request->routeIs('user.*') ? 'user.organizations.show' : 'organizations.show', $organization)
                ->withErrors(['worker' => 'The worker request failed or its outcome is unknown. The reservation was retained; ask management to inspect it.']);
        }
        DB::transaction(function () use ($organization, $site, $result): void {
            $locked = Models::organization()::query()->lockForUpdate()->findOrFail($organization);
            $current = $locked->sites()->lockForUpdate()->findOrFail($site->id);
            $environment = $current->developmentEnvironment()->lockForUpdate()->firstOrFail();
            abort_unless(! $environment->worker_claim_confirmed && $environment->worker_site_slug === $result['slug'], 409);
            $environment->update([
                'port' => $result['port'], 'url' => $result['url'], 'status' => $result['status'],
                'error' => $result['error'], 'worker_claim_confirmed' => true,
                'pending_url' => null,
            ]);
        });

        if ($claim === null && $publicUrl !== null) {
            try {
                app(CloudflareRouting::class)->publishSite($site->developmentEnvironment()->firstOrFail());
            } catch (RuntimeException $exception) {
                report($exception);
                $message = 'Site creation was accepted, but vanity routing could not be confirmed. Ask your operator to reconcile its Cloudflare route; do not create the site again.';

                return $request->expectsJson() ? response()->json(['message' => $message], 409) : back()->withErrors(['routing' => $message]);
            }
        }
        $message = $publicUrl === null
            ? 'Site provisioning requested. The site uses a worker-local address; public routing is not configured.'
            : ($claim === null
                ? 'Site provisioning requested. Vanity DNS and tunnel ingress configured; public reachability and TLS were not verified.'
                : 'Site provisioning requested. DNS, TLS and external routing are not configured or verified.');
        $siteUrl = route($request->routeIs('user.*') ? 'user.organizations.sites.show' : 'organizations.sites.show', [$organization, $site->id]);
        if ($request->expectsJson()) {
            $request->session()->flash('status', $message);

            return response()->json(['message' => $message, 'redirect_url' => $siteUrl], 202);
        }

        return redirect()->to($siteUrl)->with('status', $message);
    }
}
