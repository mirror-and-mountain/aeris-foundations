<?php

namespace MM\Aeris\Http\Controllers;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Jobs\ReconcileSiteEnvironment;
use MM\Aeris\Models\CloudflareRoute;
use MM\Aeris\Models\OrganizationDomain;
use MM\Aeris\Models\Site;
use MM\Aeris\Models\SiteEnvironment;
use MM\Aeris\Models\SiteSyncRun;
use MM\Aeris\Models\WorkerConnection;
use MM\Aeris\Services\CloudflareHostnameManager;
use MM\Aeris\Services\CloudflareRouting;
use MM\Aeris\Services\DomainDns;
use MM\Aeris\Services\EnvironmentDeletionCleanup;
use MM\Aeris\Services\OrganizationAccess;
use MM\Aeris\Services\SiteBackups;
use MM\Aeris\Services\SiteEnvironmentOperations;
use MM\Aeris\Services\SiteEnvironmentSync;
use MM\Aeris\Services\SiteSshKeys;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\SiteUrl;
use RuntimeException;

class SiteEnvironmentController extends Controller
{
    /**
     * Show straightforward browser and desktop editing choices for development.
     *
     * @param  Request  $request  Authorized development environment.
     * @return View The theme workspace page.
     */
    public function editTheme(Request $request): View
    {
        $environment = $this->themeEnvironment($request, false);
        $status = null;
        $editorError = null;
        try {
            $status = app(SiteEnvironmentOperations::class)->workerFor($environment)->themeEditor($environment->worker_site_slug);
        } catch (RuntimeException $exception) {
            report($exception);
            $editorError = $request->routeIs('user.*')
                ? Copy::text('messages.runtime.theme-unavailable')
                : $exception->getMessage();
        }

        return view('aeris::sites.theme-editor', $this->pageData($request, $environment->site) + [
            'environment' => $environment, 'editor' => $status, 'editorError' => $editorError,
            'connectionAlias' => $this->themeConnectionAlias($environment),
        ]);
    }

    /**
     * Observe preparation without exposing credentials or creating a session.
     *
     * @param  Request  $request  Authorized development environment.
     * @return JsonResponse Public preparation progress.
     */
    public function themeEditorStatus(Request $request): JsonResponse
    {
        $environment = $this->themeEnvironment($request, false);
        try {
            $status = app(SiteEnvironmentOperations::class)->workerFor($environment)->themeEditor($environment->worker_site_slug);

            return response()->json([
                'state' => $status['state'],
                'error' => $status['error'] === null ? null : Copy::text('messages.site-environment-controller.theme-editing-could-not-be-prepared-close-5b62d32'),
                ...array_intersect_key($status, array_flip(['idle_timeout_seconds', 'idle_warning_seconds', 'idle_expires_at'])),
            ])
                ->header('Cache-Control', 'no-store');
        } catch (RuntimeException $exception) {
            report($exception);

            return response()->json(['message' => Copy::text('messages.site-environment-controller.theme-editing-could-not-be-checked-return-0d3820e')], 502);
        }
    }

    /**
     * Prepare the workspace and exchange a one-use ticket in a separate browser tab.
     *
     * @param  Request  $request  Authorized browser launch.
     * @return Response|RedirectResponse Preparation, private handoff or visible failure.
     */
    public function openThemeBrowser(Request $request): Response|RedirectResponse
    {
        $environment = $this->themeEnvironment($request);
        $data = $this->pageData($request, $environment->site) + ['environment' => $environment];
        try {
            $worker = app(SiteEnvironmentOperations::class)->workerFor($environment);
            $status = $worker->themeEditor($environment->worker_site_slug);
            if (! $status['browser_available']) {
                throw new RuntimeException(Copy::text('messages.site-environment-controller.browser-editing-is-not-configured-on-this-14f4d4c'));
            }
            if (in_array($status['state'], ['stopped', 'ready'], true)) {
                $status = $worker->themeEditor($environment->worker_site_slug, 'start');
            }
            if ($status['state'] === 'failed') {
                throw new RuntimeException(Copy::text('messages.site-environment-controller.theme-editing-could-not-be-prepared-close-c85e60b'));
            }

            return response()->view('aeris::sites.theme-editor-opening', $data + [
                'handoff' => $status['state'] === 'starting' ? null : $worker->themeEditorBrowser($environment->worker_site_slug),
            ])->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer')
                ->header('Content-Security-Policy', "frame-ancestors 'none'");
        } catch (RuntimeException $exception) {
            report($exception);

            return redirect(route($this->prefix($request).'.theme.edit', $this->parameters($request, $environment->site) + ['environment' => $environment->id]))
                ->withErrors(['theme_editor' => $request->routeIs('user.*') ? Copy::text('messages.site-environment-controller.we-could-not-open-your-theme-please-ff07703') : $exception->getMessage()]);
        }
    }

    /**
     * Enroll a computer's public key without collecting its private identity.
     *
     * @param  Request  $request  One pasted or uploaded SSH public key.
     * @return RedirectResponse Confirmed setup or visible failure.
     */
    public function connectThemeDesktop(Request $request): RedirectResponse
    {
        $environment = $this->themeEnvironment($request);
        $input = ['public_key' => $request->input('public_key'), 'public_key_file' => $request->file('public_key_file')];
        // Never flash a mistakenly pasted private key into the session.
        unset($request['public_key']);
        validator($input, [
            'public_key' => ['nullable', 'string', 'max:8192', 'required_without:public_key_file'],
            'public_key_file' => ['nullable', 'file', 'max:8', 'required_without:public_key'],
        ])->validate();
        $key = trim($request->file('public_key_file')?->get() ?? ($input['public_key'] ?? ''));
        if (! preg_match('/\A(?:ssh-ed25519|ssh-rsa|ecdsa-sha2-nistp(?:256|384|521)) [A-Za-z0-9+\/]+={0,2}(?: [^\r\n]*)?\z/', $key)) {
            throw ValidationException::withMessages(['public_key' => Copy::text('messages.site-environment-controller.choose-an-ssh-public-key-ending-in-9959717')]);
        }
        try {
            $status = app(SiteEnvironmentOperations::class)->workerFor($environment)->themeEditor($environment->worker_site_slug, 'desktop', $key);
            if (! ($status['ssh']['enabled'] ?? false)) {
                throw new RuntimeException(Copy::text('messages.site-environment-controller.desktop-editing-was-not-confirmed-refresh-this-72931c0'));
            }
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['theme_editor' => $request->routeIs('user.*') ? Copy::text('messages.site-environment-controller.we-could-not-connect-this-computer-please-b95e435') : $exception->getMessage()]);
        }

        return back()->with('status', Copy::text('messages.site-environment-controller.your-computer-is-connected-complete-the-one-2f286b5'));
    }

    /**
     * Download public connection settings with explicit host-key verification.
     *
     * @param  Request  $request  Authorized configuration or trusted-key download.
     * @return Response|RedirectResponse Public connection file or visible failure.
     */
    public function themeConnectionFile(Request $request): Response|RedirectResponse
    {
        $environment = $this->themeEnvironment($request, false);
        try {
            $status = app(SiteEnvironmentOperations::class)->workerFor($environment)->themeEditor($environment->worker_site_slug);
        } catch (RuntimeException $exception) {
            report($exception);

            return redirect(route($this->prefix($request).'.theme.edit', $this->parameters($request, $environment->site) + ['environment' => $environment->id]))
                ->withErrors(['theme_editor' => Copy::text('messages.site-environment-controller.connection-settings-could-not-be-loaded-please-fd7c1cd')]);
        }
        abort_unless($status['desktop_available'] && ($status['ssh']['enabled'] ?? false), 409, Copy::text('messages.guards.connect-your-computer-before-downloading-connection-settings-2322246'));
        $alias = $this->themeConnectionAlias($environment);
        $host = $status['ssh_host'];
        $ssh = $status['ssh'];
        $kind = $request->route('kind');
        abort_unless(in_array($kind, ['config', 'known-hosts'], true), 404);
        $contents = $kind === 'config'
            ? "Host {$alias}\n    HostName {$host}\n    User {$ssh['username']}\n    Port {$ssh['port']}\n    StrictHostKeyChecking yes\n    UserKnownHostsFile ~/.ssh/{$alias}.known_hosts\n    ForwardAgent no\n"
            : '['.$host.']:'.$ssh['port'].' '.trim($ssh['host_key'])."\n";

        return response($contents, 200, ['Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$alias.($kind === 'config' ? '.conf' : '.known_hosts').'"',
            'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    /**
     * Close development sessions before content is replaced through sync.
     *
     * @param  Request  $request  Authorized development workspace.
     * @return RedirectResponse The confirmed closure or visible error.
     */
    public function stopThemeEditor(Request $request): RedirectResponse
    {
        $environment = $this->themeEnvironment($request, false);
        try {
            $status = app(SiteEnvironmentOperations::class)->workerFor($environment)->themeEditor($environment->worker_site_slug, 'stop');
            if ($status['state'] !== 'stopped') {
                throw new RuntimeException(Copy::text('messages.site-environment-controller.the-worker-has-not-confirmed-that-theme-e3e8363'));
            }
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['theme_editor' => $request->routeIs('user.*') ? Copy::text('messages.site-environment-controller.we-could-not-confirm-that-editing-stopped-e2a95c5') : $exception->getMessage()]);
        }

        return back()->with('status', Copy::text('messages.site-environment-controller.theme-editing-is-closed-your-saved-changes-142fe3b'));
    }

    /**
     * Resolve only an authorized development environment and fence new editing.
     *
     * @param  Request  $request  Scoped environment route.
     * @param  bool  $opening  Whether new editing access is being prepared.
     * @return SiteEnvironment The authorized development environment.
     */
    private function themeEnvironment(Request $request, bool $opening = true): SiteEnvironment
    {
        $environment = $this->environment($request);
        abort_unless($environment->name === 'development', 404);
        if ($opening) {
            $operations = app(SiteEnvironmentOperations::class);
            $operations->assertSyncIdle($environment->site);
            $operations->assertIdle($environment);
            abort_unless($environment->status === 'ready', 409, Copy::text('messages.guards.start-the-development-environment-before-editing-its-25bc483'));
        }

        return $environment;
    }

    /**
     * Keep desktop connection names distinct across portal installations.
     *
     * @param  SiteEnvironment  $environment  Authorized development environment.
     * @return string Safe stable OpenSSH host alias.
     */
    private function themeConnectionAlias(SiteEnvironment $environment): string
    {
        return 'aeris-'.$environment->worker_site_slug.'-'.substr(hash('sha256', url('/').'|'.$environment->id), 0, 8);
    }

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

        return back()->with('status', Copy::text('messages.site-environment-controller.backup-request-recorded-check-its-status-the-1468d13'));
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
                ? Copy::text('messages.runtime.addresses-unavailable')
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
        abort_unless($environment->status === 'ready', 409, Copy::text('messages.guards.start-this-environment-before-adding-an-administrator-b41a890'));
        $data = $request->validate([
            'username' => ['required', 'string', 'max:60', 'not_regex:/[\x00\r\n]/'],
            'email' => ['required', 'email:rfc', 'max:254'],
            'password' => ['required', 'string', 'min:12', 'max:256', 'confirmed', 'not_regex:/[\x00\r\n]/'],
        ]);
        if (strlen($data['username']) > 60 || strlen($data['email']) > 254 || strlen($data['password']) > 256) {
            throw ValidationException::withMessages(['username' => Copy::text('messages.site-environment-controller.administrator-details-exceed-the-allowed-byte-limits-7ab435a')]);
        }
        try {
            $operations->workerFor($environment)->createWordPressAdministrator(
                $environment->worker_site_slug, $data['username'], $data['email'], $data['password'],
            );
        } catch (RuntimeException $exception) {
            report($exception);

            $message = in_array($exception->getCode(), [400, 409], true)
                ? $exception->getMessage()
                : Copy::text('messages.runtime.administrator-unconfirmed');

            return back()->withErrors(['wordpress_admin' => $message])->withInput($request->except('password', 'password_confirmation'));
        }

        return redirect($this->pageData($request, $environment->site)['recordUrl'].'#environment-'.$environment->id)
            ->with('status', Copy::text('messages.runtime.administrator-created', ['environment' => ucfirst($environment->name)]));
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

        return back()->with('status', Copy::text('messages.site-environment-controller.environment-site-information-updated-1fddf13'));
    }

    /**
     * Copy the original environment's theme into a fresh environment on the same worker.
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
            'name' => ['required', 'in:development,staging,production'],
            'worker_connection_id' => ['prohibited'],
            'public_url' => ['nullable', 'string', 'max:261'],
            'admin_user' => ['required', 'string', 'max:60', 'not_regex:/[\r\n]/'],
            'admin_email' => ['required', 'email:rfc', 'max:254'],
            'password' => ['required', 'string', 'min:12', 'max:256', 'confirmed', 'not_regex:/[\r\n]/'],
        ]);
        if (strlen($data['password']) > 256 || strlen($data['admin_user']) > 60 || strlen($data['admin_email']) > 254) {
            throw ValidationException::withMessages(['password' => Copy::text('messages.site-environment-controller.administrator-details-exceed-the-worker-byte-limits-ff3b30f')]);
        }
        $root = $site->rootEnvironment;
        abort_unless($root && $root->status === 'ready', 409, Copy::text('messages.guards.start-the-original-environment-first-e516c5a'));
        $operations->assertIdle($root);
        if ($site->environments()->where('name', $data['name'])->exists()) {
            throw ValidationException::withMessages(['name' => Copy::text('messages.site-environment-controller.this-site-already-has-that-environment-or-874bb83')]);
        }
        $worker = $operations->workerFor($root);
        $automatic = blank($data['public_url'] ?? null);
        try {
            $addresses = $operations->creationAddresses($site);
            if (! $automatic && ! $addresses['custom']->contains(fn ($domain) => 'https://'.$domain->hostname === $data['public_url'])) {
                throw ValidationException::withMessages(['public_url' => Copy::text('messages.site-environment-controller.choose-one-of-the-available-site-addresses-228f5a2')]);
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
            throw ValidationException::withMessages(['public_url' => Copy::text('messages.site-environment-controller.this-address-is-already-assigned-to-an-6fe19d1')]);
        }
        try {
            $environment = DB::transaction(function () use ($site, $root, $data, $operations, $url, $automatic, $routing): SiteEnvironment {
                $current = Site::lockForUpdate()->findOrFail($site->id);
                WorkerConnection::lockForUpdate()->findOrFail($root->worker_connection_id);
                $currentDefault = $routing->siteUrl($site->slug, $data['name'], $root->worker_connection_id);
                if (($automatic && $currentDefault !== $url) || (! $automatic && $currentDefault === null)) {
                    throw ValidationException::withMessages(['public_url' => Copy::text('workers.routing.errors.policy-changed')]);
                }
                $currentRoot = $current->rootEnvironment()->lockForUpdate()->firstOrFail();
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
                    'worker_site_slug' => substr($site->slug, 0, 25).'-'.match ($data['name']) {
                        'development' => 'dev', 'staging' => 'stage', 'production' => 'prod'
                    }.'-'.Str::lower(Str::random(6)),
                    'worker_claim_confirmed' => false, 'status' => 'provisioning', 'pending_url' => $url,
                ]);
                if ($url !== null) {
                    $operations->reserveAddress($environment, $url);
                }

                return $environment;
            });
        } catch (UniqueConstraintViolationException $exception) {
            report($exception);
            throw ValidationException::withMessages(['name' => Copy::text('messages.site-environment-controller.this-site-already-has-that-environment-or-874bb83')]);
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
            $environment->update(['status' => 'failed', 'error' => Copy::text('messages.site-environment-controller.the-worker-outcome-is-unconfirmed-an-operator-50b95a5')]);

            return redirect($this->pageData($request, $site)['recordUrl'])->withErrors(['worker' => Copy::text('messages.site-environment-controller.environment-creation-could-not-be-confirmed-its-ee639b1')]);
        }
        ReconcileSiteEnvironment::dispatch($site->id, $environment->id)->afterCommit();
        if ($automatic && $url !== null) {
            try {
                $routing->publishSite($environment->fresh());
            } catch (RuntimeException $exception) {
                report($exception);

                return redirect($this->pageData($request, $site)['recordUrl'])->withErrors(['routing' => Copy::text('messages.site-environment-controller.environment-creation-was-accepted-but-vanity-routing-3a1f824')]);
            }
        }

        return redirect($this->pageData($request, $site)['recordUrl'])->with('status', Copy::text('messages.site-environment-controller.environment-provisioning-started-on-the-site-worker-83cc198'));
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

        return back()->with('status', Copy::text('messages.site-environment-controller.environment-status-refreshed-cfe7fe1'));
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
                throw new RuntimeException(Copy::text('messages.site-environment-controller.the-worker-returned-an-unexpected-environment-state-54d04ac'));
            }
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['worker' => Copy::text('messages.site-environment-controller.the-operation-could-not-be-confirmed-its-ae12194')]);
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

        return back()->with('status', Copy::text('messages.site-environment-controller.worker-lifecycle-operation-confirmed-public-routing-was-713196d'));
    }

    /**
     * Delete a child environment after cleaning up its managed routing.
     *
     * @param  Request  $request  The site or worker identifier confirmation.
     * @param  SiteEnvironmentOperations  $operations  The worker operations service.
     * @return RedirectResponse The confirmed or uncertain deletion result.
     */
    public function destroy(Request $request, SiteEnvironmentOperations $operations): RedirectResponse
    {
        $environment = $this->environment($request);
        $operations->assertSyncIdle($environment->site);
        abort_if($environment->id === $environment->site->rootEnvironment?->id, 409, Copy::text('messages.guards.use-the-site-deletion-action-after-removing-6fcba15'));
        $operations->assertIdle($environment);
        abort_unless(in_array($environment->status, ['ready', 'failed', 'stopped', 'removed', 'purge_failed'], true), 409);
        $data = $request->validate(['confirmation' => ['required', 'string']]);
        $confirmations = [$environment->worker_site_slug];
        if ($request->routeIs('user.*')) {
            $confirmations[] = $environment->site->slug;
        }
        if (! in_array($data['confirmation'], $confirmations, true)) {
            throw ValidationException::withMessages(['confirmation' => Copy::text('messages.site-environment-controller.enter-the-requested-name-to-confirm-deletion-93b41df')]);
        }
        $worker = $operations->workerFor($environment);
        $fence = 'cleanup:'.Str::uuid();
        DB::transaction(function () use ($environment, $operations, $fence): void {
            $current = SiteEnvironment::lockForUpdate()->findOrFail($environment->id);
            $operations->assertSnapshot($current, $environment);
            abort_unless($current->pending_url === null, 409);
            $current->update(['worker_action_pending' => $fence, 'status_revision' => $current->status_revision + 1]);
        });
        try {
            app(EnvironmentDeletionCleanup::class)->prepareWorkerDeletion($environment->id, $fence);
            $worker->deleteSite($environment->worker_site_slug, $environment->worker_site_slug);
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['worker' => $request->routeIs('user.*')
                ? Copy::text('messages.site-environment-controller.environment-deletion-was-not-confirmed-contact-your-cb6c680')
                : Copy::text('messages.site-environment-controller.environment-deletion-was-not-confirmed-its-reservation-b49bd93')]);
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
                ? Copy::text('messages.site-environment-controller.the-environment-was-deleted-but-some-settings-656cc85')
                : Copy::text('messages.site-environment-controller.the-environment-was-deleted-reapply-managed-configuration-ea861a1')]);
        }

        return redirect($this->pageData($request, $environment->site)['recordUrl'])->with('status', Copy::text('messages.site-environment-controller.environment-deleted-698ffcd'));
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
        abort_if(str_starts_with($environment->worker_action_pending ?? '', 'recovery:') || str_starts_with($environment->worker_action_pending ?? '', 'sync:')
            || str_starts_with($environment->worker_action_pending ?? '', 'cleanup:'), 409, Copy::text('messages.guards.use-the-site-operation-controls-this-operation-29f408a'));
        abort_unless($data['confirmation'] === $environment->worker_site_slug, 422);
        abort_unless(! $environment->worker_claim_confirmed || $environment->worker_action_pending || $environment->worker_deletion_pending, 409);
        $root = $environment->site->rootEnvironment;
        abort_unless($root && $root->worker_connection_id === $environment->worker_connection_id, 409);
        try {
            $worker = $operations->workerFor($root);
            $result = collect($worker->sites())->firstWhere('slug', $environment->worker_site_slug);
            $remove = $result === null;
            if ($remove) {
                if (($environment->id === $root->id && (! $environment->worker_deletion_pending || $environment->site->environments()->count() !== 1))
                    || CloudflareRoute::where('site_environment_id', $environment->id)->exists()
                    || ($environment->id === $root->id && $environment->site->organizationDomain?->cloudflareHostname()->exists())) {
                    throw new RuntimeException(Copy::text('messages.site-environment-controller.only-a-missing-child-or-the-last-7001c06'));
                }
            } elseif (! $environment->worker_claim_confirmed || $result['port'] !== $environment->port
                || $result['url'] !== $environment->url
                || ! in_array($result['status'], ['ready', 'stopped', 'removed', 'failed', 'purge_failed'], true)) {
                throw new RuntimeException(Copy::text('messages.site-environment-controller.worker-ownership-address-port-or-stable-state-d3ea759'));
            }
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['recovery' => $exception->getMessage()]);
        }
        DB::transaction(function () use ($environment, $result, $remove, $root): void {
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
                if ($environment->id === $root->id) {
                    $environment->site->deleteOrFail();

                    return;
                }
            } else {
                $current->update(['worker_action_pending' => null, 'worker_deletion_pending' => false,
                    'pending_url' => null, 'status' => $result['status'], 'error' => $result['error'],
                    'status_revision' => $current->status_revision + 1]);
            }
            $environment->site->forceFill(['sync_applied_at' => null,
                'sync_error' => Copy::text('messages.site-environment-controller.an-inspected-worker-operation-was-reconciled-reapply-196504d')])->saveOrFail();
        });

        $response = $remove && $environment->id === $root->id
            ? redirect()->route($request->route('organization') !== null ? 'organizations.show' : 'sites.local',
                $request->route('organization') !== null ? ['organization' => $request->route('organization')] : [])
            : back();

        return $response->with('status', $remove
            ? Copy::text('messages.site-environment-controller.the-worker-confirmed-absence-the-inspected-reservation-bf8b827')
            : Copy::text('messages.site-environment-controller.the-inspected-operation-was-cleared-using-verified-ff58d37'));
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
        abort_if(str_starts_with($environment->worker_action_pending ?? '', 'recovery:'), 409, Copy::text('messages.guards.wait-for-the-site-restore-or-move-49ab1cc'));
        $route = CloudflareRoute::where('site_environment_id', $environment->id)->where('kind', 'site')->firstOrFail();
        try {
            $routing->reconcile($route);
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['routing' => $exception->getMessage()]);
        }

        return back()->with('status', Copy::text('messages.site-environment-controller.site-routing-repaired-public-reachability-was-not-03db73b'));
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

        return back()->with('status', Copy::text('messages.site-environment-controller.owned-vanity-dns-and-ingress-removed-wordpress-6a44807'));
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

        return back()->with('status', Copy::text('messages.site-environment-controller.portal-ssh-key-rotated-ssh-enable-disable-47408ea'));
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
            'overwrite_confirmation' => ['accepted'],
            'selection' => ['required', 'array:theme,plugins,uploads,database,tables'],
        ]);
        if ($data['destination'] === 'production' && ($data['production_confirmation'] ?? null) !== 'production') {
            throw ValidationException::withMessages(['production_confirmation' => Copy::text('messages.site-environment-controller.type-production-to-approve-writing-to-production-e1ffcae')]);
        }
        try {
            $sync->queue($site, $data['source'], $data['destination'], $data['selection'] + ['tables' => []]);
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withInput()->withErrors(['sync' => $request->routeIs('user.*') ? Copy::text('messages.site-environment-controller.synchronization-could-not-start-please-get-help-2c07a8e') : $exception->getMessage()]);
        }

        return back()->with('status', Copy::text('messages.site-environment-controller.synchronization-queued-we-will-save-a-destination-3a286d4'));
    }

    /**
     * Clear settled history without removing unresolved operations or their backups.
     *
     * @param  Request  $request  Authorized site and explicit clearing confirmation.
     * @return RedirectResponse The history clearing result.
     */
    public function clearSyncHistory(Request $request): RedirectResponse
    {
        $site = $this->site($request);
        $request->validate(['confirmation' => ['required', 'in:clear']]);
        $count = SiteSyncRun::where('site_id', $site->id)
            ->whereIn('state', ['succeeded', 'cancelled'])->delete();

        return redirect($this->pageData($request, $site)['recordUrl'].'#environment-sync')
            ->with('status', Copy::text('messages.runtime.sync-history-cleared', ['count' => $count]));
    }

    /**
     * Load source tables only after authenticating the site's management scope.
     *
     * @param  Request  $request  Authorized source environment route.
     * @param  SiteEnvironmentOperations  $operations  Confirmed worker placement gateway.
     * @return JsonResponse Available exact table names or a visible error.
     */
    public function syncTables(Request $request, SiteEnvironmentOperations $operations): JsonResponse
    {
        $environment = $this->environment($request);
        $operations->assertSyncIdle($environment->site);
        $operations->assertIdle($environment);
        abort_unless($environment->status === 'ready', 409, Copy::text('messages.guards.start-the-source-environment-before-loading-its-4c7e6e7'));
        try {
            $worker = $operations->workerFor($environment);
            $worker->checkSelectiveSyncSupport();

            return response()->json(['tables' => $worker->databaseTables($environment->worker_site_slug)]);
        } catch (RuntimeException $exception) {
            report($exception);

            return response()->json(['message' => $request->routeIs('user.*')
                ? Copy::text('messages.site-environment-controller.we-could-not-load-database-tables-please-4751df9') : $exception->getMessage()], 502);
        }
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
        $request->validate(['restore_ssh' => ['sometimes', 'accepted'], 'resume_monitoring' => ['sometimes', 'accepted']]);
        $resume = $run->selection !== null && $request->boolean('resume_monitoring');
        try {
            if ($resume) {
                $sync->resume($run);
            } else {
                $sync->reconcile($run, $request->boolean('restore_ssh'), true);
            }
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['sync' => $request->routeIs('user.*')
                ? Copy::text('messages.site-environment-controller.synchronization-could-not-be-confirmed-please-get-fea82b8') : $exception->getMessage()]);
        }

        return back()->with('status', $resume ? Copy::text('messages.site-environment-controller.monitoring-resumed-for-the-original-synchronization-request-2ec77cd') : Copy::text('messages.site-environment-controller.worker-operation-reconciled-without-repeating-synchronization-ece4035'));
    }

    /**
     * Release only an operator-inspected native sync using its durable operation ID.
     *
     * @param  Request  $request  Site-scoped confirmation and inspection acknowledgement.
     * @param  SiteEnvironmentSync  $sync  Native synchronization gateway.
     * @return RedirectResponse Confirmed release or explicitly retained reservation.
     */
    public function releaseSync(Request $request, SiteEnvironmentSync $sync): RedirectResponse
    {
        abort_if($request->routeIs('user.*'), 403);
        $site = $this->site($request);
        $request->validate(['inspected' => ['accepted'], 'confirmation' => ['required', 'in:'.$site->slug]]);
        $run = SiteSyncRun::where('site_id', $site->id)->findOrFail($request->route('run'));
        try {
            $sync->release($run);
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['sync' => $exception->getMessage()]);
        }

        return back()->with('status', Copy::text('messages.site-environment-controller.the-inspected-synchronization-was-released-no-content-cd8957f'));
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
                    throw ValidationException::withMessages(['sync_templates' => Copy::text('messages.site-environment-controller.resolve-the-active-sync-before-changing-its-3adda9c')]);
                }
                $data = $request->validate(['sync_templates' => ['required', 'string', 'json', 'max:32768']]);
                $templates = json_decode($data['sync_templates'], true, flags: JSON_THROW_ON_ERROR);
                if (! is_array($templates) || $templates === [] || array_is_list($templates)) {
                    throw ValidationException::withMessages(['sync_templates' => Copy::text('messages.site-environment-controller.enter-an-object-of-named-synchronization-policies-8e11e40')]);
                }
                foreach ($templates as $pair => $policy) {
                    $ends = explode('_to_', $pair);
                    if (! preg_match('/\A(?:default|(?:development|staging|production)_to_(?:development|staging|production))\z/', $pair)
                        || (count($ends) === 2 && $ends[0] === $ends[1])
                        || ! is_array($policy) || array_diff(array_keys($policy), ['theme', 'files', 'tables', 'options', 'plugins', 'uploads'])) {
                        throw ValidationException::withMessages(['sync_templates' => Copy::text('messages.site-environment-controller.use-valid-environment-pairs-and-theme-files-8f71aa6')]);
                    }
                    foreach ($policy as $key => $rule) {
                        if (in_array($key, ['theme', 'files', 'plugins', 'uploads'], true)) {
                            if (is_bool($rule)) {
                                continue;
                            }
                            if (! is_array($rule) || array_diff(array_keys($rule), ['include', 'exclude'])) {
                                throw ValidationException::withMessages(['sync_templates' => Copy::text('messages.site-environment-controller.file-rules-must-be-booleans-or-include-809ccaf')]);
                            }
                            foreach ($rule as $patterns) {
                                if (! is_array($patterns) || ! array_is_list($patterns)
                                    || array_filter($patterns, fn ($pattern) => ! is_string($pattern) || $pattern === '' || strlen($pattern) > 512
                                        || str_starts_with($pattern, '/') || str_contains($pattern, '..') || preg_match('/[\x00-\x1f\x7f]/', $pattern))) {
                                    throw ValidationException::withMessages(['sync_templates' => Copy::text('messages.site-environment-controller.use-safe-relative-file-patterns-without-parent-07bf0fb')]);
                                }
                            }
                        } elseif ($key === 'tables') {
                            if (! is_array($rule)) {
                                throw ValidationException::withMessages(['sync_templates' => Copy::text('messages.site-environment-controller.tables-must-map-unprefixed-table-names-to-261a79b')]);
                            }
                            foreach ($rule as $table => $selected) {
                                if (! preg_match('/\A[a-zA-Z0-9_]+\z/', (string) $table) || ! is_bool($selected)) {
                                    throw ValidationException::withMessages(['sync_templates' => Copy::text('messages.site-environment-controller.use-unprefixed-table-names-and-boolean-selections-734cd8a')]);
                                }
                            }
                        } elseif (! is_array($rule) || ! array_is_list($rule)
                            || array_filter($rule, fn ($option) => ! is_string($option) || ! preg_match('/\A[a-zA-Z0-9_-]+\z/', $option))) {
                            throw ValidationException::withMessages(['sync_templates' => Copy::text('messages.site-environment-controller.options-must-be-a-list-of-option-d9a0237')]);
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
                    ? Copy::text('messages.site-environment-controller.managed-configuration-applied-no-site-data-was-912a47d')
                    : Copy::text('messages.runtime.sync-policy-pending', ['environments' => implode(', ', $result['pending'])]));
            });
        } catch (LockTimeoutException $exception) {
            report($exception);

            return back()->withInput($request->only('sync_templates'))
                ->with('sync_policy_error', 'Another site automation operation is running. Please retry.')
                ->withErrors(['sync_templates' => Copy::text('messages.site-environment-controller.another-site-automation-operation-is-running-please-a40db76')]);
        }
    }

    /**
     * Prepare an unused verified domain without changing the environment's current address.
     *
     * @param  Request  $request  The selected domain and current address.
     * @param  SiteEnvironmentOperations  $operations  Address availability and operation guards.
     * @param  CloudflareHostnameManager  $hostnames  Guarded custom-hostname lifecycle.
     * @return RedirectResponse|JsonResponse DNS setup instructions or a retained failure.
     */
    public function prepareAddress(Request $request, SiteEnvironmentOperations $operations, CloudflareHostnameManager $hostnames): RedirectResponse|JsonResponse
    {
        $environment = $this->environment($request);
        $data = $request->validate([
            'expected_url' => ['required', 'string'],
            'public_url' => ['required', 'string', 'max:261'],
            'action' => ['sometimes', 'required', 'in:prepare,check'],
            'replace_setup' => ['nullable', 'integer', 'min:1'],
        ]);
        abort_unless($operations->canChangeAddress($environment->site), 409);
        $domain = $environment->site->organization->domains()->whereNotNull('verified_at')
            ->whereColumn('verified_hostname', 'hostname')->get()
            ->first(fn ($candidate) => 'https://'.$candidate->hostname === $data['public_url']);
        if ($domain === null) {
            throw ValidationException::withMessages(['public_url' => Copy::text('sites.environment-card.address-picker.unavailable')]);
        }
        $actor = app(OrganizationAccess::class)->actor($request);
        try {
            Cache::lock('organization-domain:'.$domain->id, 240)->block(5, function () use ($environment, $domain, $data, $operations, $hostnames, $actor): void {
                $current = $environment->fresh();
                $operations->assertSyncIdle($current->site);
                $operations->assertIdle($current);
                abort_unless($current->status === 'ready' && $current->url === $data['expected_url']
                    && $operations->canChangeAddress($current->site), 409);
                $available = $operations->availableCustomDomains($current->site)->firstWhere('id', $domain->id);
                if ($available === null) {
                    throw ValidationException::withMessages(['public_url' => Copy::text('sites.environment-card.address-picker.unavailable')]);
                }
                if (! isset($operations->managedAddressOptions($current)[$data['public_url']])) {
                    $existing = $available->cloudflareHostname;
                    if (($data['action'] ?? 'prepare') === 'check' || $existing?->site_environment_id === $current->id) {
                        throw ValidationException::withMessages(['public_url' => Copy::text('sites.environment-card.address-picker.setup-mismatch')]);
                    }
                    if ($existing !== null) {
                        if ((int) ($data['replace_setup'] ?? 0) !== $existing->id) {
                            throw ValidationException::withMessages(['replace_setup' => Copy::text('sites.environment-card.address-picker.replace-required')]);
                        }
                        $hostnames->delete($current->site->organization_id, $domain->id, $domain->hostname, $actor);
                    }
                    $hostnames->prepare($current->site->organization_id, $domain->id, $current->id, $actor);
                }
                $hostnames->check($domain);
            });
        } catch (LockTimeoutException $exception) {
            report($exception);

            if ($request->expectsJson()) {
                return $this->domainSetupResponse($environment, $domain, $operations, Copy::text('sites.environment-card.address-picker.busy'));
            }

            return back()->withErrors(['domain' => Copy::text('sites.environment-card.address-picker.busy')]);
        } catch (RuntimeException $exception) {
            report($exception);

            if ($request->expectsJson()) {
                return $this->domainSetupResponse($environment, $domain, $operations, $exception->getMessage());
            }

            return back()->withErrors(['domain' => $exception->getMessage()]);
        }

        if ($request->expectsJson()) {
            return $this->domainSetupResponse($environment, $domain, $operations);
        }

        return back()->withInput($request->only('public_url'))
            ->with('address_setup_environment', $environment->id)
            ->with('status', Copy::text('sites.environment-card.address-picker.prepared'));
    }

    /**
     * Render persisted connection instructions for the authorized environment modal.
     *
     * @param  SiteEnvironment  $environment  The selected environment.
     * @param  OrganizationDomain  $domain  The selected verified domain.
     * @param  SiteEnvironmentOperations  $operations  Current address availability.
     * @param  string|null  $error  A reported setup or DNS-check failure.
     * @return JsonResponse Escaped instructions and fail-closed readiness.
     */
    private function domainSetupResponse(SiteEnvironment $environment, OrganizationDomain $domain, SiteEnvironmentOperations $operations, ?string $error = null): JsonResponse
    {
        $domain->refresh()->load('cloudflareHostname');
        $url = 'https://'.$domain->hostname;
        $prepared = $domain->cloudflareHostname?->site_environment_id === $environment->id;
        $ready = $error === null && isset($operations->managedAddressOptions($environment->fresh(), true)[$url]);

        return response()->json([
            'public_url' => $url,
            'prepared' => $prepared,
            'ready' => $ready,
            'html' => $prepared ? view('aeris::components.domain-connection', ['domain' => $domain])->render() : '',
            'message' => $error ?? Copy::text('sites.environment-card.address-picker.'.($ready ? 'ready' : 'prepared')),
        ], $error === null ? 200 : 422)->header('Cache-Control', 'no-store');
    }

    /**
     * Change an address after hostname confirmation and automated readiness checks.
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
        ]);
        if ($data['public_url'] === $environment->url) {
            throw ValidationException::withMessages(['public_url' => Copy::text('sites.environment-card.address-picker.already-current')]);
        }
        if (! $operations->canChangeAddress($environment->site)) {
            throw ValidationException::withMessages(['public_url' => Copy::text('messages.site-environment-controller.enable-automatic-cloudflare-routing-and-verify-an-de44760')]);
        }
        $options = $operations->managedAddressOptions($environment);
        if (! isset($options[$data['public_url']])) {
            throw ValidationException::withMessages(['public_url' => Copy::text('messages.site-environment-controller.choose-a-configured-address-for-this-environment-f22ea9e')]);
        }
        if ($options[$data['public_url']] === 'custom') {
            if (! isset($operations->managedAddressOptions($environment, true)[$data['public_url']])) {
                throw ValidationException::withMessages(['public_url' => Copy::text('sites.environment-card.address-picker.not-ready')]);
            }
            $domain = $environment->site->organization->domains()->where('hostname', parse_url($data['public_url'], PHP_URL_HOST))->firstOrFail();
            try {
                $connection = app(CloudflareHostnameManager::class)->check($domain);
            } catch (RuntimeException $exception) {
                report($exception);

                return back()->withErrors(['public_url' => $exception->getMessage()]);
            }
            if (! $connection->readyForUse()) {
                throw ValidationException::withMessages(['public_url' => Copy::text('sites.environment-card.address-picker.not-ready')]);
            }
        }
        try {
            $url = $this->address($environment->site, $data['public_url'], $environment->id, ($options[$data['public_url']] ?? null) === 'vanity');
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['public_url' => $exception->getMessage()]);
        }
        if ($data['confirmation'] !== parse_url($url, PHP_URL_HOST)) {
            throw ValidationException::withMessages(['confirmation' => Copy::text('messages.site-environment-controller.type-the-new-hostname-to-confirm-the-82b81bd')]);
        }
        abort_unless($environment->status === 'ready' && $environment->url === $data['expected_url'], 409);
        $operations->assertIdle($environment);
        $worker = $operations->workerFor($environment);
        $customAddress = $options[$url] === 'custom';
        $revision = DB::transaction(function () use ($environment, $operations, $url, $customAddress): int {
            if ($customAddress) {
                OrganizationDomain::where('organization_id', $environment->site->organization_id)
                    ->where('hostname', parse_url($url, PHP_URL_HOST))->lockForUpdate()->firstOrFail();
            }
            $current = SiteEnvironment::lockForUpdate()->findOrFail($environment->id);
            $operations->assertSnapshot($current, $environment);
            if (! $operations->canChangeAddress($current->site) || ! isset($operations->managedAddressOptions($current, true)[$url])) {
                throw ValidationException::withMessages(['public_url' => Copy::text('messages.site-environment-controller.this-address-is-no-longer-configured-for-92c3bf2')]);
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
                throw new RuntimeException(Copy::text('messages.site-environment-controller.the-worker-returned-a-different-port-after-e752c9d'));
            }
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['address' => Copy::text('messages.site-environment-controller.the-address-change-could-not-be-confirmed-523a921')]);
        }
        DB::transaction(function () use ($environment, $url, $revision, $operations): void {
            $current = SiteEnvironment::lockForUpdate()->findOrFail($environment->id);
            abort_unless($current->status_revision === $revision && $current->worker_action_pending === 'address'
                && $current->pending_url === $url && $current->url === $environment->url
                && $current->worker_connection_id === $environment->worker_connection_id
                && $current->worker_site_slug === $environment->worker_site_slug, 409);
            $current->update([
                'url' => $url, 'pending_url' => null, 'worker_action_pending' => null,
                'status_revision' => $revision + 1,
            ]);
            $operations->releaseUnusedDomainAssociation($current);
        });
        if ($environment->site->sync_templates !== null) {
            try {
                $operations->apply($environment->site);
            } catch (RuntimeException $exception) {
                report($exception);

                return back()->withErrors(['sync_templates' => Copy::text('messages.site-environment-controller.the-address-was-updated-but-managed-synchronization-b76f000')]);
            }
        }

        return back()->with('status', Copy::text('messages.site-environment-controller.wordpress-address-and-stored-content-references-updated-d5d2578'));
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
                throw new RuntimeException(Copy::text('messages.site-environment-controller.the-worker-has-not-confirmed-the-new-6c001c8'));
            }
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['address' => $exception->getMessage()]);
        }
        DB::transaction(function () use ($environment, $result, $operations): void {
            $current = SiteEnvironment::lockForUpdate()->findOrFail($environment->id);
            abort_unless($current->status_revision === $environment->status_revision
                && $current->worker_action_pending === 'address' && $current->pending_url === $result['url']
                && $current->worker_connection_id === $environment->worker_connection_id
                && $current->worker_site_slug === $environment->worker_site_slug, 409);
            $current->update([
                'url' => $result['url'], 'pending_url' => null, 'worker_action_pending' => null,
                'status' => 'ready', 'status_revision' => $current->status_revision + 1,
            ]);
            $operations->releaseUnusedDomainAssociation($current);
        });
        if ($environment->site->sync_templates !== null) {
            try {
                $operations->apply($environment->site);
            } catch (RuntimeException $exception) {
                report($exception);

                return back()->withErrors(['sync_templates' => Copy::text('messages.site-environment-controller.the-address-change-was-confirmed-reapply-managed-4f4ae6c')]);
            }
        }

        return back()->with('status', Copy::text('messages.site-environment-controller.the-worker-confirmed-the-new-address-the-6774613'));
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

            return $organization->sites()->with('environments', 'rootEnvironment')->findOrFail($request->route('site'));
        }
        $site = Site::with('environments', 'rootEnvironment')->findOrFail($request->route('site'));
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
            throw ValidationException::withMessages(['public_url' => Copy::text('messages.site-environment-controller.enter-an-https-origin-without-a-port-c55d5d4')]);
        }
        if (SiteEnvironment::where('url', $url)->when($environmentId !== null, fn ($query) => $query->whereKeyNot($environmentId))->exists()
            || SiteEnvironment::where('pending_url', $url)->when($environmentId !== null, fn ($query) => $query->whereKeyNot($environmentId))->exists()) {
            throw ValidationException::withMessages(['public_url' => Copy::text('messages.site-environment-controller.another-environment-already-uses-or-is-switching-8a128c8')]);
        }
        if ($site->organization_id !== null && ! $managedVanity) {
            $host = parse_url($url, PHP_URL_HOST);
            $domain = $site->organization->domains()->whereNotNull('verified_at')->whereColumn('verified_hostname', 'hostname')->get()
                ->first(fn ($claim) => $host === $claim->hostname || str_ends_with($host, '.'.$claim->hostname));
            if ($domain === null) {
                throw ValidationException::withMessages(['public_url' => Copy::text('messages.site-environment-controller.verify-this-domain-or-its-parent-domain-84d4628')]);
            }
            $records = app(DomainDns::class)->txtRecords('_aeris-verification.'.$domain->hostname);
            if (! in_array('aeris-domain-verification='.$domain->verification_token, $records, true)) {
                throw ValidationException::withMessages(['public_url' => Copy::text('messages.site-environment-controller.the-verified-domain-txt-ownership-challenge-must-47f0857')]);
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

        return ['site' => $site->load('environments.workerConnection', 'rootEnvironment'),
            'routePrefix' => $prefix, 'routeParameters' => $parameters,
            'recordUrl' => route(str_replace('.environments', '', $prefix).'.show', $parameters)];
    }
}
