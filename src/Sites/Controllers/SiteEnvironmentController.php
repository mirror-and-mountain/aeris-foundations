<?php

namespace MM\Aeris\Sites\Controllers;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\DeadlockException;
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
use MM\Aeris\Alerts\Services\AlertEvents;
use MM\Aeris\Api\Models\ApiToken;
use MM\Aeris\Api\Support\ApiResources;
use MM\Aeris\Applications\Meros\Exceptions\ThemeEditingOpen;
use MM\Aeris\Applications\Meros\Services\SiteThemeSeeds;
use MM\Aeris\Backups\Models\SiteBackup;
use MM\Aeris\Backups\Services\SiteBackups;
use MM\Aeris\Demos\Models\DemoRequest;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareRoute;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareHostnameManager;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareRouting;
use MM\Aeris\Organizations\Models\OrganizationDomain;
use MM\Aeris\Organizations\Services\DomainDns;
use MM\Aeris\Organizations\Services\OrganizationAccess;
use MM\Aeris\Portal\Services\OperationTelemetry;
use MM\Aeris\Sites\Jobs\ReconcileSiteEnvironment;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Sites\Models\SiteRecovery;
use MM\Aeris\Sites\Models\SiteSyncRun;
use MM\Aeris\Sites\Services\EnvironmentDeletionCleanup;
use MM\Aeris\Sites\Services\EnvironmentSizes;
use MM\Aeris\Sites\Services\EnvironmentUptime;
use MM\Aeris\Sites\Services\ResourceAllocations;
use MM\Aeris\Sites\Services\ResourcePlans;
use MM\Aeris\Sites\Services\SiteEnvironmentOperations;
use MM\Aeris\Sites\Services\SiteEnvironmentSync;
use MM\Aeris\Sites\Services\SiteRecoveries;
use MM\Aeris\Sites\Services\SiteSshKeys;
use MM\Aeris\Sites\Support\SiteUrl;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\Models;
use MM\Aeris\Workers\Exceptions\WorkerCapacityRejected;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Services\AerisWorker;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class SiteEnvironmentController extends Controller
{
    /**
     * Save a fenced monitoring preference for reconciliation by the status scheduler.
     *
     * @param  Request  $request  Authorized environment preference form.
     * @return RedirectResponse|JsonResponse Saved preference awaiting worker reconciliation.
     */
    public function uptime(Request $request): RedirectResponse|JsonResponse
    {
        $data = $request->validate(['enabled' => ['required', 'boolean']]);
        $environment = DB::transaction(function () use ($request, $data): SiteEnvironment {
            $environment = $this->environment($request);
            $environment = SiteEnvironment::whereKey($environment->id)->lockForUpdate()->firstOrFail();
            $enabled = (bool) $data['enabled'];
            abort_if($enabled && (! $environment->worker_claim_confirmed || $environment->worker_deletion_pending
                || $environment->worker_action_pending !== null), 409);
            app(EnvironmentUptime::class)->setEnabled($environment, $enabled);

            return $environment;
        });

        if ($request->expectsJson()) {
            return response()->json(['data' => ApiResources::environment($environment)]);
        }

        return back()->with('status', Copy::text('messages.alerts.uptime-saved'));
    }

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
            $status = app(SiteEnvironmentOperations::class)->workerForIndividual($environment)->themeEditor($environment->worker_site_slug);
        } catch (RuntimeException $exception) {
            report($exception);
            $editorError = $exception->getMessage();
        }

        return view('aeris::applications.meros.theme-editor', $this->pageData($request, $environment->site) + [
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
            $status = app(SiteEnvironmentOperations::class)->workerForIndividual($environment)->themeEditor($environment->worker_site_slug);

            return response()->json([
                'state' => $status['state'],
                'error' => $status['error'] === null ? null : Copy::text('messages.sites.environments.actions.theme-editing-could-not-be-prepared-close-the-editor-and-try-again'),
                ...array_intersect_key($status, array_flip(['idle_timeout_seconds', 'idle_warning_seconds', 'idle_expires_at'])),
            ])
                ->header('Cache-Control', 'no-store');
        } catch (RuntimeException $exception) {
            report($exception);

            return response()->json(['message' => Copy::text('messages.sites.environments.actions.theme-editing-could-not-be-checked-return')], 502);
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
            $worker = app(SiteEnvironmentOperations::class)->workerForIndividual($environment);
            $status = $worker->themeEditor($environment->worker_site_slug);
            if (! $status['browser_available']) {
                throw new RuntimeException(Copy::text('messages.sites.environments.actions.browser-editing-is-not-configured-on-this'));
            }
            if (in_array($status['state'], ['stopped', 'ready'], true)) {
                $status = $worker->themeEditor($environment->worker_site_slug, 'start');
            }
            if ($status['state'] === 'failed') {
                throw new RuntimeException(Copy::text('messages.sites.environments.actions.theme-editing-could-not-be-prepared-close-the-editor-before-trying-again'));
            }

            return response()->view('aeris::applications.meros.theme-editor-opening', $data + [
                'handoff' => $status['state'] === 'starting' ? null : $worker->themeEditorBrowser($environment->worker_site_slug),
            ])->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer')
                ->header('Content-Security-Policy', "frame-ancestors 'none'");
        } catch (RuntimeException $exception) {
            report($exception);

            return redirect(route($this->prefix($request).'.theme.edit', $this->parameters($request, $environment->site) + ['environment' => $environment->id]))
                ->withErrors(['theme_editor' => $exception->getMessage()]);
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
            throw ValidationException::withMessages(['public_key' => Copy::text('messages.sites.environments.actions.choose-an-ssh-public-key-ending-in')]);
        }
        try {
            $status = app(SiteEnvironmentOperations::class)->workerForIndividual($environment)->themeEditor($environment->worker_site_slug, 'desktop', $key);
            if (! ($status['ssh']['enabled'] ?? false)) {
                throw new RuntimeException(Copy::text('messages.sites.environments.actions.desktop-editing-was-not-confirmed-refresh-this'));
            }
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['theme_editor' => $exception->getMessage()]);
        }

        return back()->with('status', Copy::text('messages.sites.environments.actions.your-computer-is-connected-complete-the-one'));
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
            $status = app(SiteEnvironmentOperations::class)->workerForIndividual($environment)->themeEditor($environment->worker_site_slug);
        } catch (RuntimeException $exception) {
            report($exception);

            return redirect(route($this->prefix($request).'.theme.edit', $this->parameters($request, $environment->site) + ['environment' => $environment->id]))
                ->withErrors(['theme_editor' => Copy::text('messages.sites.environments.actions.connection-settings-could-not-be-loaded-please')]);
        }
        abort_unless($status['desktop_available'] && ($status['ssh']['enabled'] ?? false), 409, Copy::text('messages.shared.guards.connect-your-computer-before-downloading-connection-settings'));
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
            $status = app(SiteEnvironmentOperations::class)->workerForIndividual($environment)->themeEditor($environment->worker_site_slug, 'stop');
            if ($status['state'] !== 'stopped') {
                throw new RuntimeException(Copy::text('messages.sites.environments.actions.the-worker-has-not-confirmed-that-theme'));
            }
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['theme_editor' => $exception->getMessage()]);
        }

        return back()->with('status', Copy::text('messages.sites.environments.actions.theme-editing-is-closed-your-saved-changes'));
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
            abort_unless($environment->status === 'ready', 409, Copy::text('messages.shared.guards.start-the-development-environment-before-editing-its'));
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
        $environment = $this->environment($request);
        $request->validate(['downtime' => ['accepted']]);
        try {
            $backups->queue($environment);
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['backup' => $exception->getMessage()]);
        }

        return back()->with('status', Copy::text('messages.sites.environments.actions.backup-request-recorded-check-its-status-the'));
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
            $addressError = $exception->getMessage();
            $addresses = ['vanity' => [], 'custom' => collect()];
        }

        $workers = WorkerConnection::whereKey($site->rootEnvironment?->worker_connection_id)->get();
        if ($site->organization_id !== null) {
            $workers = WorkerConnection::where(fn ($query) => $query->whereKey($site->rootEnvironment?->worker_connection_id)
                ->orWhereIn('id', $site->organization->workerAssignments()->select('worker_connection_id')))
                ->orderBy('name')->get();
        }
        $workerAddresses = [];
        foreach ($workers as $worker) {
            foreach (ResourcePlans::ENVIRONMENTS as $name) {
                try {
                    $workerAddresses[$worker->id][$name] = app(CloudflareRouting::class)->siteUrl($site->slug, $name, $worker->id);
                } catch (RuntimeException $exception) {
                    report($exception);
                    $addressError = $exception->getMessage();
                }
            }
        }

        return view('aeris::environments.create', $this->pageData($request, $site) + [
            'creationAddresses' => $addresses, 'addressError' => $addressError,
            'creationWorkers' => $workers, 'workerAddresses' => $workerAddresses,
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
        $environment = $this->environment($request);

        return view('aeris::environments.administrator', $this->pageData($request, $environment->site) + [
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
        $environment = $this->environment($request);
        $operations->assertSyncIdle($environment->site);
        $operations->assertIdle($environment);
        abort_unless($environment->status === 'ready', 409, Copy::text('messages.shared.guards.start-this-environment-before-adding-an-administrator'));
        $data = $request->validate([
            'username' => ['required', 'string', 'max:60', 'not_regex:/[\x00\r\n]/'],
            'email' => ['required', 'email:rfc', 'max:254'],
            'password' => ['required', 'string', 'min:12', 'max:256', 'confirmed', 'not_regex:/[\x00\r\n]/'],
        ]);
        if (strlen($data['username']) > 60 || strlen($data['email']) > 254 || strlen($data['password']) > 256) {
            throw ValidationException::withMessages(['username' => Copy::text('messages.sites.environments.actions.administrator-details-exceed-the-allowed-byte-limits')]);
        }
        try {
            $operations->workerForIndividual($environment)->createWordPressAdministrator(
                $environment->worker_site_slug, $data['username'], $data['email'], $data['password'],
            );
        } catch (RuntimeException $exception) {
            report($exception);

            $message = in_array($exception->getCode(), [400, 409], true)
                ? $exception->getMessage()
                : Copy::text('messages.shared.runtime.administrator-unconfirmed');

            return back()->withErrors(['wordpress_admin' => $message])->withInput($request->except('password', 'password_confirmation'));
        }

        return redirect($this->pageData($request, $environment->site)['recordUrl'].'#environment-'.$environment->id)
            ->with('status', Copy::text('messages.shared.runtime.administrator-created', ['environment' => ucfirst($environment->name)]));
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

        return back()->with('status', Copy::text('messages.sites.environments.actions.environment-site-information-updated'));
    }

    /**
     * Copy the original environment's theme into a fresh environment on the same worker.
     *
     * @param  Request  $request  The environment creation input.
     * @param  SiteEnvironmentOperations  $operations  The worker operations service.
     * @param  CloudflareRouting  $routing  Optional automatic domain routing.
     * @param  SiteThemeSeeds  $seeds  Remote theme preparation coordinator.
     * @return RedirectResponse|JsonResponse The durable provisioning result.
     */
    public function store(Request $request, SiteEnvironmentOperations $operations, CloudflareRouting $routing, SiteThemeSeeds $seeds): RedirectResponse|JsonResponse
    {
        $site = $this->site($request);
        $operations->assertSyncIdle($site);
        $api = $request->attributes->get(ApiToken::class) instanceof ApiToken;
        if ($api && $request->has('worker_connection_id')) {
            $selection = $request->validate(['worker_connection_id' => ['required', 'integer', 'min:1']]);
            if ($site->rootEnvironment && (int) $selection['worker_connection_id'] !== (int) $site->rootEnvironment->worker_connection_id) {
                return $this->prepareRemote($request, $seeds, $operations, $routing);
            }
        }
        $data = $request->validate([
            'name' => ['required', 'in:development,staging,production'],
            'worker_connection_id' => [$api ? 'sometimes' : 'prohibited', 'integer', 'min:1'],
            'uptime_enabled' => ['sometimes', 'boolean'],
            'public_url' => ['nullable', 'string', 'max:261'],
            'admin_user' => ['required', 'string', 'max:60', 'not_regex:/[\r\n]/'],
            'admin_email' => ['required', 'email:rfc', 'max:254'],
            'password' => ['required', 'string', 'min:12', 'max:256', 'confirmed', 'not_regex:/[\r\n]/'],
        ]);
        if (strlen($data['password']) > 256 || strlen($data['admin_user']) > 60 || strlen($data['admin_email']) > 254) {
            throw ValidationException::withMessages(['password' => Copy::text('messages.sites.environments.actions.administrator-details-exceed-the-worker-byte-limits')]);
        }
        $root = $site->rootEnvironment;
        abort_unless($root && $root->status === 'ready', 409, Copy::text('messages.shared.guards.start-the-original-environment-first'));
        $operations->assertIdle($root);
        if ($site->environments()->where('name', $data['name'])->exists()) {
            throw ValidationException::withMessages(['name' => Copy::text('messages.sites.environments.actions.this-site-already-has-that-environment-or')]);
        }
        $worker = $operations->workerFor($root);
        $allocation = ResourceAllocations::fromInput($request->all(), $data['name']);
        $size = EnvironmentSizes::assertAvailable($allocation, $data['name'], $request->input('size'));
        $automatic = blank($data['public_url'] ?? null);
        try {
            $addresses = $operations->creationAddresses($site);
            if (! $automatic && ! $addresses['custom']->contains(fn ($domain) => 'https://'.$domain->hostname === $data['public_url'])) {
                throw ValidationException::withMessages(['public_url' => Copy::text('messages.sites.environments.actions.choose-one-of-the-available-site-addresses')]);
            }
            $url = $automatic ? $addresses['vanity'][$data['name']] : $this->address($site, $data['public_url']);
            ResourcePlans::checkEnvironment($worker, $allocation, $data['name'], requireSize: true);
            if ($automatic && $url !== null) {
                $routing->ensureWorkerTunnel($root->worker_connection_id);
            }
        } catch (RuntimeException $exception) {
            report($exception);

            return $this->mutationError($request, ['public_url' => $exception->getMessage()]);
        }
        if ($url !== null && SiteEnvironment::where('url', $url)->exists()) {
            throw ValidationException::withMessages(['public_url' => Copy::text('messages.sites.environments.actions.this-address-is-already-assigned-to-an')]);
        }
        try {
            $environment = DB::transaction(function () use ($site, $root, $data, $operations, $url, $automatic, $routing, $allocation, $size): SiteEnvironment {
                $current = Site::lockForUpdate()->findOrFail($site->id);
                WorkerConnection::lockForUpdate()->findOrFail($root->worker_connection_id);
                $currentDefault = $routing->siteUrl($site->slug, $data['name'], $root->worker_connection_id);
                if (($automatic && $currentDefault !== $url) || (! $automatic && $currentDefault === null)) {
                    throw ValidationException::withMessages(['public_url' => Copy::text('pages.workers.routing.errors.policy-changed')]);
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
                    'resource_allocation' => $allocation,
                    'size_snapshot' => ['name' => $size['name'], 'allocation' => $allocation],
                ]);
                app(EnvironmentUptime::class)->setEnabled($environment, (bool) ($data['uptime_enabled'] ?? false));
                if ($url !== null) {
                    $operations->reserveAddress($environment, $url);
                }

                return $environment;
            });
        } catch (UniqueConstraintViolationException $exception) {
            report($exception);
            throw ValidationException::withMessages(['name' => Copy::text('messages.sites.environments.actions.this-site-already-has-that-environment-or')]);
        }
        try {
            $payload = [
                'slug' => $environment->worker_site_slug, 'theme_slug' => $site->slug,
                'environment' => $data['name'], 'source_site_slug' => $root->worker_site_slug,
                'theme_source' => 'site', 'title' => $site->title,
                'auto_port' => true, 'port' => 0, 'admin_user' => $data['admin_user'],
                'admin_email' => $data['admin_email'], 'admin_password' => $data['password'],
                'managed_ingress' => $automatic && $url !== null,
                'resources' => $allocation,
            ];
            if ($url !== null) {
                $payload['public_url'] = $url;
            }
            $result = $worker->createSite($payload);
            DB::transaction(function () use ($environment, $result, $allocation): void {
                $current = SiteEnvironment::lockForUpdate()->findOrFail($environment->id);
                $current->update([
                    'worker_claim_confirmed' => true, 'port' => $result['port'], 'url' => $result['url'],
                    'status' => $result['status'], 'title' => $result['title'], 'error' => $result['error'], 'pending_url' => null,
                ]);
                $this->saveResourcePlanAllocation($current, $allocation);
            });
        } catch (RuntimeException $exception) {
            report($exception);
            $environment->update(['status' => 'failed', 'error' => Copy::text('messages.sites.environments.actions.the-worker-outcome-is-unconfirmed-an-operator')]);

            return $this->mutationError($request, ['worker' => Copy::text('messages.sites.environments.actions.environment-creation-could-not-be-confirmed-its')], $this->pageData($request, $site)['recordUrl']);
        }
        ReconcileSiteEnvironment::dispatch($site->id, $environment->id)->afterCommit();
        if ($automatic && $url !== null) {
            try {
                $routing->publishSite($environment->fresh());
            } catch (RuntimeException $exception) {
                report($exception);

                return $this->mutationError($request, ['routing' => Copy::text('messages.sites.environments.actions.environment-creation-was-accepted-but-vanity-routing')], $this->pageData($request, $site)['recordUrl']);
            }
        }

        return $this->mutationSuccess($request, Copy::text('messages.sites.environments.actions.environment-provisioning-started-on-the-site-worker'), $this->pageData($request, $site)['recordUrl'], ApiResources::environment($environment->fresh()), 202);
    }

    /**
     * Prepare a remote theme before asking for fresh WordPress credentials.
     *
     * @param  Request  $request  Approved destination and resource allocation.
     * @param  SiteThemeSeeds  $seeds  Durable theme preparation coordinator.
     * @param  SiteEnvironmentOperations  $operations  Available site addresses.
     * @param  CloudflareRouting  $routing  Destination routing policy.
     * @return RedirectResponse|JsonResponse Queued seed operation.
     */
    public function prepareRemote(Request $request, SiteThemeSeeds $seeds, SiteEnvironmentOperations $operations, CloudflareRouting $routing): RedirectResponse|JsonResponse
    {
        $site = $this->site($request);
        $data = $request->validate([
            'name' => ['required', 'in:development,staging,production'],
            'worker_connection_id' => ['required', 'integer', 'min:1'],
            'public_url' => ['nullable', 'string', 'max:261'],
            'uptime_enabled' => ['sometimes', 'boolean'],
            'password' => ['prohibited'], 'password_confirmation' => ['prohibited'],
            'admin_user' => ['prohibited'], 'admin_email' => ['prohibited'],
        ]);
        $workerId = (int) $data['worker_connection_id'];
        abort_unless($site->organization_id !== null
            && $site->rootEnvironment && $site->rootEnvironment->worker_connection_id !== $workerId
            && $site->organization->workerAssignments()->where('worker_connection_id', $workerId)->exists(), 404);
        $allocation = ResourceAllocations::fromInput($request->all(), $data['name']);
        $automatic = blank($data['public_url'] ?? null);
        $addresses = $operations->creationAddresses($site);
        if (! $automatic && ! $addresses['custom']->contains(fn ($domain) => 'https://'.$domain->hostname === $data['public_url'])) {
            throw ValidationException::withMessages(['public_url' => Copy::text('messages.sites.environments.actions.choose-one-of-the-available-site-addresses')]);
        }
        $url = $automatic ? $routing->siteUrl($site->slug, $data['name'], $workerId) : $this->address($site, $data['public_url']);
        if (! $automatic && $routing->siteUrl($site->slug, $data['name'], $workerId) === null) {
            throw ValidationException::withMessages(['public_url' => Copy::text('pages.workers.routing.errors.policy-changed')]);
        }
        if ($automatic && $url !== null) {
            $routing->ensureWorkerTunnel($workerId);
        }
        try {
            $recovery = $seeds->reserve($site, $data['name'], $workerId, $allocation, $url, $automatic,
                (bool) ($data['uptime_enabled'] ?? false), $request->input('size'));
        } catch (ThemeEditingOpen $exception) {
            $response = $this->mutationError($request, ['worker' => $exception->getMessage()]);

            return $response instanceof RedirectResponse
                ? $response->withInput($request->except('password', 'password_confirmation'))
                : $response;
        }
        $response = $this->mutationSuccess($request, Copy::text('messages.sites.environments.actions.seed-preparation-started'),
            $this->pageData($request, $site)['recordUrl'], ApiResources::recovery($recovery->fresh()), 202);

        return $this->reportSeedQueueFailure($request, $recovery, $response);
    }

    /**
     * Submit administrator credentials once after the remote theme is staged.
     *
     * @param  Request  $request  Authorized staged operation and credentials.
     * @param  SiteThemeSeeds  $seeds  Durable theme preparation coordinator.
     * @return RedirectResponse|JsonResponse Confirmed worker provisioning.
     */
    public function createRemote(Request $request, SiteThemeSeeds $seeds): RedirectResponse|JsonResponse
    {
        $site = $this->site($request);
        $data = $request->validate([
            'admin_user' => ['required', 'string', 'max:60', 'not_regex:/[\r\n]/'],
            'admin_email' => ['required', 'email:rfc', 'max:254'],
            'password' => ['required', 'string', 'min:12', 'max:256', 'confirmed', 'not_regex:/[\r\n]/'],
        ]);
        if (strlen($data['password']) > 256 || strlen($data['admin_user']) > 60 || strlen($data['admin_email']) > 254) {
            throw ValidationException::withMessages(['password' => Copy::text('messages.sites.environments.actions.administrator-details-exceed-the-worker-byte-limits')]);
        }
        $recovery = SiteRecovery::where('site_id', $site->id)->where('kind', 'fresh')->findOrFail($request->route('recovery'));
        $authorize = null;
        if (! $request->attributes->get(ApiToken::class) instanceof ApiToken) {
            $userId = $request->user('web')->id;
            $organizationId = $site->organization_id;
            $authorize = function () use ($userId, $organizationId): void {
                $user = Models::user()::query()->lockForUpdate()->findOrFail($userId);
                if ($user->role !== PortalRole::SuperAdmin) {
                    abort_unless($user->role === PortalRole::OrganizationManager, 403);
                    abort_unless($user->organizationAssignments()->where('organization_id', $organizationId)->lockForUpdate()->first() !== null, 404);
                }
                app(OrganizationAccess::class)->lockForManagement($organizationId, null);
            };
        }
        try {
            $environment = $seeds->create($recovery, $data['admin_user'], $data['admin_email'], $data['password'], $authorize);
        } catch (HttpException $exception) {
            throw $exception;
        } catch (RuntimeException $exception) {
            report($exception);

            return $this->mutationError($request, ['worker' => Copy::text('messages.sites.environments.actions.seed-create-unconfirmed')],
                $this->pageData($request, $site)['recordUrl']);
        }
        $response = $this->mutationSuccess($request, Copy::text('messages.sites.environments.actions.seed-provisioning-started'),
            $this->pageData($request, $site)['recordUrl'], ApiResources::environment($environment), 202);

        return $this->reportSeedQueueFailure($request, $recovery, $response);
    }

    /**
     * Surface dispatch failures even when an authorization transaction commits after the controller returns.
     *
     * @param  Request  $request  Current browser or API request.
     * @param  SiteRecovery  $recovery  Prepared operation.
     * @param  RedirectResponse|JsonResponse  $response  Response to amend on queue failure.
     * @return RedirectResponse|JsonResponse The original response.
     */
    private function reportSeedQueueFailure(Request $request, SiteRecovery $recovery, RedirectResponse|JsonResponse $response): RedirectResponse|JsonResponse
    {
        DB::afterCommit(function () use ($request, $recovery, $response): void {
            $current = $recovery->fresh();
            if ($current->state !== 'unknown') {
                return;
            }
            if ($response instanceof JsonResponse) {
                $response->setStatusCode(409)->setData(['message' => $current->error,
                    'errors' => ['worker' => [$current->error]], 'data' => ApiResources::recovery($current)]);
            } else {
                $request->session()->forget('status');
                $response->withErrors(['worker' => $current->error]);
            }
        });

        return $response;
    }

    /**
     * Pause, resume or release a remote seed through the authorized API.
     *
     * @param  Request  $request  Site-scoped operator confirmation.
     * @param  SiteRecoveries  $recoveries  Recovery safety coordinator.
     * @return JsonResponse Current seed operation.
     */
    public function manageRemoteSeed(Request $request, SiteRecoveries $recoveries): JsonResponse
    {
        $site = $this->site($request);
        $action = $request->route('action');
        abort_unless(in_array($action, ['pause', 'resume', 'release'], true), 404);
        $recovery = SiteRecovery::where('site_id', $site->id)->where('kind', 'fresh')->findOrFail($request->route('recovery'));
        if ($action === 'pause') {
            $recoveries->pause($recovery);
        } elseif ($action === 'release') {
            $request->validate(['confirmation' => ['required', 'in:release'], 'inspected' => ['accepted']]);
            $recoveries->release($recovery);
        } else {
            $request->validate(['confirmation' => ['required', 'in:inspect']]);
            DB::transaction(function () use ($site, $recovery): void {
                $currentSite = Site::lockForUpdate()->findOrFail($site->id);
                $current = SiteRecovery::lockForUpdate()->findOrFail($recovery->id);
                abort_unless($currentSite->emergency_stop_requested_at === null && $current->state === 'unknown'
                    && $current->phase !== 'creating', 409);
                $current->update(['state' => 'running', 'error' => null]);
                app(SiteThemeSeeds::class)->queue($current);
            });
            if ($recovery->fresh()->state === 'unknown') {
                return response()->json(['message' => Copy::text('messages.sites.environments.actions.seed-queue-failed'),
                    'data' => ApiResources::recovery($recovery->fresh())], 409);
            }
        }

        return response()->json(['data' => ApiResources::recovery($recovery->fresh())]);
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
        } catch (DeadlockException $exception) {
            throw $exception;
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['worker' => $exception->getMessage()]);
        }

        return back()->with('status', Copy::text('messages.sites.environments.actions.environment-status-refreshed'));
    }

    /**
     * Run a lifecycle operation with a durable reservation for uncertain results.
     *
     * @param  Request  $request  The requested action.
     * @param  SiteEnvironmentOperations  $operations  The worker operations service.
     * @return RedirectResponse|JsonResponse The operation result.
     */
    public function lifecycle(Request $request, SiteEnvironmentOperations $operations): RedirectResponse|JsonResponse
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
        $worker = $operations->workerForIndividual($environment);
        $revision = DB::transaction(function () use ($environment, $operations, $data): int {
            $current = SiteEnvironment::lockForUpdate()->findOrFail($environment->id);
            $operations->assertSnapshot($current, $environment);
            $current->update(['worker_action_pending' => $data['action'], 'status_revision' => $current->status_revision + 1]);

            return $current->status_revision;
        });
        OperationTelemetry::lifecycle('requested', $data['action'], $environment->site_id, $environment->id, $environment->worker_connection_id);
        try {
            $result = $worker->operateSite($environment->worker_site_slug, $data['action']);
            $expected = $environment->status === 'failed' && $data['action'] !== 'start'
                ? 'failed' : ['start' => 'ready', 'stop' => 'stopped', 'remove' => 'removed'][$data['action']];
            if ($result['port'] !== $environment->port || $result['url'] !== $environment->url || $result['status'] !== $expected) {
                throw new RuntimeException(Copy::text('messages.sites.environments.actions.the-worker-returned-an-unexpected-environment-state'));
            }
        } catch (WorkerCapacityRejected $exception) {
            OperationTelemetry::lifecycle('failed', $data['action'], $environment->site_id, $environment->id, $environment->worker_connection_id);
            DB::transaction(function () use ($environment, $revision, $data): void {
                $this->clearRejectedResourceAction($environment, $revision, $data['action']);
                app(AlertEvents::class)->lifecycle($environment, $data['action'], false, (string) $revision);
            });

            return $this->mutationError($request, ['resources' => $exception->getMessage()]);
        } catch (RuntimeException $exception) {
            OperationTelemetry::lifecycle('failed', $data['action'], $environment->site_id, $environment->id, $environment->worker_connection_id);
            app(AlertEvents::class)->lifecycle($environment, $data['action'], false, (string) $revision);
            report($exception);

            return $this->mutationError($request, ['worker' => Copy::text('messages.sites.environments.actions.the-operation-could-not-be-confirmed-its')]);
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
            app(AlertEvents::class)->lifecycle($current, $data['action'], true, (string) $revision);
        });
        OperationTelemetry::lifecycle('succeeded', $data['action'], $environment->site_id, $environment->id, $environment->worker_connection_id);

        return $this->mutationSuccess($request, Copy::text('messages.sites.environments.actions.worker-lifecycle-operation-confirmed-public-routing-was'), data: ApiResources::environment($environment->fresh()));
    }

    /**
     * Show live capacity for resizing an authorized stopped environment.
     *
     * @param  Request  $request  Scoped environment request.
     * @param  SiteEnvironmentOperations  $operations  Worker authorization and mutation guards.
     * @return JsonResponse Credited capacity or an explicit unavailable response.
     */
    public function resourceCapacity(Request $request, SiteEnvironmentOperations $operations): JsonResponse
    {
        $environment = $this->environment($request);
        $operations->assertSyncIdle($environment->site);
        $operations->assertIdle($environment);
        abort_unless($environment->status === 'stopped' && ResourceAllocations::valid($environment->resource_allocation, $environment->name), 409);
        try {
            $budget = ResourceAllocations::editCapacity($operations->workerForIndividual($environment), $environment->resource_allocation, $environment->worker_site_slug);
        } catch (RuntimeException $exception) {
            report($exception);

            return response()->json(['message' => $exception->getMessage()], 409)->header('Cache-Control', 'no-store');
        }
        $capacity = ResourcePlans::publicStatus($budget['capacity']);
        foreach (['cpu_millis', 'memory_mb'] as $unit) {
            $capacity['remaining'][$unit] += $budget['credit'][$unit];
        }
        $capacity['disk_remaining_mb'] += $budget['credit']['disk_mb'];

        $profiles = [];
        foreach (ResourcePlans::profiles() as $name => $plan) {
            $profiles[$name] = $plan[$environment->name];
        }

        return response()->json(['capacity' => $capacity, 'profiles' => $profiles])->header('Cache-Control', 'no-store');
    }

    /**
     * Preview sizes for a new environment on its site's existing worker.
     *
     * @param  Request  $request  Scoped site and requested environment.
     * @param  SiteEnvironmentOperations  $operations  Worker and mutation guards.
     * @return JsonResponse Capacity and selectable sizes.
     */
    public function creationCapacity(Request $request, SiteEnvironmentOperations $operations): JsonResponse
    {
        $site = $this->site($request);
        $operations->assertSyncIdle($site);
        $data = $request->validate(['name' => ['required', 'in:development,staging,production'],
            'worker_connection_id' => ['nullable', 'integer', 'min:1']]);
        $root = $site->rootEnvironment;
        abort_unless($root && $root->status === 'ready', 409);
        $operations->assertIdle($root);
        abort_if($site->environments()->where('name', $data['name'])->exists(), 409);
        $workerId = (int) ($data['worker_connection_id'] ?? $root->worker_connection_id);
        $remote = $workerId !== $root->worker_connection_id;
        $hasGroup = $remote && $site->environments->contains('worker_connection_id', $workerId);
        if ($remote) {
            abort_unless($site->organization_id !== null
                && $site->organization->workerAssignments()->where('worker_connection_id', $workerId)->exists(), 404);
            $worker = AerisWorker::forConnection(WorkerConnection::findOrFail($workerId));
            try {
                $operations->workerForIndividual($root)->checkThemeSeedSupport();
                $worker->checkThemeSeedSupport(group: $hasGroup);
            } catch (RuntimeException $exception) {
                report($exception);
                throw ValidationException::withMessages(['worker' => $exception->getMessage()]);
            }
        } else {
            $worker = $operations->workerFor($root);
        }
        $status = ResourcePlans::status($worker);
        if ($request->attributes->get(ApiToken::class) instanceof ApiToken) {
            return response()->json([
                'capacity' => ResourcePlans::publicStatus($status),
                'sizes' => EnvironmentSizes::withCapacity($data['name'], $status),
            ])->header('Cache-Control', 'no-store');
        }
        $profiles = [];
        foreach (ResourcePlans::profiles() as $name => $plan) {
            $profiles[$name] = $plan[$data['name']];
        }

        return response()->json(['capacity' => ResourcePlans::publicStatus($status), 'profiles' => $profiles])
            ->header('Cache-Control', 'no-store');
    }

    /**
     * Update stopped-environment limits while retaining a fence on uncertainty.
     *
     * @param  Request  $request  The requested per-service and disk limits.
     * @param  SiteEnvironmentOperations  $operations  Worker and lifecycle guards.
     * @return RedirectResponse Confirmed update or retained uncertainty.
     */
    public function resources(Request $request, SiteEnvironmentOperations $operations): RedirectResponse
    {
        $environment = $this->environment($request);
        $operations->assertSyncIdle($environment->site);
        $operations->assertIdle($environment);
        abort_unless($environment->status === 'stopped', 409);
        $old = $environment->resource_allocation;
        abort_unless(ResourceAllocations::valid($old, $environment->name), 409);
        $allocation = ResourceAllocations::fromInput($request->all(), $environment->name);
        $worker = $operations->workerForIndividual($environment);
        $budget = ResourceAllocations::editCapacity($worker, $old, $environment->worker_site_slug);
        ResourceAllocations::checkEdit($worker, $old, $allocation, $budget['credit'], $budget['capacity']);
        $revision = DB::transaction(function () use ($environment, $operations): int {
            $current = SiteEnvironment::lockForUpdate()->findOrFail($environment->id);
            $operations->assertSnapshot($current, $environment);
            $current->update(['worker_action_pending' => 'resources', 'status_revision' => $current->status_revision + 1]);

            return $current->status_revision;
        });
        try {
            $result = $worker->updateResources($environment->worker_site_slug, $allocation);
            if ($result['port'] !== $environment->port || $result['url'] !== $environment->url
                || $result['status'] !== 'stopped') {
                throw new RuntimeException('The worker returned an unexpected environment state.');
            }
        } catch (WorkerCapacityRejected $exception) {
            $this->clearRejectedResourceAction($environment, $revision, 'resources');

            return back()->withErrors(['resources' => $exception->getMessage()]);
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['worker' => 'The resource update was not confirmed. Inspect and reconcile the worker before retrying.']);
        }
        DB::transaction(function () use ($environment, $revision, $allocation, $result): void {
            $current = SiteEnvironment::lockForUpdate()->findOrFail($environment->id);
            abort_unless($current->status_revision === $revision && $current->worker_action_pending === 'resources'
                && $current->worker_site_slug === $environment->worker_site_slug
                && $current->worker_connection_id === $environment->worker_connection_id, 409);
            $current->update(['worker_action_pending' => null, 'resource_allocation' => $allocation,
                'status' => $result['status'], 'status_revision' => $revision + 1]);
            $this->saveResourcePlanAllocation($current, $allocation);
        });

        return back()->with('status', 'Resource limits updated. They take effect when the environment starts.');
    }

    /**
     * Merge confirmed limits without overwriting concurrent edits to another environment.
     *
     * @param  SiteEnvironment  $environment  Environment locked by the current transaction.
     * @param  array<string, mixed>  $allocation  Worker-confirmed allocation.
     * @return void
     */
    private function saveResourcePlanAllocation(SiteEnvironment $environment, array $allocation): void
    {
        $site = Site::lockForUpdate()->findOrFail($environment->site_id);
        $plan = $site->resource_plan;
        if ($plan !== null) {
            $plan[$environment->name] = $allocation;
            $site->update(['resource_plan' => $plan]);
        }
    }

    /**
     * Release only the portal action that the worker rejected before mutation.
     *
     * @param  SiteEnvironment  $environment  Authorized pre-action snapshot.
     * @param  int  $revision  Revision reserved for the rejected action.
     * @param  string  $action  Expected pending action.
     * @return void
     */
    private function clearRejectedResourceAction(SiteEnvironment $environment, int $revision, string $action): void
    {
        DB::transaction(function () use ($environment, $revision, $action): void {
            $current = SiteEnvironment::lockForUpdate()->findOrFail($environment->id);
            abort_unless($current->status_revision === $revision && $current->worker_action_pending === $action
                && $current->worker_site_slug === $environment->worker_site_slug
                && $current->worker_connection_id === $environment->worker_connection_id, 409);
            $current->update(['worker_action_pending' => null, 'status_revision' => $revision + 1]);
        });
    }

    /**
     * Delete a child environment after cleaning up its managed routing.
     *
     * @param  Request  $request  The site or worker identifier confirmation.
     * @param  SiteEnvironmentOperations  $operations  The worker operations service.
     * @return RedirectResponse|JsonResponse The confirmed or uncertain deletion result.
     */
    public function destroy(Request $request, SiteEnvironmentOperations $operations): RedirectResponse|JsonResponse
    {
        $environment = $this->environment($request);
        $operations->assertSyncIdle($environment->site);
        abort_if($environment->id === $environment->site->rootEnvironment?->id, 409, Copy::text('messages.shared.guards.use-the-site-deletion-action-after-removing'));
        $operations->assertIdle($environment);
        abort_unless(in_array($environment->status, ['ready', 'failed', 'stopped', 'removed', 'purge_failed'], true), 409);
        $data = $request->validate(['confirmation' => ['required', 'string']]);
        $confirmations = [$environment->worker_site_slug];
        if (! in_array($data['confirmation'], $confirmations, true)) {
            throw ValidationException::withMessages(['confirmation' => Copy::text('messages.sites.environments.actions.enter-the-requested-name-to-confirm-deletion')]);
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

            return $this->mutationError($request, ['worker' => Copy::text('messages.sites.environments.actions.environment-deletion-was-not-confirmed-its-reservation')]);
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

            return $this->mutationError($request, ['sync_templates' => Copy::text('messages.sites.environments.actions.the-environment-was-deleted-reapply-managed-configuration')], $this->pageData($request, $environment->site)['recordUrl']);
        }

        return $this->mutationSuccess($request, Copy::text('messages.sites.environments.actions.environment-deleted'), $this->pageData($request, $environment->site)['recordUrl']);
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
        $environment = $this->environment($request);
        abort_if(DemoRequest::where('site_id', $environment->site_id)->exists(), 409,
            Copy::text('messages.shared.guards.use-the-site-operation-controls-this-operation'));
        if (Site::whereKey($environment->site_id)->whereNotNull('emergency_stop_requested_at')->exists()) {
            throw ValidationException::withMessages(['emergency_stop' => 'Emergency stop inspection is required before releasing this operation.'])->status(409);
        }
        $data = $request->validate(['confirmation' => ['required', 'string'], 'inspected' => ['accepted']]);
        abort_if(str_starts_with($environment->worker_action_pending ?? '', 'recovery:') || str_starts_with($environment->worker_action_pending ?? '', 'sync:')
            || str_starts_with($environment->worker_action_pending ?? '', 'cleanup:')
            || str_starts_with($environment->worker_action_pending ?? '', 'demo:')
            || str_starts_with($environment->worker_action_pending ?? '', 'runtime:'), 409, Copy::text('messages.shared.guards.use-the-site-operation-controls-this-operation'));
        abort_unless($data['confirmation'] === $environment->worker_site_slug, 422);
        abort_unless(! $environment->worker_claim_confirmed || $environment->worker_action_pending || $environment->worker_deletion_pending, 409);
        $root = $environment->site->rootEnvironment;
        abort_unless($root, 409);
        try {
            $worker = $root->worker_connection_id === $environment->worker_connection_id
                ? $operations->workerFor($root) : $operations->workerForIndividual($environment);
            $result = collect($worker->sites())->firstWhere('slug', $environment->worker_site_slug);
            $remove = $result === null;
            if ($remove) {
                if (($environment->id === $root->id && (! $environment->worker_deletion_pending || $environment->site->environments()->count() !== 1))
                    || CloudflareRoute::where('site_environment_id', $environment->id)->exists()
                    || ($environment->id === $root->id && $environment->site->organizationDomain?->cloudflareHostname()->exists())) {
                    throw new RuntimeException(Copy::text('messages.sites.environments.actions.only-a-missing-child-or-the-last'));
                }
            } elseif (! $environment->worker_claim_confirmed || $result['port'] !== $environment->port
                || $result['url'] !== $environment->url
                || ! in_array($result['status'], ['ready', 'stopped', 'removed', 'failed', 'purge_failed'], true)) {
                throw new RuntimeException(Copy::text('messages.sites.environments.actions.worker-ownership-address-port-or-stable-state'));
            }
            if ($result !== null && $environment->worker_action_pending === 'resources'
                && ! ResourceAllocations::valid($result['resources'] ?? null, $environment->name)) {
                throw new RuntimeException('The worker did not confirm valid environment resource limits. This operation remains blocked.');
            }
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['recovery' => $exception->getMessage()]);
        }
        DB::transaction(function () use ($environment, $result, $remove, $root): void {
            $site = Site::lockForUpdate()->findOrFail($environment->site_id);
            abort_if($site->emergency_stop_requested_at !== null, 409);
            abort_if(DemoRequest::where('site_id', $site->id)->exists(), 409);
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
                if ($current->worker_action_pending === 'resources') {
                    abort_unless(ResourceAllocations::valid($result['resources'] ?? null, $current->name), 409);
                    $current->resource_allocation = $result['resources'];
                    $this->saveResourcePlanAllocation($current, $result['resources']);
                }
                $current->update(['worker_action_pending' => null, 'worker_deletion_pending' => false,
                    'pending_url' => null, 'status' => $result['status'], 'error' => $result['error'],
                    'status_revision' => $current->status_revision + 1]);
            }
            $environment->site->forceFill(['sync_applied_at' => null,
                'sync_error' => Copy::text('messages.sites.environments.actions.an-inspected-worker-operation-was-reconciled-reapply')])->saveOrFail();
        });

        $response = $remove && $environment->id === $root->id
            ? redirect()->route($request->route('organization') !== null ? 'organizations.show' : 'sites.local',
                $request->route('organization') !== null ? ['organization' => $request->route('organization')] : [])
            : back();

        return $response->with('status', $remove
            ? Copy::text('messages.sites.environments.actions.the-worker-confirmed-absence-the-inspected-reservation')
            : Copy::text('messages.sites.environments.actions.the-inspected-operation-was-cleared-using-verified'));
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
        $environment = $this->environment($request);
        abort_if(str_starts_with($environment->worker_action_pending ?? '', 'recovery:'), 409, Copy::text('messages.shared.guards.wait-for-the-site-restore-or-move-to-finish'));
        $route = CloudflareRoute::where('site_environment_id', $environment->id)->where('kind', 'site')->firstOrFail();
        try {
            $routing->reconcile($route);
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['routing' => $exception->getMessage()]);
        }

        return back()->with('status', Copy::text('messages.sites.environments.actions.site-routing-repaired-public-reachability-was-not'));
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
        $environment = $this->environment($request);
        $data = $request->validate(['confirmation' => ['required', 'string']]);
        $route = CloudflareRoute::where('site_environment_id', $environment->id)->where('kind', 'site')->firstOrFail();
        try {
            $routing->remove($route, $data['confirmation']);
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['routing' => $exception->getMessage()]);
        }

        return back()->with('status', Copy::text('messages.sites.environments.actions.owned-vanity-dns-and-ingress-removed-wordpress'));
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
        abort_unless(in_array($request->user('web')?->role, [PortalRole::SuperAdmin, PortalRole::OrganizationManager], true), 403);
        $environment = $this->environment($request);
        try {
            $keys->ensure($environment, false, true);
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['ssh' => $exception->getMessage()]);
        }

        return back()->with('status', Copy::text('messages.sites.environments.actions.portal-ssh-key-rotated-ssh-enable-disable'));
    }

    /**
     * Queue a scoped sync only after explicit production confirmation.
     *
     * @param  Request  $request  The source, destination and acknowledgements.
     * @param  SiteEnvironmentSync  $sync  The asynchronous synchronization service.
     * @return RedirectResponse|JsonResponse The durable operation acknowledgement.
     */
    public function syncRun(Request $request, SiteEnvironmentSync $sync): RedirectResponse|JsonResponse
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
            throw ValidationException::withMessages(['production_confirmation' => Copy::text('messages.sites.environments.actions.type-production-to-approve-writing-to-production')]);
        }
        try {
            $run = $sync->queue($site, $data['source'], $data['destination'], $data['selection'] + ['tables' => []]);
        } catch (RuntimeException $exception) {
            report($exception);

            if ($request->attributes->get(ApiToken::class) instanceof ApiToken) {
                return $this->mutationError($request, ['sync' => $exception->getMessage()]);
            }

            return back()->withInput()->withErrors(['sync' => $exception->getMessage()]);
        }

        return $this->mutationSuccess($request, Copy::text('messages.sites.environments.actions.synchronization-queued-we-will-save-a-destination'),
            data: ApiResources::sync($run), status: 202);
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
            ->whereIn('state', ['succeeded', 'cancelled'])
            ->where(fn ($query) => $query->whereNull('safety_backup_id')->orWhereNotIn('safety_backup_id',
                SiteBackup::where('worker_cleanup_pending', true)->select('id')))
            ->delete();

        return redirect($this->pageData($request, $site)['recordUrl'].'#environment-sync')
            ->with('status', Copy::text('messages.shared.runtime.sync-history-cleared', ['count' => $count]));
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
        abort_unless($environment->status === 'ready', 409, Copy::text('messages.shared.guards.start-the-source-environment-before-loading-its'));
        try {
            $worker = $operations->workerForIndividual($environment);
            $worker->checkSelectiveSyncSupport();

            return response()->json(['tables' => $worker->databaseTables($environment->worker_site_slug)]);
        } catch (RuntimeException $exception) {
            report($exception);

            return response()->json(['message' => $exception->getMessage()], 502);
        }
    }

    /**
     * Inspect an existing operation or retry only restoration of temporary SSH.
     *
     * @param  Request  $request  The scoped operation and optional restoration approval.
     * @param  SiteEnvironmentSync  $sync  The native operation gateway.
     * @return RedirectResponse|JsonResponse The confirmed result or retained uncertainty.
     */
    public function reconcileSync(Request $request, SiteEnvironmentSync $sync): RedirectResponse|JsonResponse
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

            return $this->mutationError($request, ['sync' => $exception->getMessage()]);
        }

        return $this->mutationSuccess($request, $resume
            ? Copy::text('messages.sites.environments.actions.monitoring-resumed-for-the-original-synchronization-request')
            : Copy::text('messages.sites.environments.actions.worker-operation-reconciled-without-repeating-synchronization'),
            data: ApiResources::sync($run->fresh()));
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
        $site = $this->site($request);
        $request->validate(['inspected' => ['accepted'], 'confirmation' => ['required', 'in:'.$site->slug]]);
        $run = SiteSyncRun::where('site_id', $site->id)->findOrFail($request->route('run'));
        try {
            $sync->release($run);
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['sync' => $exception->getMessage()]);
        }

        return back()->with('status', Copy::text('messages.sites.environments.actions.the-inspected-synchronization-was-released-no-content'));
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
                    throw ValidationException::withMessages(['sync_templates' => Copy::text('messages.sites.environments.actions.resolve-the-active-sync-before-changing-its')]);
                }
                $data = $request->validate(['sync_templates' => ['required', 'string', 'json', 'max:32768']]);
                $templates = json_decode($data['sync_templates'], true, flags: JSON_THROW_ON_ERROR);
                if (! is_array($templates) || $templates === [] || array_is_list($templates)) {
                    throw ValidationException::withMessages(['sync_templates' => Copy::text('messages.sites.environments.actions.enter-an-object-of-named-synchronization-policies')]);
                }
                foreach ($templates as $pair => $policy) {
                    $ends = explode('_to_', $pair);
                    if (! preg_match('/\A(?:default|(?:development|staging|production)_to_(?:development|staging|production))\z/', $pair)
                        || (count($ends) === 2 && $ends[0] === $ends[1])
                        || ! is_array($policy) || array_diff(array_keys($policy), ['theme', 'files', 'tables', 'options', 'plugins', 'uploads'])) {
                        throw ValidationException::withMessages(['sync_templates' => Copy::text('messages.sites.environments.actions.use-valid-environment-pairs-and-theme-files')]);
                    }
                    foreach ($policy as $key => $rule) {
                        if (in_array($key, ['theme', 'files', 'plugins', 'uploads'], true)) {
                            if (is_bool($rule)) {
                                continue;
                            }
                            if (! is_array($rule) || array_diff(array_keys($rule), ['include', 'exclude'])) {
                                throw ValidationException::withMessages(['sync_templates' => Copy::text('messages.sites.environments.actions.file-rules-must-be-booleans-or-include')]);
                            }
                            foreach ($rule as $patterns) {
                                if (! is_array($patterns) || ! array_is_list($patterns)
                                    || array_filter($patterns, fn ($pattern) => ! is_string($pattern) || $pattern === '' || strlen($pattern) > 512
                                        || str_starts_with($pattern, '/') || str_contains($pattern, '..') || preg_match('/[\x00-\x1f\x7f]/', $pattern))) {
                                    throw ValidationException::withMessages(['sync_templates' => Copy::text('messages.sites.environments.actions.use-safe-relative-file-patterns-without-parent')]);
                                }
                            }
                        } elseif ($key === 'tables') {
                            if (! is_array($rule)) {
                                throw ValidationException::withMessages(['sync_templates' => Copy::text('messages.sites.environments.actions.tables-must-map-unprefixed-table-names-to')]);
                            }
                            foreach ($rule as $table => $selected) {
                                if (! preg_match('/\A[a-zA-Z0-9_]+\z/', (string) $table) || ! is_bool($selected)) {
                                    throw ValidationException::withMessages(['sync_templates' => Copy::text('messages.sites.environments.actions.use-unprefixed-table-names-and-boolean-selections')]);
                                }
                            }
                        } elseif (! is_array($rule) || ! array_is_list($rule)
                            || array_filter($rule, fn ($option) => ! is_string($option) || ! preg_match('/\A[a-zA-Z0-9_-]+\z/', $option))) {
                            throw ValidationException::withMessages(['sync_templates' => Copy::text('messages.sites.environments.actions.options-must-be-a-list-of-option')]);
                        }
                    }
                }
                $root = $site->rootEnvironment()->firstOrFail();
                if ($site->environments()->where('worker_connection_id', '!=', $root->worker_connection_id)->exists()) {
                    throw ValidationException::withMessages(['sync_templates' => Copy::text('messages.sites.environments.actions.distributed-native-sync')]);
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
                if ($result === null) {
                    return back()->withInput($request->only('sync_templates'))
                        ->withErrors(['sync_templates' => Copy::text('messages.sites.environments.actions.distributed-native-sync')]);
                }

                return back()->with('status', $result['pending'] === []
                    ? Copy::text('messages.sites.environments.actions.managed-configuration-applied-no-site-data-was')
                    : Copy::text('messages.shared.runtime.sync-policy-pending', ['environments' => implode(', ', $result['pending'])]));
            });
        } catch (LockTimeoutException $exception) {
            report($exception);

            return back()->withInput($request->only('sync_templates'))
                ->with('sync_policy_error', 'Another site automation operation is running. Please retry.')
                ->withErrors(['sync_templates' => Copy::text('messages.sites.environments.actions.another-site-automation-operation-is-running-please')]);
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
            throw ValidationException::withMessages(['public_url' => Copy::text('pages.sites.show.environment-card.address-picker.unavailable')]);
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
                    throw ValidationException::withMessages(['public_url' => Copy::text('pages.sites.show.environment-card.address-picker.unavailable')]);
                }
                if (! isset($operations->managedAddressOptions($current)[$data['public_url']])) {
                    $existing = $available->cloudflareHostname;
                    if (($data['action'] ?? 'prepare') === 'check' || $existing?->site_environment_id === $current->id) {
                        throw ValidationException::withMessages(['public_url' => Copy::text('pages.sites.show.environment-card.address-picker.setup-mismatch')]);
                    }
                    if ($existing !== null) {
                        if ((int) ($data['replace_setup'] ?? 0) !== $existing->id) {
                            throw ValidationException::withMessages(['replace_setup' => Copy::text('pages.sites.show.environment-card.address-picker.replace-required')]);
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
                return $this->domainSetupResponse($environment, $domain, $operations, Copy::text('pages.sites.show.environment-card.address-picker.busy'));
            }

            return back()->withErrors(['domain' => Copy::text('pages.sites.show.environment-card.address-picker.busy')]);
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
            ->with('status', Copy::text('pages.sites.show.environment-card.address-picker.prepared'));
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
            'html' => $prepared ? view('aeris::integrations.cloudflare.domain-connection', ['domain' => $domain])->render() : '',
            'message' => $error ?? Copy::text('pages.sites.show.environment-card.address-picker.'.($ready ? 'ready' : 'prepared')),
        ], $error === null ? 200 : 422)->header('Cache-Control', 'no-store');
    }

    /**
     * Change an address after hostname confirmation and automated readiness checks.
     *
     * @param  Request  $request  The new origin and confirmation.
     * @param  SiteEnvironmentOperations  $operations  The worker operations service.
     * @return RedirectResponse|JsonResponse The confirmed or uncertain cutover result.
     */
    public function changeAddress(Request $request, SiteEnvironmentOperations $operations): RedirectResponse|JsonResponse
    {
        $environment = $this->environment($request);
        $operations->assertSyncIdle($environment->site);
        $data = $request->validate([
            'expected_url' => ['required', 'string'],
            'public_url' => ['required', 'string', 'max:261'],
            'confirmation' => ['required', 'string'],
        ]);
        if ($data['public_url'] === $environment->url) {
            throw ValidationException::withMessages(['public_url' => Copy::text('pages.sites.show.environment-card.address-picker.already-current')]);
        }
        if (! $operations->canChangeAddress($environment->site)) {
            throw ValidationException::withMessages(['public_url' => Copy::text('messages.sites.environments.actions.enable-automatic-cloudflare-routing-and-verify-an')]);
        }
        $options = $operations->managedAddressOptions($environment);
        if (! isset($options[$data['public_url']])) {
            throw ValidationException::withMessages(['public_url' => Copy::text('messages.sites.environments.actions.choose-a-configured-address-for-this-environment')]);
        }
        if ($options[$data['public_url']] === 'custom') {
            if (! isset($operations->managedAddressOptions($environment, true)[$data['public_url']])) {
                throw ValidationException::withMessages(['public_url' => Copy::text('pages.sites.show.environment-card.address-picker.not-ready')]);
            }
            $domain = $environment->site->organization->domains()->where('hostname', parse_url($data['public_url'], PHP_URL_HOST))->firstOrFail();
            try {
                $connection = app(CloudflareHostnameManager::class)->check($domain);
            } catch (RuntimeException $exception) {
                report($exception);

                return $this->mutationError($request, ['public_url' => $exception->getMessage()]);
            }
            if (! $connection->readyForUse()) {
                throw ValidationException::withMessages(['public_url' => Copy::text('pages.sites.show.environment-card.address-picker.not-ready')]);
            }
        }
        try {
            $url = $this->address($environment->site, $data['public_url'], $environment->id, ($options[$data['public_url']] ?? null) === 'vanity');
        } catch (RuntimeException $exception) {
            report($exception);

            return $this->mutationError($request, ['public_url' => $exception->getMessage()]);
        }
        if ($data['confirmation'] !== parse_url($url, PHP_URL_HOST)) {
            throw ValidationException::withMessages(['confirmation' => Copy::text('messages.sites.environments.actions.type-the-new-hostname-to-confirm-the')]);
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
                throw ValidationException::withMessages(['public_url' => Copy::text('messages.sites.environments.actions.this-address-is-no-longer-configured-for')]);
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
                throw new RuntimeException(Copy::text('messages.sites.environments.actions.the-worker-returned-a-different-port-after'));
            }
        } catch (RuntimeException $exception) {
            report($exception);

            return $this->mutationError($request, ['address' => Copy::text('messages.sites.environments.actions.the-address-change-could-not-be-confirmed')]);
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

                return $this->mutationError($request, ['sync_templates' => Copy::text('messages.sites.environments.actions.the-address-was-updated-but-managed-synchronization')]);
            }
        }

        return $this->mutationSuccess($request, Copy::text('messages.sites.environments.actions.wordpress-address-and-stored-content-references-updated'), data: ApiResources::environment($environment->fresh()));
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
                throw new RuntimeException(Copy::text('messages.sites.environments.actions.the-worker-has-not-confirmed-the-new'));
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

                return back()->withErrors(['sync_templates' => Copy::text('messages.sites.environments.actions.the-address-change-was-confirmed-reapply-managed')]);
            }
        }

        return back()->with('status', Copy::text('messages.sites.environments.actions.the-worker-confirmed-the-new-address-the'));
    }

    /**
     * Authorize the correct realm and constrain the site to its route organization.
     *
     * @param  Request  $request  The scoped route.
     * @return Site The authorized logical site.
     */
    private function site(Request $request): Site
    {
        $token = $request->attributes->get(ApiToken::class);
        if ($token instanceof ApiToken) {
            return $token->sitesQuery()->with('environments', 'rootEnvironment')->findOrFail($request->route('site'));
        }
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
            throw ValidationException::withMessages(['public_url' => Copy::text('messages.sites.environments.actions.enter-an-https-origin-without-a-port')]);
        }
        if (SiteEnvironment::where('url', $url)->when($environmentId !== null, fn ($query) => $query->whereKeyNot($environmentId))->exists()
            || SiteEnvironment::where('pending_url', $url)->when($environmentId !== null, fn ($query) => $query->whereKeyNot($environmentId))->exists()) {
            throw ValidationException::withMessages(['public_url' => Copy::text('messages.sites.environments.actions.another-environment-already-uses-or-is-switching')]);
        }
        if ($site->organization_id !== null && ! $managedVanity) {
            $host = parse_url($url, PHP_URL_HOST);
            $domain = $site->organization->domains()->whereNotNull('verified_at')->whereColumn('verified_hostname', 'hostname')->get()
                ->first(fn ($claim) => $host === $claim->hostname || str_ends_with($host, '.'.$claim->hostname));
            if ($domain === null) {
                throw ValidationException::withMessages(['public_url' => Copy::text('messages.sites.environments.actions.verify-this-domain-or-its-parent-domain')]);
            }
            $records = app(DomainDns::class)->txtRecords('_aeris-verification.'.$domain->hostname);
            if (! in_array('aeris-domain-verification='.$domain->verification_token, $records, true)) {
                throw ValidationException::withMessages(['public_url' => Copy::text('messages.sites.environments.actions.the-verified-domain-txt-ownership-challenge-must')]);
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
        return $request->route('organization') !== null ? 'organizations.sites.environments' : 'sites.environments';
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
