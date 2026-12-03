<?php

namespace MM\Aeris\Http\Controllers;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Jobs\ReconcileSiteEnvironment;
use MM\Aeris\Models\CloudflareRoute;
use MM\Aeris\Models\Site;
use MM\Aeris\Models\SiteEnvironment;
use MM\Aeris\Models\SiteSyncRun;
use MM\Aeris\Services\CloudflareRouting;
use MM\Aeris\Services\DomainDns;
use MM\Aeris\Services\OrganizationAccess;
use MM\Aeris\Services\SiteBackups;
use MM\Aeris\Services\SiteEnvironmentOperations;
use MM\Aeris\Services\SiteEnvironmentSync;
use MM\Aeris\Services\SiteSshKeys;
use MM\Aeris\Support\SiteUrl;
use RuntimeException;

class SiteEnvironmentController extends Controller
{
    /**
     * Reserve a backup of an authorized environment after downtime confirmation.
     *
     * @param  Request  $request  Scoped and confirmed environment request.
     * @param  SiteBackups  $backups  Backup service.
     * @return RedirectResponse Queue result.
     */
    public function backup(Request $request, SiteBackups $backups): RedirectResponse
    {
        abort_unless(! $request->routeIs('user.*') || config('aeris.user_site_provisioning_enabled'), 404);
        $environment = $this->environment($request);
        $request->validate(['downtime' => ['accepted']]);
        try {
            $backups->queue($environment);
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['backup' => $exception->getMessage()]);
        }

        return back()->with('status', 'Backup request recorded. Check its status; the environment will be temporarily unavailable while it is created.');
    }

    /**
     * Keep old overview links pointing at the logical site record.
     *
     * @param  Request  $request  The scoped route.
     * @return RedirectResponse The canonical collection page.
     */
    public function index(Request $request): RedirectResponse
    {
        $site = $this->site($request);

        return redirect($this->pageData($request, $site)['recordUrl']);
    }

    /**
     * Show creation in the context of an authorized logical site.
     *
     * @param  Request  $request  The scoped site request.
     * @param  SiteEnvironmentOperations  $operations  Available environment addresses.
     * @return View The separate environment creation page.
     */
    public function create(Request $request, SiteEnvironmentOperations $operations): View
    {
        $site = $this->site($request);
        abort_unless($site->environments->count() < 3, 409);

        $addressError = null;
        try {
            $addresses = $operations->creationAddresses($site);
        } catch (RuntimeException $exception) {
            report($exception);
            $addressError = $request->routeIs('user.*')
                ? 'Site addresses are unavailable. Please contact your portal administrator.'
                : $exception->getMessage();
            $addresses = ['vanity' => [], 'custom' => collect()];
        }

        return view('aeris::sites.environment-create', $this->pageData($request, $site) + [
            'creationAddresses' => $addresses, 'addressError' => $addressError,
        ]);
    }

    /**
     * Show the form for adding an administrator to one environment.
     *
     * @param  Request  $request  The scoped environment request.
     * @return View The WordPress administrator form.
     */
    public function createWordPressAdministrator(Request $request): View
    {
        abort_unless(! $request->routeIs('user.*') || config('aeris.user_site_provisioning_enabled'), 404);
        $environment = $this->environment($request);

        return view('aeris::sites.environment-administrator', $this->pageData($request, $environment->site) + [
            'environment' => $environment,
            'syncActive' => SiteSyncRun::where('site_id', $environment->site_id)->whereIn('state', ['queued', 'running', 'unknown'])->exists(),
        ]);
    }

    /**
     * Create a new administrator without storing its password in the portal.
     *
     * @param  Request  $request  The scoped administrator details.
     * @param  SiteEnvironmentOperations  $operations  The worker operations service.
     * @return RedirectResponse The confirmed or uncertain creation result.
     */
    public function storeWordPressAdministrator(Request $request, SiteEnvironmentOperations $operations): RedirectResponse
    {
        abort_unless(! $request->routeIs('user.*') || config('aeris.user_site_provisioning_enabled'), 404);
        $environment = $this->environment($request);
        $operations->assertSyncIdle($environment->site);
        $operations->assertIdle($environment);
        abort_unless($environment->status === 'ready', 409, 'Start this environment before adding an administrator.');
        $data = $request->validate([
            'username' => ['required', 'string', 'max:60', 'not_regex:/[\x00\r\n]/'],
            'email' => ['required', 'email:rfc', 'max:254'],
            'password' => ['required', 'string', 'min:12', 'max:256', 'confirmed', 'not_regex:/[\x00\r\n]/'],
        ]);
        if (strlen($data['username']) > 60 || strlen($data['email']) > 254 || strlen($data['password']) > 256) {
            throw ValidationException::withMessages(['username' => 'Administrator details exceed the allowed byte limits.']);
        }
        try {
            $operations->workerFor($environment)->createWordPressAdministrator(
                $environment->worker_site_slug, $data['username'], $data['email'], $data['password'],
            );
        } catch (RuntimeException $exception) {
            report($exception);

            $message = in_array($exception->getCode(), [400, 409], true)
                ? $exception->getMessage()
                : 'We could not confirm whether the administrator was created. Check WordPress before trying again, or contact your portal administrator for help.';

            return back()->withErrors(['wordpress_admin' => $message])->withInput($request->except('password', 'password_confirmation'));
        }

        return redirect($this->pageData($request, $environment->site)['recordUrl'].'#environment-'.$environment->id)
            ->with('status', 'WordPress administrator created for '.ucfirst($environment->name).'. Share the password securely.');
    }

    /**
     * Refresh one environment's title and address from WordPress.
     *
     * @param  Request  $request  The scoped instance request.
     * @param  SiteEnvironmentOperations  $operations  The optimistic worker operations service.
     * @return RedirectResponse The information refresh result.
     */
    public function information(Request $request, SiteEnvironmentOperations $operations): RedirectResponse
    {
        try {
            $operations->updateInformation($this->environment($request));
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['worker' => $exception->getMessage()]);
        }

        return back()->with('status', 'Environment site information updated.');
    }

    /**
     * Copy only the development theme into a fresh environment on the same worker.
     *
     * @param  Request  $request  The environment creation input.
     * @param  SiteEnvironmentOperations  $operations  The worker operations service.
     * @param  CloudflareRouting  $routing  Optional automatic domain routing.
     * @return RedirectResponse The durable provisioning result.
     */
    public function store(Request $request, SiteEnvironmentOperations $operations, CloudflareRouting $routing): RedirectResponse
    {
        $site = $this->site($request);
        $operations->assertSyncIdle($site);
        $data = $request->validate([
            'name' => ['required', 'in:staging,production'],
            'worker_connection_id' => ['prohibited'],
            'public_url' => ['nullable', 'string', 'max:261'],
            'admin_user' => ['required', 'string', 'max:60', 'not_regex:/[\r\n]/'],
            'admin_email' => ['required', 'email:rfc', 'max:254'],
            'password' => ['required', 'string', 'min:12', 'max:256', 'confirmed', 'not_regex:/[\r\n]/'],
        ]);
        if (strlen($data['password']) > 256 || strlen($data['admin_user']) > 60 || strlen($data['admin_email']) > 254) {
            throw ValidationException::withMessages(['password' => 'Administrator details exceed the worker byte limits.']);
        }
        $root = $site->developmentEnvironment;
        abort_unless($root && $root->status === 'ready', 409, 'Start the development environment first.');
        $operations->assertIdle($root);
        if ($site->environments()->where('name', $data['name'])->exists()) {
            throw ValidationException::withMessages(['name' => 'This site already has that environment or an unresolved reservation.']);
        }
        $worker = $operations->workerFor($root);
        $automatic = blank($data['public_url'] ?? null);
        try {
            $addresses = $operations->creationAddresses($site);
            if (! $automatic && ! $addresses['custom']->contains(fn ($domain) => 'https://'.$domain->hostname === $data['public_url'])) {
                throw ValidationException::withMessages(['public_url' => 'Choose one of the available site addresses.']);
            }
            $url = $automatic ? $addresses['vanity'][$data['name']] : $this->address($site, $data['public_url']);
            if ($automatic && $url !== null) {
                $routing->ensureWorkerTunnel($root->worker_connection_id);
            }
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['public_url' => $exception->getMessage()]);
        }
        if ($url !== null && SiteEnvironment::where('url', $url)->exists()) {
            throw ValidationException::withMessages(['public_url' => 'This address is already assigned to an environment.']);
        }
        try {
            $environment = DB::transaction(function () use ($site, $root, $data, $operations, $url): SiteEnvironment {
                $current = Site::lockForUpdate()->findOrFail($site->id);
                $currentRoot = $current->developmentEnvironment()->lockForUpdate()->firstOrFail();
                $operations->assertSnapshot($currentRoot, $root);
                abort_unless($currentRoot->worker_connection_id === $root->worker_connection_id
                    && $currentRoot->worker_site_slug === $root->worker_site_slug
                    && $currentRoot->worker_claim_confirmed && $currentRoot->status === 'ready', 409);
                $current->forceFill([
                    'sync_templates' => $current->sync_templates ?? SiteEnvironmentOperations::defaultTemplates(),
                    'sync_applied_at' => null,
                ])->saveOrFail();

                $environment = $current->environments()->create([
                    'name' => $data['name'], 'worker_connection_id' => $root->worker_connection_id,
                    'worker_site_slug' => substr($site->slug, 0, 25).'-'.($data['name'] === 'staging' ? 'stage' : 'prod').'-'.Str::lower(Str::random(6)),
                    'worker_claim_confirmed' => false, 'status' => 'provisioning', 'pending_url' => $url,
                ]);
                if ($url !== null) {
                    $operations->reserveAddress($environment, $url);
                }

                return $environment;
            });
        } catch (UniqueConstraintViolationException $exception) {
            report($exception);
            throw ValidationException::withMessages(['name' => 'This site already has that environment or an unresolved reservation.']);
        }
        try {
            $payload = [
                'slug' => $environment->worker_site_slug, 'theme_slug' => $site->slug,
                'environment' => $data['name'], 'source_site_slug' => $root->worker_site_slug,
                'theme_source' => 'site', 'title' => $site->title,
                'auto_port' => true, 'port' => 0, 'admin_user' => $data['admin_user'],
                'admin_email' => $data['admin_email'], 'admin_password' => $data['password'],
                'managed_ingress' => $automatic && $url !== null,
            ];
            if ($url !== null) {
                $payload['public_url'] = $url;
            }
            $result = $worker->createSite($payload);
            $environment->update([
                'worker_claim_confirmed' => true, 'port' => $result['port'], 'url' => $result['url'],
                'status' => $result['status'], 'title' => $result['title'], 'error' => $result['error'], 'pending_url' => null,
            ]);
        } catch (RuntimeException $exception) {
            report($exception);
            $environment->update(['status' => 'failed', 'error' => 'The worker outcome is unconfirmed. An operator must inspect it before releasing this reservation.']);

            return redirect($this->pageData($request, $site)['recordUrl'])->withErrors(['worker' => 'Environment creation could not be confirmed. Its reservation was retained; do not retry before inspecting the worker.']);
        }
        ReconcileSiteEnvironment::dispatch($site->id, $environment->id)->afterCommit();
        if ($automatic && $url !== null) {
            try {
                $routing->publishSite($environment->fresh());
            } catch (RuntimeException $exception) {
                report($exception);

                return redirect($this->pageData($request, $site)['recordUrl'])->withErrors(['routing' => 'Environment creation was accepted, but vanity routing could not be confirmed. Inspect and reconcile its Cloudflare route.']);
            }
        }

        return redirect($this->pageData($request, $site)['recordUrl'])->with('status', 'Environment provisioning started on the site worker. Only the theme is copied; database, plugins and uploads are fresh. Managed configuration is applied after provisioning.');
    }

    /**
     * Refresh a scoped environment without changing its identity or address.
     *
     * @param  Request  $request  The scoped request.
     * @param  SiteEnvironmentOperations  $operations  The worker operations service.
     * @return RedirectResponse The status result.
     */
    public function refresh(Request $request, SiteEnvironmentOperations $operations): RedirectResponse
    {
        $environment = $this->environment($request);
        try {
            $operations->refresh($environment);
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['worker' => $exception->getMessage()]);
        }

        return back()->with('status', 'Environment status refreshed.');
    }

    /**
     * Run a lifecycle operation with a durable reservation for uncertain results.
     *
     * @param  Request  $request  The requested action.
     * @param  SiteEnvironmentOperations  $operations  The worker operations service.
     * @return RedirectResponse The operation result.
     */
    public function lifecycle(Request $request, SiteEnvironmentOperations $operations): RedirectResponse
    {
        $environment = $this->environment($request);
        $operations->assertSyncIdle($environment->site);
        $data = $request->validate(['action' => ['required', 'in:start,stop,remove']]);
        $operations->assertIdle($environment);
        $allowed = match ($data['action']) {
            'start' => ['stopped', 'removed'],
            'stop' => ['ready', 'failed', 'stopped'],
            'remove' => ['ready', 'failed', 'stopped', 'removed'],
        };
        abort_unless(in_array($environment->status, $allowed, true), 409);
        $worker = $operations->workerFor($environment);
        $revision = DB::transaction(function () use ($environment, $operations, $data): int {
            $current = SiteEnvironment::lockForUpdate()->findOrFail($environment->id);
            $operations->assertSnapshot($current, $environment);
            $current->update(['worker_action_pending' => $data['action'], 'status_revision' => $current->status_revision + 1]);

            return $current->status_revision;
        });
        try {
            $result = $worker->operateSite($environment->worker_site_slug, $data['action']);
            $expected = $environment->status === 'failed' && $data['action'] !== 'start'
                ? 'failed' : ['start' => 'ready', 'stop' => 'stopped', 'remove' => 'removed'][$data['action']];
            if ($result['port'] !== $environment->port || $result['url'] !== $environment->url || $result['status'] !== $expected) {
                throw new RuntimeException('The worker returned an unexpected environment state.');
            }
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['worker' => 'The operation could not be confirmed. Its reservation was retained; inspect the worker before retrying.']);
        }
        DB::transaction(function () use ($environment, $revision, $data, $result): void {
            $current = SiteEnvironment::lockForUpdate()->findOrFail($environment->id);
            abort_unless($current->status_revision === $revision && $current->worker_action_pending === $data['action']
                && $current->worker_site_slug === $environment->worker_site_slug
                && $current->worker_connection_id === $environment->worker_connection_id, 409);
            $current->update([
                'worker_action_pending' => null, 'status' => $result['status'], 'error' => $result['error'],
                'status_revision' => $revision + 1,
            ]);
        });

        return back()->with('status', 'Worker lifecycle operation confirmed. Public routing was not changed.');
    }

    /**
     * Delete a child environment only after managed DNS is resolved.
     *
     * @param  Request  $request  The site or worker identifier confirmation.
     * @param  SiteEnvironmentOperations  $operations  The worker operations service.
     * @return RedirectResponse The confirmed or uncertain deletion result.
     */
    public function destroy(Request $request, SiteEnvironmentOperations $operations): RedirectResponse
    {
        $environment = $this->environment($request);
        $operations->assertSyncIdle($environment->site);
        abort_if($environment->name === 'development', 409, 'Use the logical site deletion action after removing its child environments.');
        $operations->assertIdle($environment);
        abort_unless(in_array($environment->status, ['ready', 'failed', 'stopped', 'removed', 'purge_failed'], true), 409);
        $data = $request->validate(['confirmation' => ['required', 'string']]);
        $confirmations = [$environment->worker_site_slug];
        if ($request->routeIs('user.*')) {
            $confirmations[] = $environment->site->slug;
        }
        if (! in_array($data['confirmation'], $confirmations, true)) {
            throw ValidationException::withMessages(['confirmation' => 'Enter the requested name to confirm deletion.']);
        }
        if (CloudflareRoute::where('site_environment_id', $environment->id)->exists()) {
            throw ValidationException::withMessages(['confirmation' => $request->routeIs('user.*')
                ? 'Ask your portal administrator to remove managed routing before deleting this environment.'
                : 'Remove managed Cloudflare routes before deleting this environment.']);
        }
        $worker = $operations->workerFor($environment);
        DB::transaction(function () use ($environment, $operations): void {
            $current = SiteEnvironment::lockForUpdate()->findOrFail($environment->id);
            $operations->assertSnapshot($current, $environment);
            $current->update(['worker_deletion_pending' => true, 'status_revision' => $current->status_revision + 1]);
        });
        try {
            $worker->deleteSite($environment->worker_site_slug, $environment->worker_site_slug);
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['worker' => $request->routeIs('user.*')
                ? 'Environment deletion was not confirmed. Contact your portal administrator before retrying.'
                : 'Environment deletion was not confirmed. Its reservation and address claims were retained; inspect the worker before releasing them.']);
        }
        DB::transaction(function () use ($environment): void {
            $current = SiteEnvironment::lockForUpdate()->findOrFail($environment->id);
            abort_unless($current->worker_deletion_pending && $current->worker_site_slug === $environment->worker_site_slug
                && $current->worker_connection_id === $environment->worker_connection_id, 409);
            $current->deleteOrFail();
        });
        try {
            $operations->apply($environment->site);
        } catch (RuntimeException $exception) {
            report($exception);

            return redirect($this->pageData($request, $environment->site)['recordUrl'])->withErrors(['sync_templates' => $request->routeIs('user.*')
                ? 'The environment was deleted, but some settings could not be updated. Please get help before trying another operation.'
                : 'The environment was deleted. Reapply managed configuration after the remaining environments are running.']);
        }

        return redirect($this->pageData($request, $environment->site)['recordUrl'])->with('status', 'Environment deleted.');
    }

    /**
     * Recover an inspected operation without repeating a worker mutation.
     *
     * @param  Request  $request  The operator's inspection and identity confirmation.
     * @param  SiteEnvironmentOperations  $operations  The worker operations service.
     * @return RedirectResponse The reconciled state or retained reservation.
     */
    public function recover(Request $request, SiteEnvironmentOperations $operations): RedirectResponse
    {
        abort_if($request->routeIs('user.*'), 403);
        $environment = $this->environment($request);
        $data = $request->validate(['confirmation' => ['required', 'string'], 'inspected' => ['accepted']]);
        abort_if(str_starts_with($environment->worker_action_pending ?? '', 'recovery:'), 409, 'Use the site recovery controls; this operation covers the whole site.');
        abort_unless($data['confirmation'] === $environment->worker_site_slug, 422);
        abort_unless(! $environment->worker_claim_confirmed || $environment->worker_action_pending || $environment->worker_deletion_pending, 409);
        $root = $environment->site->developmentEnvironment;
        abort_unless($root && $root->worker_connection_id === $environment->worker_connection_id, 409);
        try {
            $worker = $operations->workerFor($root);
            $result = collect($worker->sites())->firstWhere('slug', $environment->worker_site_slug);
            $remove = $result === null;
            if ($remove) {
                if (($environment->name === 'development' && (! $environment->worker_deletion_pending || $environment->site->environments()->count() !== 1))
                    || CloudflareRoute::where('site_environment_id', $environment->id)->exists()
                    || ($environment->name === 'development' && $environment->site->organizationDomain?->cloudflareHostname()->exists())) {
                    throw new RuntimeException('Only a missing child or the last environment of an inspected pending site deletion can be released. Remove managed routing first.');
                }
            } elseif (! $environment->worker_claim_confirmed || $result['port'] !== $environment->port
                || $result['url'] !== $environment->url
                || ! in_array($result['status'], ['ready', 'stopped', 'removed', 'failed', 'purge_failed'], true)) {
                throw new RuntimeException('Worker ownership, address, port or stable state is not confirmed. Resolve worker data/routing first. Use address reconciliation for an already-completed cutover.');
            }
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['recovery' => $exception->getMessage()]);
        }
        DB::transaction(function () use ($environment, $result, $remove): void {
            $current = SiteEnvironment::lockForUpdate()->findOrFail($environment->id);
            abort_unless($current->status_revision === $environment->status_revision
                && $current->worker_claim_confirmed === $environment->worker_claim_confirmed
                && $current->worker_action_pending === $environment->worker_action_pending
                && $current->worker_deletion_pending === $environment->worker_deletion_pending
                && $current->worker_connection_id === $environment->worker_connection_id
                && $current->worker_site_slug === $environment->worker_site_slug
                && $current->url === $environment->url && $current->pending_url === $environment->pending_url, 409);
            if ($remove) {
                $current->deleteOrFail();
                if ($environment->name === 'development') {
                    $environment->site->deleteOrFail();

                    return;
                }
            } else {
                $current->update(['worker_action_pending' => null, 'worker_deletion_pending' => false,
                    'pending_url' => null, 'status' => $result['status'], 'error' => $result['error'],
                    'status_revision' => $current->status_revision + 1]);
            }
            $environment->site->forceFill(['sync_applied_at' => null,
                'sync_error' => 'An inspected worker operation was reconciled. Reapply managed configuration before synchronizing.'])->saveOrFail();
        });

        $response = $remove && $environment->name === 'development'
            ? redirect()->route($request->route('organization') !== null ? 'organizations.show' : 'sites.local',
                $request->route('organization') !== null ? ['organization' => $request->route('organization')] : [])
            : back();

        return $response->with('status', $remove
            ? 'The worker confirmed absence. The inspected reservation was released; reapply managed configuration for any remaining environments.'
            : 'The inspected operation was cleared using verified worker metadata. No worker mutation was repeated; reapply managed configuration.');
    }

    /**
     * Reconcile only the public route belonging to this authorized environment.
     *
     * @param  Request  $request  The scoped route.
     * @param  CloudflareRouting  $routing  The owned-resource manager.
     * @return RedirectResponse The routing result.
     */
    public function reconcileRoute(Request $request, CloudflareRouting $routing): RedirectResponse
    {
        abort_if($request->routeIs('user.*'), 403);
        $environment = $this->environment($request);
        abort_if(str_starts_with($environment->worker_action_pending ?? '', 'recovery:'), 409, 'Wait for the site restore or move to finish.');
        $route = CloudflareRoute::where('site_environment_id', $environment->id)->where('kind', 'site')->firstOrFail();
        try {
            $routing->reconcile($route);
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['routing' => $exception->getMessage()]);
        }

        return back()->with('status', 'Site routing repaired. Public reachability was not checked.');
    }

    /**
     * Remove an environment's old vanity route without changing WordPress or external DNS.
     *
     * @param  Request  $request  The hostname confirmation.
     * @param  CloudflareRouting  $routing  The owned-resource manager.
     * @return RedirectResponse The removal result.
     */
    public function removeRoute(Request $request, CloudflareRouting $routing): RedirectResponse
    {
        abort_if($request->routeIs('user.*'), 403);
        $environment = $this->environment($request);
        $data = $request->validate(['confirmation' => ['required', 'string']]);
        $route = CloudflareRoute::where('site_environment_id', $environment->id)->where('kind', 'site')->firstOrFail();
        try {
            $routing->remove($route, $data['confirmation']);
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['routing' => $exception->getMessage()]);
        }

        return back()->with('status', 'Owned vanity DNS and ingress removed. WordPress address was not changed.');
    }

    /**
     * Rotate a portal identity without enabling a disabled SSH endpoint.
     *
     * @param  Request  $request  The scoped rotation request.
     * @param  SiteSshKeys  $keys  The encrypted identity manager.
     * @return RedirectResponse The rotation result.
     */
    public function rotateSsh(Request $request, SiteSshKeys $keys): RedirectResponse
    {
        abort_if($request->routeIs('user.*'), 403);
        abort_unless(in_array($request->user('management')?->role, [PortalRole::SuperAdmin, PortalRole::OrganizationManager], true), 403);
        $environment = $this->environment($request);
        try {
            $keys->ensure($environment, false, true);
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['ssh' => $exception->getMessage()]);
        }

        return back()->with('status', 'Portal SSH key rotated. SSH enable/disable state was preserved.');
    }

    /**
     * Queue a scoped sync only after explicit production confirmation.
     *
     * @param  Request  $request  The source, destination and acknowledgements.
     * @param  SiteEnvironmentSync  $sync  The asynchronous synchronization service.
     * @return RedirectResponse The durable operation acknowledgement.
     */
    public function syncRun(Request $request, SiteEnvironmentSync $sync): RedirectResponse
    {
        $site = $this->site($request);
        $data = $request->validate([
            'source' => ['required', 'in:development,staging,production'],
            'destination' => ['required', 'in:development,staging,production', 'different:source'],
            'production_confirmation' => ['nullable', 'string'],
        ]);
        if ($data['destination'] === 'production' && ($data['production_confirmation'] ?? null) !== 'production') {
            throw ValidationException::withMessages(['production_confirmation' => 'Type production to approve writing to production.']);
        }
        try {
            $sync->queue($site, $data['source'], $data['destination']);
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['sync' => $exception->getMessage()]);
        }

        return back()->with('status', 'Environment sync queued. Its result and SSH restoration status appear below the policy.');
    }

    /**
     * Inspect an existing operation or retry only restoration of temporary SSH.
     *
     * @param  Request  $request  The scoped operation and optional restoration approval.
     * @param  SiteEnvironmentSync  $sync  The native operation gateway.
     * @return RedirectResponse The confirmed result or retained uncertainty.
     */
    public function reconcileSync(Request $request, SiteEnvironmentSync $sync): RedirectResponse
    {
        $site = $this->site($request);
        $run = SiteSyncRun::where('site_id', $site->id)->findOrFail($request->route('run'));
        $request->validate(['restore_ssh' => ['sometimes', 'accepted']]);
        try {
            $sync->reconcile($run, $request->boolean('restore_ssh'), true);
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['sync' => $exception->getMessage()]);
        }

        return back()->with('status', 'Worker operation reconciled without repeating synchronization.');
    }

    /**
     * Save validated pair policies and reconcile private worker configuration.
     *
     * @param  Request  $request  The pair policy JSON.
     * @param  SiteEnvironmentOperations  $operations  The worker operations service.
     * @return RedirectResponse The configuration result.
     */
    public function sync(Request $request, SiteEnvironmentOperations $operations): RedirectResponse
    {
        $site = $this->site($request);

        try {
            return Cache::lock('site-automation:'.$site->id, 240)->block(5, function () use ($request, $operations, $site): RedirectResponse {
                if (SiteSyncRun::where('site_id', $site->id)->whereIn('state', ['queued', 'running', 'unknown'])->exists()) {
                    throw ValidationException::withMessages(['sync_templates' => 'Resolve the active sync before changing its policy.']);
                }
                $data = $request->validate(['sync_templates' => ['required', 'string', 'json', 'max:32768']]);
                $templates = json_decode($data['sync_templates'], true, flags: JSON_THROW_ON_ERROR);
                if (! is_array($templates) || $templates === [] || array_is_list($templates)) {
                    throw ValidationException::withMessages(['sync_templates' => 'Enter an object of named synchronization policies.']);
                }
                foreach ($templates as $pair => $policy) {
                    $ends = explode('_to_', $pair);
                    if (! preg_match('/\A(?:default|(?:development|staging|production)_to_(?:development|staging|production))\z/', $pair)
                        || (count($ends) === 2 && $ends[0] === $ends[1])
                        || ! is_array($policy) || array_diff(array_keys($policy), ['theme', 'files', 'tables', 'options', 'plugins', 'uploads'])) {
                        throw ValidationException::withMessages(['sync_templates' => 'Use valid environment pairs and theme, files, tables, options, plugins or uploads rules.']);
                    }
                    foreach ($policy as $key => $rule) {
                        if (in_array($key, ['theme', 'files', 'plugins', 'uploads'], true)) {
                            if (is_bool($rule)) {
                                continue;
                            }
                            if (! is_array($rule) || array_diff(array_keys($rule), ['include', 'exclude'])) {
                                throw ValidationException::withMessages(['sync_templates' => 'File rules must be booleans or include/exclude lists.']);
                            }
                            foreach ($rule as $patterns) {
                                if (! is_array($patterns) || ! array_is_list($patterns)
                                    || array_filter($patterns, fn ($pattern) => ! is_string($pattern) || $pattern === '' || strlen($pattern) > 512
                                        || str_starts_with($pattern, '/') || str_contains($pattern, '..') || preg_match('/[\x00-\x1f\x7f]/', $pattern))) {
                                    throw ValidationException::withMessages(['sync_templates' => 'Use safe relative file patterns without parent traversal.']);
                                }
                            }
                        } elseif ($key === 'tables') {
                            if (! is_array($rule)) {
                                throw ValidationException::withMessages(['sync_templates' => 'Tables must map unprefixed table names to booleans.']);
                            }
                            foreach ($rule as $table => $selected) {
                                if (! preg_match('/\A[a-zA-Z0-9_]+\z/', (string) $table) || ! is_bool($selected)) {
                                    throw ValidationException::withMessages(['sync_templates' => 'Use unprefixed table names and boolean selections.']);
                                }
                            }
                        } elseif (! is_array($rule) || ! array_is_list($rule)
                            || array_filter($rule, fn ($option) => ! is_string($option) || ! preg_match('/\A[a-zA-Z0-9_-]+\z/', $option))) {
                            throw ValidationException::withMessages(['sync_templates' => 'Options must be a list of option names.']);
                        }
                    }
                }
                $site->forceFill(['sync_templates' => $templates, 'sync_applied_at' => null])->saveOrFail();
                try {
                    $result = $operations->apply($site);
                } catch (RuntimeException $exception) {
                    report($exception);

                    return back()->withInput($request->only('sync_templates'))
                        ->with('sync_policy_error', $exception->getMessage())
                        ->withErrors(['sync_templates' => $exception->getMessage()]);
                }

                return back()->with('status', $result['pending'] === []
                    ? 'Managed configuration applied. No site data was synchronized.'
                    : 'Managed configuration is waiting for: '.implode(', ', $result['pending']).'. Refresh worker status and apply again after provisioning.');
            });
        } catch (LockTimeoutException $exception) {
            report($exception);

            return back()->withInput($request->only('sync_templates'))
                ->with('sync_policy_error', 'Another site automation operation is running. Please retry.')
                ->withErrors(['sync_templates' => 'Another site automation operation is running. Please retry.']);
        }
    }

    /**
     * Change a confirmed address after domain verification and explicit ingress acknowledgement.
     *
     * @param  Request  $request  The new origin and confirmation.
     * @param  SiteEnvironmentOperations  $operations  The worker operations service.
     * @return RedirectResponse The confirmed or uncertain cutover result.
     */
    public function changeAddress(Request $request, SiteEnvironmentOperations $operations): RedirectResponse
    {
        $environment = $this->environment($request);
        $operations->assertSyncIdle($environment->site);
        $data = $request->validate([
            'expected_url' => ['required', 'string'],
            'public_url' => ['required', 'string', 'max:261'],
            'confirmation' => ['required', 'string'],
            'routing_ready' => ['accepted'],
        ]);
        if (! $operations->canChangeAddress($environment->site)) {
            throw ValidationException::withMessages(['public_url' => 'Enable automatic Cloudflare routing and verify an organization domain before changing this address.']);
        }
        $options = $operations->managedAddressOptions($environment);
        if (! isset($options[$data['public_url']])) {
            throw ValidationException::withMessages(['public_url' => 'Choose a configured address for this environment.']);
        }
        try {
            $url = $this->address($environment->site, $data['public_url'], $environment->id, ($options[$data['public_url']] ?? null) === 'vanity');
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['public_url' => $exception->getMessage()]);
        }
        if ($data['confirmation'] !== parse_url($url, PHP_URL_HOST)) {
            throw ValidationException::withMessages(['confirmation' => 'Type the new hostname to confirm the cutover.']);
        }
        abort_unless($environment->status === 'ready' && $environment->url === $data['expected_url'], 409);
        $operations->assertIdle($environment);
        $worker = $operations->workerFor($environment);
        $revision = DB::transaction(function () use ($environment, $operations, $url): int {
            $current = SiteEnvironment::lockForUpdate()->findOrFail($environment->id);
            $operations->assertSnapshot($current, $environment);
            if (! $operations->canChangeAddress($current->site) || ! isset($operations->managedAddressOptions($current)[$url])) {
                throw ValidationException::withMessages(['public_url' => 'This address is no longer configured for this environment.']);
            }
            $operations->reserveAddress($current, $url);
            $current->update([
                'worker_action_pending' => 'address', 'pending_url' => $url,
                'status_revision' => $current->status_revision + 1,
            ]);

            return $current->status_revision;
        });
        try {
            $result = $worker->changeAddress($environment->worker_site_slug, $environment->url, $url);
            if ($result['port'] !== $environment->port) {
                throw new RuntimeException('The worker returned a different port after the address change.');
            }
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['address' => 'The address change could not be confirmed and may be partial. The worker keeps a private SQL backup. Inspect WordPress before clearing this operation or retrying.']);
        }
        DB::transaction(function () use ($environment, $url, $revision): void {
            $current = SiteEnvironment::lockForUpdate()->findOrFail($environment->id);
            abort_unless($current->status_revision === $revision && $current->worker_action_pending === 'address'
                && $current->pending_url === $url && $current->url === $environment->url
                && $current->worker_connection_id === $environment->worker_connection_id
                && $current->worker_site_slug === $environment->worker_site_slug, 409);
            $current->update([
                'url' => $url, 'pending_url' => null, 'worker_action_pending' => null,
                'status_revision' => $revision + 1,
            ]);
        });
        if ($environment->site->sync_templates !== null) {
            try {
                $operations->apply($environment->site);
            } catch (RuntimeException $exception) {
                report($exception);

                return back()->withErrors(['sync_templates' => 'The address was updated, but managed synchronization configuration needs reconciliation.']);
            }
        }

        return back()->with('status', 'WordPress address and stored content references updated. The vanity route was retained; prepared custom domains depend on it. DNS, TLS and caches outside the worker were not changed.');
    }

    /**
     * Confirm a completed cutover after a lost response without repeating SQL changes.
     *
     * @param  Request  $request  The scoped reconciliation request.
     * @param  SiteEnvironmentOperations  $operations  The worker operations service.
     * @return RedirectResponse The verified result or retained pending operation.
     */
    public function reconcileAddress(Request $request, SiteEnvironmentOperations $operations): RedirectResponse
    {
        $environment = $this->environment($request);
        abort_unless($environment->worker_action_pending === 'address' && $environment->pending_url !== null, 409);
        try {
            $result = $operations->workerFor($environment)->getSite($environment->worker_site_slug);
            if ($result['status'] !== 'ready' || $result['port'] !== $environment->port || $result['url'] !== $environment->pending_url) {
                throw new RuntimeException('The worker has not confirmed the new address. Inspect WordPress and the retained SQL backup; this operation was not cleared.');
            }
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['address' => $exception->getMessage()]);
        }
        DB::transaction(function () use ($environment, $result): void {
            $current = SiteEnvironment::lockForUpdate()->findOrFail($environment->id);
            abort_unless($current->status_revision === $environment->status_revision
                && $current->worker_action_pending === 'address' && $current->pending_url === $result['url']
                && $current->worker_connection_id === $environment->worker_connection_id
                && $current->worker_site_slug === $environment->worker_site_slug, 409);
            $current->update([
                'url' => $result['url'], 'pending_url' => null, 'worker_action_pending' => null,
                'status' => 'ready', 'status_revision' => $current->status_revision + 1,
            ]);
        });
        if ($environment->site->sync_templates !== null) {
            try {
                $operations->apply($environment->site);
            } catch (RuntimeException $exception) {
                report($exception);

                return back()->withErrors(['sync_templates' => 'The address change was confirmed; reapply managed configuration to refresh its URLs.']);
            }
        }

        return back()->with('status', 'The worker confirmed the new address. The pending cutover was cleared without repeating database changes.');
    }

    /**
     * Authorize the correct realm and constrain the site to its route organization.
     *
     * @param  Request  $request  The scoped route.
     * @return Site The authorized logical site.
     */
    private function site(Request $request): Site
    {
        $organization = $request->route('organization');
        if ($organization !== null) {
            $access = app(OrganizationAccess::class);
            $organization = $access->lockForManagement((int) $organization, $access->actor($request));

            return $organization->sites()->with('environments', 'developmentEnvironment')->findOrFail($request->route('site'));
        }
        $site = Site::with('environments', 'developmentEnvironment')->findOrFail($request->route('site'));
        abort_unless($site->organization_id === null, 404);

        return $site;
    }

    /**
     * Resolve an environment only through its authorized logical site.
     *
     * @param  Request  $request  The scoped route.
     * @return SiteEnvironment The authorized environment.
     */
    private function environment(Request $request): SiteEnvironment
    {
        return $this->site($request)->environments()->findOrFail($request->route('environment'));
    }

    /**
     * Validate an HTTPS origin and recheck organization ownership through DNS.
     *
     * @param  Site  $site  The authorized logical site.
     * @param  string  $url  The proposed canonical origin.
     * @param  int|null  $environmentId  The current environment when changing its address.
     * @param  bool  $managedVanity  Whether the address is an owned vanity route.
     * @return string The validated origin without credentials or URL paths.
     */
    private function address(Site $site, string $url, ?int $environmentId = null, bool $managedVanity = false): string
    {
        if (! str_starts_with($url, 'https://') || ! SiteUrl::valid($url, 0)) {
            throw ValidationException::withMessages(['public_url' => 'Enter an HTTPS origin without a port, path, credentials or trailing slash.']);
        }
        if (SiteEnvironment::where('url', $url)->when($environmentId !== null, fn ($query) => $query->whereKeyNot($environmentId))->exists()
            || SiteEnvironment::where('pending_url', $url)->when($environmentId !== null, fn ($query) => $query->whereKeyNot($environmentId))->exists()) {
            throw ValidationException::withMessages(['public_url' => 'Another environment already uses or is switching to this address.']);
        }
        if ($site->organization_id !== null && ! $managedVanity) {
            $host = parse_url($url, PHP_URL_HOST);
            $domain = $site->organization->domains()->whereNotNull('verified_at')->whereColumn('verified_hostname', 'hostname')->get()
                ->first(fn ($claim) => $host === $claim->hostname || str_ends_with($host, '.'.$claim->hostname));
            if ($domain === null) {
                throw ValidationException::withMessages(['public_url' => 'Verify this domain, or its parent domain, in the organization first.']);
            }
            $records = app(DomainDns::class)->txtRecords('_aeris-verification.'.$domain->hostname);
            if (! in_array('aeris-domain-verification='.$domain->verification_token, $records, true)) {
                throw ValidationException::withMessages(['public_url' => 'The verified domain TXT ownership challenge must still be visible.']);
            }
        }

        return $url;
    }

    /**
     * Resolve shared form route names without crossing authentication realms.
     *
     * @param  Request  $request  The current route.
     * @return string The environment route prefix.
     */
    private function prefix(Request $request): string
    {
        return $request->routeIs('user.*') ? 'user.organizations.sites.environments' : ($request->route('organization') !== null ? 'organizations.sites.environments' : 'sites.environments');
    }

    /**
     * Build scoped form parameters in route order.
     *
     * @param  Request  $request  The scoped route.
     * @param  Site  $site  The authorized site.
     * @return array<string, int> The site and optional organization identifiers.
     */
    private function parameters(Request $request, Site $site): array
    {
        return $request->route('organization') !== null
            ? ['organization' => (int) $request->route('organization'), 'site' => $site->id]
            : ['site' => $site->id];
    }

    /**
     * Build scoped links for contextual pages.
     *
     * @param  Request  $request  The scoped request.
     * @param  Site  $site  The authorized collection.
     * @return array<string, mixed> The page and breadcrumb context.
     */
    private function pageData(Request $request, Site $site): array
    {
        $prefix = $this->prefix($request);
        $parameters = $this->parameters($request, $site);

        return ['site' => $site->load('environments.workerConnection', 'developmentEnvironment'),
            'routePrefix' => $prefix, 'routeParameters' => $parameters,
            'recordUrl' => route(str_replace('.environments', '', $prefix).'.show', $parameters)];
    }
}
