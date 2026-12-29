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
use MM\Aeris\Applications\ApplicationRegistry;
use MM\Aeris\Applications\Capability;
use MM\Aeris\Applications\Meros\Exceptions\ThemeEditingOpen;
use MM\Aeris\Applications\Meros\Services\SiteThemeSeeds;
use MM\Aeris\Backups\Models\SiteBackup;
use MM\Aeris\Backups\Services\SiteBackups;
use MM\Aeris\CustomerPortal\Models\PortalSshKey;
use MM\Aeris\CustomerPortal\Services\CustomerAccess;
use MM\Aeris\CustomerPortal\Services\CustomerBillingGate;
use MM\Aeris\CustomerPortal\Services\CustomerDomainEntitlements;
use MM\Aeris\CustomerPortal\Services\CustomerSsh;
use MM\Aeris\Demos\Models\DemoRequest;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Features\Features;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Integrations\Cloudflare\Exceptions\CloudflareHostnameConflict;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareHostname;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareRoute;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareSSHHostname;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareEditorAccess;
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
use MM\Aeris\Sites\Services\EnvironmentIssues;
use MM\Aeris\Sites\Services\EnvironmentSizes;
use MM\Aeris\Sites\Services\EnvironmentUptime;
use MM\Aeris\Sites\Services\IssueActions;
use MM\Aeris\Sites\Services\ResourceAllocations;
use MM\Aeris\Sites\Services\ResourcePlans;
use MM\Aeris\Sites\Services\SiteEnvironmentOperations;
use MM\Aeris\Sites\Services\SiteEnvironmentSync;
use MM\Aeris\Sites\Services\SiteRecoveries;
use MM\Aeris\Sites\Support\SiteUrl;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\Models;
use MM\Aeris\Support\Problems\OperationProblems;
use MM\Aeris\Workers\Exceptions\WorkerCapacityRejected;
use MM\Aeris\Workers\Exceptions\WorkerRejected;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Services\AerisWorker;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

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
        $cloudflareEnabled = app(CloudflareEditorAccess::class)->enabled($environment);
        try {
            $status = app(SiteEnvironmentOperations::class)->workerForIndividual($environment)->themeEditor($environment->worker_site_slug, $environment->site->editorWorkspacePath());
        } catch (RuntimeException $exception) {
            report($exception);
            $editorError = $exception->getMessage();
        }

        return view('aeris::environments.editor', $this->pageData($request, $environment->site) + [
            'environment' => $environment, 'editor' => $status, 'editorError' => $editorError,
            'cloudflareEnabled' => $cloudflareEnabled, 'sshAllowed' => $this->sshAllowed($request, $environment),
            'browserRouteConfigured' => CloudflareRoute::where('site_environment_id', $environment->id)->where('kind', 'editor')->exists(),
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
            $status = app(SiteEnvironmentOperations::class)->workerForIndividual($environment)->themeEditor($environment->worker_site_slug, $environment->site->editorWorkspacePath());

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
            $origin = app(CloudflareEditorAccess::class)->browser($environment, $worker);
            $status = $worker->themeEditor($environment->worker_site_slug, $environment->site->editorWorkspacePath());
            if (! $status['browser_available']) {
                throw new RuntimeException(Copy::text('messages.sites.environments.actions.browser-editing-is-not-configured-on-this'));
            }
            if (in_array($status['state'], ['stopped', 'ready'], true)) {
                $status = $worker->themeEditor($environment->worker_site_slug, $environment->site->editorWorkspacePath(), 'start');
            }
            if ($status['state'] === 'failed') {
                throw new RuntimeException(Copy::text('messages.sites.environments.actions.theme-editing-could-not-be-prepared-close-the-editor-before-trying-again'));
            }

            $handoff = $status['state'] === 'starting' ? null : $worker->themeEditorBrowser($environment->worker_site_slug);
            if ($handoff !== null && (parse_url($handoff['url'], PHP_URL_SCHEME) !== 'https'
                || parse_url($handoff['url'], PHP_URL_HOST) !== parse_url($origin, PHP_URL_HOST)
                || parse_url($handoff['url'], PHP_URL_PORT) !== null)) {
                throw new RuntimeException('The browser editor did not return the configured tunnel hostname.');
            }

            return response()->view('aeris::environments.editor-opening', $data + [
                'handoff' => $handoff,
            ])->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer')
                ->header('Content-Security-Policy', "frame-ancestors 'none'");
        } catch (RuntimeException $exception) {
            report($exception);

            return redirect(route($this->prefix($request).'.theme.edit', $this->parameters($request, $environment->site) + ['environment' => $environment->id]))
                ->withErrors(['theme_editor' => $exception->getMessage()]);
        }
    }

    /**
     * Show per-environment SSH access, connection details and key management.
     *
     * @param  Request  $request  Authorized environment.
     * @return View The SSH access page.
     */
    public function showSSH(Request $request): View
    {
        $environment = $this->sshEnvironment($request, false);
        $ssh = null;
        $sshError = null;
        try {
            $ssh = app(SiteEnvironmentOperations::class)->workerForIndividual($environment)
                ->developmentSSH($environment->worker_site_slug, $environment->site->hostedApplication());
        } catch (RuntimeException $exception) {
            report($exception);
            $sshError = $exception->getMessage();
        }
        $customer = $request->routeIs('customer.*') ? $request->user('customer') : null;
        $keys = $customer !== null
            ? (PortalSshKey::where('site_environment_id', $environment->id)->where('portal_user_id', $customer->id)->value('public_keys') ?? [])
            : ($environment->ssh_public_keys ?? []);

        return view('aeris::environments.ssh', $this->pageData($request, $environment->site) + [
            'environment' => $environment, 'ssh' => $ssh, 'sshError' => $sshError, 'publicKeys' => $keys,
            'environmentLabel' => config('aeris-copy.pages.sites.show.environment-card.environment-names.'.$environment->name, ucfirst($environment->name)),
            'sshHostname' => CloudflareSSHHostname::where('site_environment_id', $environment->id)->where('state', 'configured')->value('hostname'),
            'cloudflareEnabled' => app(CloudflareEditorAccess::class)->enabled($environment),
            'canOpen' => $environment->worker_claim_confirmed && ! $environment->worker_action_pending
                && ! $environment->worker_deletion_pending && $environment->displayStatus() === 'ready',
            'connectionAlias' => $this->themeConnectionAlias($environment),
        ]);
    }

    /**
     * Enable native SSH or replace the caller's public keys.
     *
     * Operators manage the environment's operator keys; customers manage only
     * their own keys and may submit none to remove them.
     *
     * @param  Request  $request  Pasted or uploaded human public keys.
     * @return RedirectResponse Confirmed SSH enrollment or visible failure.
     */
    public function updateSSH(Request $request): RedirectResponse
    {
        $customer = $request->routeIs('customer.*') ? $request->user('customer') : null;
        $ssh = app(CustomerSsh::class);
        $keys = $ssh->keys($request, $customer !== null);
        $environment = $this->sshEnvironment($request, $keys !== []);
        if ($keys !== [] && ! app(CloudflareEditorAccess::class)->enabled($environment)) {
            return back()->withErrors(['ssh' => Copy::text('pages.sites.environments.ssh.cloudflare-required')]);
        }
        $ssh->save($environment, $keys, $customer?->id);
        if (! $ssh->reconcile($environment->id, $keys !== [], $customer?->id)) {
            return back()->withErrors(['ssh' => Copy::text('pages.sites.environments.ssh.reconcile-pending')]);
        }

        return back()->with('status', Copy::text('pages.sites.environments.ssh.'.($keys === [] ? 'keys-removed' : 'saved')));
    }

    /**
     * Observe native SSH idle expiry without extending its lifetime.
     *
     * @param  Request  $request  Authorized environment.
     * @return JsonResponse Public idle state or explicit unknown status.
     */
    public function sshStatus(Request $request): JsonResponse
    {
        $environment = $this->sshEnvironment($request, false);
        try {
            $status = app(SiteEnvironmentOperations::class)->workerForIndividual($environment)
                ->developmentSSH($environment->worker_site_slug, $environment->site->hostedApplication());

            return response()->json(['state' => $status['enabled'] && ! $status['interrupted'] ? 'ready' : 'stopped', 'error' => null]
                + array_intersect_key($status, array_flip(['idle_timeout_seconds', 'idle_warning_seconds', 'idle_expires_at'])))
                ->header('Cache-Control', 'no-store');
        } catch (RuntimeException $exception) {
            report($exception);

            return response()->json(['message' => Copy::text('pages.sites.environments.ssh.error')], 502);
        }
    }

    /**
     * Turn native SSH off while retaining saved public keys.
     *
     * @param  Request  $request  Authorized environment.
     * @return RedirectResponse Confirmed shutdown or an explicit uncertain outcome.
     */
    public function disableSSH(Request $request): RedirectResponse
    {
        $environment = $this->sshEnvironment($request, false);
        if (! app(CustomerSsh::class)->disable($environment)) {
            return back()->withErrors(['ssh' => Copy::text('pages.sites.environments.ssh.shutdown-unconfirmed')]);
        }

        return back()->with('status', Copy::text('pages.sites.environments.ssh.closed'));
    }

    /**
     * Download native SSH settings with explicit host-key verification.
     *
     * @param  Request  $request  Authorized configuration or trusted-key download.
     * @return Response|RedirectResponse Public connection file or visible failure.
     */
    public function sshConnectionFile(Request $request): Response|RedirectResponse
    {
        $environment = $this->sshEnvironment($request, false);
        try {
            $ssh = app(SiteEnvironmentOperations::class)->workerForIndividual($environment)
                ->developmentSSH($environment->worker_site_slug, $environment->site->hostedApplication());
        } catch (RuntimeException $exception) {
            report($exception);

            return redirect(route($this->prefix($request).'.ssh.show', $this->parameters($request, $environment->site) + ['environment' => $environment->id]))
                ->withErrors(['ssh' => Copy::text('messages.sites.environments.actions.connection-settings-could-not-be-loaded-please')]);
        }
        abort_unless(app(CloudflareEditorAccess::class)->enabled($environment) && $ssh['enabled'] && ! $ssh['interrupted'], 409);
        $alias = $this->themeConnectionAlias($environment);
        $host = CloudflareSSHHostname::where('site_environment_id', $environment->id)->where('state', 'configured')->value('hostname');
        abort_unless(is_string($host), 409);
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
     * Report whether the caller may manage SSH on an environment.
     *
     * @param  Request  $request  Scoped environment route.
     * @param  SiteEnvironment  $environment  Authorized environment.
     * @return bool Whether SSH management is permitted for this caller.
     */
    private function sshAllowed(Request $request, SiteEnvironment $environment): bool
    {
        return ! $request->routeIs('customer.*') || (bool) $environment->site->organization?->allow_customer_ssh;
    }

    /**
     * Resolve an authorized environment for SSH and fence newly opened access.
     *
     * Development environments use the established capability; other
     * environments require a worker that advertises environment SSH.
     *
     * @param  Request  $request  Scoped environment route.
     * @param  bool  $opening  Whether new SSH access is being prepared.
     * @return SiteEnvironment The authorized environment.
     */
    private function sshEnvironment(Request $request, bool $opening = true): SiteEnvironment
    {
        $environment = $this->environment($request);
        abort_unless($this->sshAllowed($request, $environment), 403);
        abort_unless($environment->worker_connection_id !== null && $environment->worker_site_slug !== null, 404);
        if ($environment->name !== 'development') {
            try {
                $supported = app(SiteEnvironmentOperations::class)->workerForIndividual($environment)->identity()['environment_ssh_supported'];
            } catch (RuntimeException $exception) {
                report($exception);
                $supported = false;
            }
            abort_unless($supported, 409, Copy::text('pages.sites.environments.ssh.worker-update-required'));
        }
        if ($opening) {
            $operations = app(SiteEnvironmentOperations::class);
            $operations->assertSyncIdle($environment->site);
            $operations->assertIdle($environment);
            abort_unless($environment->status === 'ready', 409, Copy::text('pages.sites.environments.ssh.start-first'));
        }

        return $environment;
    }

    /**
     * Close browser sessions and remove their route without disabling native SSH.
     *
     * @param  Request  $request  Authorized development workspace.
     * @return RedirectResponse The confirmed browser closure or visible error.
     */
    public function stopThemeEditor(Request $request): RedirectResponse
    {
        $environment = $this->themeEnvironment($request, false);
        try {
            $status = app(SiteEnvironmentOperations::class)->workerForIndividual($environment)->themeEditor($environment->worker_site_slug, $environment->site->editorWorkspacePath(), 'stop');
            if ($status['state'] !== 'stopped') {
                throw new RuntimeException(Copy::text('messages.sites.environments.actions.the-worker-has-not-confirmed-that-theme'));
            }
            app(CloudflareEditorAccess::class)->closeBrowser($environment);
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
        abort_if($request->routeIs('customer.*') && ! $environment->site->organization?->allow_customer_vscode, 403);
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
        abort_unless(collect($site->entitledEnvironments())->diff($site->environments->pluck('name'))->isNotEmpty(), 409);

        $addressError = null;
        try {
            $addresses = $operations->creationAddresses($site);
        } catch (RuntimeException $exception) {
            report($exception);
            $addressError = $exception->getMessage();
            $addresses = ['vanity' => [], 'custom' => collect()];
        }

        $workers = WorkerConnection::whereKey($site->rootEnvironment?->worker_connection_id)->get();
        $commercial = $site->customerRequest;
        if ($commercial === null && $site->supports(Capability::THEME_SEED)) {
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

        $commercialSizes = null;
        if ($commercial !== null) {
            $commercialSizes = [];
            foreach ($commercial->plan_snapshot['environments'] ?? [] as $name => $size) {
                if (! is_array($size) || ! isset($size['id'], $size['name'], $size['allocation'])
                    || ! ResourceAllocations::valid($size['allocation'], $name)) {
                    throw ValidationException::withMessages(['resources' => 'The recorded plan is invalid. Inspect the request before provisioning.']);
                }
                $commercialSizes[$name] = [$size];
            }
        }

        return view('aeris::environments.create', $this->pageData($request, $site) + [
            'creationAddresses' => $addresses, 'addressError' => $addressError,
            'creationWorkers' => $workers, 'workerAddresses' => $workerAddresses, 'commercialSizes' => $commercialSizes,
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
        $environment->site->requireCapability(Capability::WORDPRESS_ADMIN);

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
        $environment->site->requireCapability(Capability::WORDPRESS_ADMIN);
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
        $environment = $this->environment($request);
        $environment->site->requireCapability(Capability::WORDPRESS_CLI);
        try {
            $operations->updateInformation($environment);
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
        abort_unless(app(Features::class)->enabled('aeris.web-hosting'), 404);
        $site = $this->site($request);
        $operations->assertSyncIdle($site);
        $api = $request->attributes->get(ApiToken::class) instanceof ApiToken;
        if ($api && $request->has('worker_connection_id')) {
            $selection = $request->validate(['worker_connection_id' => ['required', 'integer', 'min:1']]);
            if ($site->rootEnvironment && (int) $selection['worker_connection_id'] !== (int) $site->rootEnvironment->worker_connection_id) {
                return $this->prepareRemote($request, $seeds, $operations, $routing);
            }
        }
        $administrator = app(ApplicationRegistry::class)->requiresAdministrator($site->application);
        $data = $request->validate([
            'name' => ['required', 'in:development,staging,production'],
            'worker_connection_id' => [$api ? 'sometimes' : 'prohibited', 'integer', 'min:1'],
            'uptime_enabled' => ['sometimes', 'boolean'],
            'public_url' => ['nullable', 'string', 'max:261'],
        ] + app(ApplicationRegistry::class)->administratorRules($site->application));
        if (! $site->allowsEnvironment($data['name'])) {
            throw ValidationException::withMessages(['name' => Copy::text('messages.sites.environments.plan.not-included')]);
        }
        if ($administrator && (strlen($data['password']) > 256 || strlen($data['admin_user']) > 60 || strlen($data['admin_email']) > 254)) {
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
        $commercial = $site->customerRequest;
        if ($commercial !== null) {
            $size = $commercial->plan_snapshot['environments'][$data['name']] ?? null;
            if (! is_array($size) || ! isset($size['name'], $size['allocation']) || $size['allocation'] != $allocation) {
                throw ValidationException::withMessages(['resources' => 'The environment must use the recorded plan allocation.']);
            }
        } else {
            $size = EnvironmentSizes::assertAvailable($allocation, $data['name'], $request->input('size'));
            if ($request->input('size') === null) {
                unset($size['id']);
            }
        }
        $automatic = blank($data['public_url'] ?? null);
        try {
            $addresses = $operations->creationAddresses($site);
            if (! $automatic && ! $addresses['custom']->contains(fn ($domain) => 'https://'.$domain->hostname === $data['public_url'])) {
                throw ValidationException::withMessages(['public_url' => Copy::text('messages.sites.environments.actions.choose-one-of-the-available-site-addresses')]);
            }
            $url = $automatic ? $addresses['vanity'][$data['name']] : $this->address($site, $data['public_url']);
            if ($url === null) {
                throw ValidationException::withMessages(['public_url' => Copy::text('messages.users.site-creation.cloudflare-required')]);
            }
            $capacity = ResourcePlans::checkEnvironment($worker, $allocation, $data['name'],
                requireSize: $commercial === null, sizeId: $size['id'] ?? null, siteId: $site->id);
            $routing->ensureWorkerTunnel($root->worker_connection_id);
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
                if (! $current->allowsEnvironment($data['name'])) {
                    throw ValidationException::withMessages(['name' => Copy::text('messages.sites.environments.plan.not-included')]);
                }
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
                $environment = $current->environments()->create([
                    'name' => $data['name'], 'worker_connection_id' => $root->worker_connection_id,
                    'worker_site_slug' => substr($site->slug, 0, 25).'-'.match ($data['name']) {
                        'development' => 'dev', 'staging' => 'stage', 'production' => 'prod'
                    }.'-'.Str::lower(Str::random(6)),
                    'worker_claim_confirmed' => false, 'status' => 'provisioning', 'pending_url' => $url,
                    'resource_allocation' => $allocation,
                    'size_snapshot' => ['id' => $size['id'] ?? null, 'name' => $size['name'], 'allocation' => $allocation],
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
                'slug' => $environment->worker_site_slug, 'application' => $site->application, 'theme_slug' => $site->slug,
                'environment' => $data['name'], 'source_site_slug' => $root->worker_site_slug,
                'source' => 'site', 'title' => $site->title,
                'auto_port' => true, 'port' => 0,
                'managed_ingress' => $automatic && $url !== null,
                'resources' => $allocation,
            ];
            if ($administrator) {
                $payload += ['admin_user' => $data['admin_user'], 'admin_email' => $data['admin_email'], 'admin_password' => $data['password']];
            }
            if (($capacity['hosting_size_policy_supported'] ?? false) === true && isset($size['id'])) {
                $payload['size_id'] = $size['id'];
            }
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

                return $this->mutationError($request, ['routing' => ($exception instanceof CloudflareHostnameConflict ? $exception->getMessage().' ' : '')
                    .Copy::text('messages.sites.environments.actions.environment-creation-was-accepted-but-vanity-routing')], $this->pageData($request, $site)['recordUrl']);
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
        abort_unless(app(Features::class)->enabled('aeris.web-hosting'), 404);
        $site = $this->site($request);
        $data = $request->validate([
            'name' => ['required', 'in:development,staging,production'],
            'worker_connection_id' => ['required', 'integer', 'min:1'],
            'public_url' => ['nullable', 'string', 'max:261'],
            'uptime_enabled' => ['sometimes', 'boolean'],
            'password' => ['prohibited'], 'password_confirmation' => ['prohibited'],
            'admin_user' => ['prohibited'], 'admin_email' => ['prohibited'],
        ]);
        if (! $site->allowsEnvironment($data['name'])) {
            throw ValidationException::withMessages(['name' => Copy::text('messages.sites.environments.plan.not-included')]);
        }
        abort_if($site->customerRequest()->exists(), 409, 'Customer plan environments must remain on the same worker.');
        $workerId = (int) $data['worker_connection_id'];
        abort_unless($site->rootEnvironment && $site->rootEnvironment->worker_connection_id !== $workerId
            && $site->organization->workerAssignments()->where('worker_connection_id', $workerId)->exists(), 404);
        $allocation = ResourceAllocations::fromInput($request->all(), $data['name']);
        $automatic = blank($data['public_url'] ?? null);
        $addresses = $operations->creationAddresses($site);
        if (! $automatic && ! $addresses['custom']->contains(fn ($domain) => 'https://'.$domain->hostname === $data['public_url'])) {
            throw ValidationException::withMessages(['public_url' => Copy::text('messages.sites.environments.actions.choose-one-of-the-available-site-addresses')]);
        }
        $url = $automatic ? $routing->siteUrl($site->slug, $data['name'], $workerId) : $this->address($site, $data['public_url']);
        if ($url === null || (! $automatic && $routing->siteUrl($site->slug, $data['name'], $workerId) === null)) {
            throw ValidationException::withMessages(['public_url' => Copy::text('messages.users.site-creation.cloudflare-required')]);
        }
        $routing->ensureWorkerTunnel($workerId);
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
            if ($recovery->state === 'unknown' && $recovery->phase === 'creating') {
                try {
                    app(SiteThemeSeeds::class)->resumeCreating($recovery);
                } catch (RuntimeException $exception) {
                    report($exception);

                    return response()->json(['message' => $exception->getMessage(), 'data' => ApiResources::recovery($recovery->fresh())], 409);
                }

                return response()->json(['data' => ApiResources::recovery($recovery->fresh())]);
            }
            DB::transaction(function () use ($site, $recovery): void {
                $currentSite = Site::lockForUpdate()->findOrFail($site->id);
                $current = SiteRecovery::lockForUpdate()->findOrFail($recovery->id);
                abort_unless($currentSite->emergency_stop_requested_at === null && $current->state === 'unknown'
                    && $current->phase !== 'creating', 409);
                $current->update(['state' => 'running', ...OperationProblems::CLEARED]);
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
     * Refresh a scoped environment's status and its WordPress information when running.
     *
     * @param  Request  $request  The scoped request.
     * @param  SiteEnvironmentOperations  $operations  The worker operations service.
     * @return RedirectResponse The status result.
     */
    public function refresh(Request $request, SiteEnvironmentOperations $operations): RedirectResponse
    {
        $environment = $this->environment($request);
        try {
            $environment = $operations->refresh($environment);
            if ($environment->status === 'ready' && $environment->site->supports(Capability::WORDPRESS_CLI)) {
                $operations->updateInformation($environment);
            }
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
    public function lifecycle(Request $request, SiteEnvironmentOperations $operations, CustomerBillingGate $billingGate): RedirectResponse|JsonResponse
    {
        $environment = $this->environment($request);
        $data = $request->validate(['action' => ['required', 'in:start,stop,remove']]);

        return $this->runLifecycle($request, $environment, $data['action'], $operations, $billingGate);
    }

    /**
     * Repeat a safe customer-visible failed action: a refused start, or SSH access that could not be updated.
     *
     * @param  Request  $request  Authenticated customer owner or site administrator.
     * @param  string  $organization  Organization identifier.
     * @param  string  $site  Site identifier.
     * @param  int  $environment  Environment identifier.
     * @param  SiteEnvironmentOperations  $operations  The worker operations service.
     * @param  CustomerBillingGate  $billingGate  Billing restart guard.
     * @return RedirectResponse The confirmed outcome or a plain explanation.
     */
    public function retryIssue(Request $request, string $organization, string $site, int $environment, SiteEnvironmentOperations $operations, CustomerBillingGate $billingGate): RedirectResponse
    {
        $access = app(CustomerAccess::class);
        $membership = $access->membership($request, $organization);
        abort_unless(in_array($membership->role, ['owner', 'site_admin'], true), 403);
        $record = $access->sites($membership)->with('environments', 'rootEnvironment')->findOrFail($site);
        $instance = $record->environments()->findOrFail($environment);
        $issue = app(EnvironmentIssues::class)->forSite($record, customer: true)
            ->first(fn (array $issue) => $issue['environment']?->id === $instance->id && $issue['retry'] !== null);
        if ($issue === null || ! IssueActions::forCustomer(true)->allows($issue['retry'] === 'ssh' ? 'environment.ssh' : 'environment.retry', $record, $instance)) {
            return back()->withErrors(['environment' => Copy::text('pages.shared.issues.retry-unavailable')]);
        }
        if ($issue['retry'] === 'ssh') {
            $instance->forceFill(['ssh_reconcile_retry_at' => null])->saveOrFail();

            return app(CustomerSsh::class)->reconcile($instance->id)
                ? back()->with('status', Copy::text('pages.shared.issues.retry-ssh'))
                : back()->withErrors(['environment' => Copy::text('pages.shared.issues.retry-ssh-failed')]);
        }
        try {
            $response = $this->runLifecycle($request, $instance, 'start', $operations, $billingGate);
        } catch (HttpExceptionInterface $exception) {
            return back()->withErrors(['environment' => $exception->getMessage() !== '' ? $exception->getMessage() : Copy::text('pages.shared.issues.retry-unavailable')]);
        }

        return $instance->fresh()?->status === 'ready'
            ? back()->with('status', Copy::text('pages.shared.issues.retry-started', ['environment' => $issue['scope']]))
            : $response;
    }

    /**
     * Run a lifecycle operation on an authorized environment, keeping a durable reservation for uncertain results.
     *
     * @param  Request  $request  The browser or API request.
     * @param  SiteEnvironment  $environment  Authorized environment.
     * @param  string  $action  One of start, stop or remove.
     * @param  SiteEnvironmentOperations  $operations  The worker operations service.
     * @param  CustomerBillingGate  $billingGate  Billing restart guard.
     * @return RedirectResponse|JsonResponse The operation result.
     */
    private function runLifecycle(Request $request, SiteEnvironment $environment, string $action, SiteEnvironmentOperations $operations, CustomerBillingGate $billingGate): RedirectResponse|JsonResponse
    {
        $data = ['action' => $action];
        $operations->assertSyncIdle($environment->site);
        $operations->assertIdle($environment);
        $allowed = match ($data['action']) {
            'start' => ['stopped', 'removed'],
            'stop' => ['ready', 'failed', 'stopped'],
            'remove' => ['ready', 'failed', 'stopped', 'removed'],
        };
        abort_unless(in_array($environment->status, $allowed, true), 409);
        $worker = $operations->workerForIndividual($environment);
        $revision = DB::transaction(function () use ($environment, $operations, $data, $billingGate): int {
            $current = SiteEnvironment::lockForUpdate()->findOrFail($environment->id);
            $operations->assertSnapshot($current, $environment);
            if ($data['action'] === 'start') {
                $billingGate->assertCanStart($current->site_id);
            }
            $current->update(['worker_action_pending' => $data['action'], 'status_revision' => $current->status_revision + 1]);

            return $current->status_revision;
        });
        OperationTelemetry::lifecycle('requested', $data['action'], $environment->site_id, $environment->id, $environment->worker_connection_id);
        try {
            $result = $worker->operateSite($environment->worker_site_slug, $data['action']);
            if ($result['port'] !== $environment->port || $result['url'] !== $environment->url
                || ! SiteEnvironmentOperations::lifecycleResultMatches($environment->status, $data['action'], $result['status'])) {
                throw new RuntimeException(Copy::text('messages.sites.environments.actions.the-worker-returned-an-unexpected-environment-state'));
            }
        } catch (WorkerRejected $exception) {
            OperationTelemetry::lifecycle('failed', $data['action'], $environment->site_id, $environment->id, $environment->worker_connection_id);
            DB::transaction(function () use ($environment, $revision, $data, $exception): void {
                $this->clearRejectedAction($environment, $revision, $data['action'], $exception->reason());
                app(AlertEvents::class)->lifecycle($environment, $data['action'], false, (string) $revision);
            });

            return $this->mutationError($request, $exception instanceof WorkerCapacityRejected
                ? ['resources' => $exception->getMessage()]
                : ['worker' => EnvironmentIssues::rejectionMessage($data['action'], $exception->reason())]);
        } catch (RuntimeException $exception) {
            OperationTelemetry::lifecycle('failed', $data['action'], $environment->site_id, $environment->id, $environment->worker_connection_id);
            app(AlertEvents::class)->lifecycle($environment, $data['action'], false, (string) $revision);
            report($exception);
            EnvironmentIssues::recordUnconfirmed($environment->id, $data['action'], $revision);

            return $this->mutationError($request, ['worker' => Copy::text('messages.sites.environments.actions.the-operation-could-not-be-confirmed-its')]);
        }
        DB::transaction(function () use ($environment, $revision, $data, $result): void {
            $current = SiteEnvironment::lockForUpdate()->findOrFail($environment->id);
            abort_unless($current->status_revision === $revision && $current->worker_action_pending === $data['action']
                && $current->worker_site_slug === $environment->worker_site_slug
                && $current->worker_connection_id === $environment->worker_connection_id, 409);
            $current->update([
                'worker_action_pending' => null, 'status' => $result['status'], 'error' => $result['error'],
                'status_revision' => $revision + 1, ...EnvironmentIssues::CLEARED,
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
        abort_if($environment->site->customerRequest()->exists(), 409, 'Customer plan resource terms cannot be changed here.');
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

        return response()->json(['capacity' => $capacity, 'profiles' => $profiles, 'overhead' => $budget['overhead']])->header('Cache-Control', 'no-store');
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
        if (! $site->allowsEnvironment($data['name'])) {
            throw ValidationException::withMessages(['name' => Copy::text('messages.sites.environments.plan.not-included')]);
        }
        $root = $site->rootEnvironment;
        abort_unless($root && $root->status === 'ready', 409);
        $operations->assertIdle($root);
        abort_if($site->environments()->where('name', $data['name'])->exists(), 409);
        $workerId = (int) ($data['worker_connection_id'] ?? $root->worker_connection_id);
        $remote = $workerId !== $root->worker_connection_id;
        abort_if($remote && $site->customerRequest()->exists(), 409, 'Customer plan environments must remain on the same worker.');
        $hasGroup = $remote && $site->environments->contains('worker_connection_id', $workerId);
        if ($remote) {
            abort_unless($site->organization->workerAssignments()->where('worker_connection_id', $workerId)->exists(), 404);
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
        $status = ResourcePlans::status($worker, $site->id);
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

        return response()->json(['capacity' => ResourcePlans::publicStatus(ResourcePlans::placementCapacity($status, 1)), 'profiles' => $profiles])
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
        abort_if($environment->site->customerRequest()->exists(), 409, 'Customer plan resource terms cannot be changed here.');
        $operations->assertSyncIdle($environment->site);
        $operations->assertIdle($environment);
        abort_unless($environment->status === 'stopped', 409);
        $old = $environment->resource_allocation;
        abort_unless(ResourceAllocations::valid($old, $environment->name), 409);
        $allocation = ResourceAllocations::fromInput($request->all(), $environment->name);
        $selection = $request->validate(['size' => ['nullable', 'string', 'alpha_dash:ascii', 'max:64']])['size'] ?? null;
        $size = $selection === null ? null : EnvironmentSizes::assertAvailable($allocation, $environment->name, $selection);
        $worker = $operations->workerForIndividual($environment);
        $budget = ResourceAllocations::editCapacity($worker, $old, $environment->worker_site_slug);
        ResourceAllocations::checkEdit($worker, $old, $allocation, $budget['credit'], $budget['capacity'], $budget['overhead']);
        if (isset($budget['capacity']['hosting_size_policy']) && ($size !== null || $allocation != $old)) {
            ResourcePlans::assertHostingSizeCapacity($budget['capacity'], $environment->name, $size['id'] ?? null,
                $allocation, $budget['size_id']);
        }
        $revision = DB::transaction(function () use ($environment, $operations): int {
            $current = SiteEnvironment::lockForUpdate()->findOrFail($environment->id);
            $operations->assertSnapshot($current, $environment);
            $current->update(['worker_action_pending' => 'resources', 'status_revision' => $current->status_revision + 1]);

            return $current->status_revision;
        });
        try {
            $result = $size !== null && ($budget['capacity']['hosting_size_policy_supported'] ?? false) === true
                ? $worker->updateHostingSize($environment->worker_site_slug, $size['id'], $allocation)
                : $worker->updateResources($environment->worker_site_slug, $allocation);
            if ($result['port'] !== $environment->port || $result['url'] !== $environment->url
                || $result['status'] !== 'stopped') {
                throw new RuntimeException('The worker returned an unexpected environment state.');
            }
        } catch (WorkerRejected $exception) {
            $this->clearRejectedAction($environment, $revision, 'resources', $exception->reason());

            return back()->withErrors($exception instanceof WorkerCapacityRejected
                ? ['resources' => $exception->getMessage()]
                : ['worker' => EnvironmentIssues::rejectionMessage('resources', $exception->reason())]);
        } catch (RuntimeException $exception) {
            report($exception);
            EnvironmentIssues::recordUnconfirmed($environment->id, 'resources', $revision);

            return back()->withErrors(['worker' => Copy::text('messages.sites.environments.actions.the-operation-could-not-be-confirmed-its')]);
        }
        DB::transaction(function () use ($environment, $revision, $allocation, $result, $size, $old): void {
            $current = SiteEnvironment::lockForUpdate()->findOrFail($environment->id);
            abort_unless($current->status_revision === $revision && $current->worker_action_pending === 'resources'
                && $current->worker_site_slug === $environment->worker_site_slug
                && $current->worker_connection_id === $environment->worker_connection_id, 409);
            $current->update(['worker_action_pending' => null, 'resource_allocation' => $allocation,
                'size_snapshot' => $size !== null
                    ? ['id' => $size['id'], 'name' => $size['name'], 'allocation' => $allocation]
                    : ($old == $allocation ? $current->size_snapshot : null),
                'status' => $result['status'], 'status_revision' => $revision + 1, ...EnvironmentIssues::CLEARED]);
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
     * Release only the portal action that the worker rejected before mutation and record why.
     *
     * @param  SiteEnvironment  $environment  Authorized pre-action snapshot.
     * @param  int  $revision  Revision reserved for the rejected action.
     * @param  string  $action  Expected pending action.
     * @param  string|null  $reason  Sanitized worker explanation.
     * @return void
     */
    private function clearRejectedAction(SiteEnvironment $environment, int $revision, string $action, ?string $reason): void
    {
        DB::transaction(function () use ($environment, $revision, $action, $reason): void {
            $current = SiteEnvironment::lockForUpdate()->findOrFail($environment->id);
            abort_unless($current->status_revision === $revision && $current->worker_action_pending === $action
                && $current->worker_site_slug === $environment->worker_site_slug
                && $current->worker_connection_id === $environment->worker_connection_id, 409);
            $current->update(['worker_action_pending' => null, 'status_revision' => $revision + 1,
                'issue_action' => $action, 'issue_reason' => $reason, 'issue_definite' => true, 'issue_at' => now()]);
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

        return $this->mutationSuccess($request, Copy::text('messages.sites.environments.actions.environment-deleted'), $this->pageData($request, $environment->site)['recordUrl']);
    }

    /**
     * Check an environment against its worker and clear whatever the evidence allows.
     *
     * @param  Request  $request  The scoped route and an optional typed forced release.
     * @param  EnvironmentIssues  $issues  The shared issue resolver.
     * @return RedirectResponse The outcome, or the site list when the missing site was removed.
     */
    public function recover(Request $request, EnvironmentIssues $issues): RedirectResponse
    {
        $environment = $this->environment($request);
        abort_if(DemoRequest::where('site_id', $environment->site_id)->exists(), 409,
            Copy::text('messages.shared.guards.use-the-site-operation-controls-this-operation'));
        abort_if(EnvironmentIssues::managed($environment->worker_action_pending), 409,
            Copy::text('messages.shared.guards.use-the-site-operation-controls-this-operation'));
        $force = $request->boolean('force');
        IssueActions::forRequest($request)->authorize($force ? 'environment.force' : 'environment.check', $environment->site, $environment);
        if ($force) {
            $data = $request->validate(['confirmation' => ['required', 'string'], 'inspected' => ['accepted']]);
            abort_unless($data['confirmation'] === $environment->worker_site_slug, 422);
        }
        $outcome = $issues->resolve($environment, $force);
        if ($outcome['site_deleted']) {
            return redirect()->route('organizations.show', ['organization' => $request->route('organization')])
                ->with('status', $outcome['message']);
        }
        if (! $outcome['resolved']) {
            return back()->withErrors(['recovery' => $outcome['message']])->with('issue_force', $outcome['force'] ? $environment->id : null);
        }

        return back()->with('status', $outcome['message']);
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
        $environment->site->requireCapability(Capability::PORTAL_SYNC);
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
     * Inspect an existing synchronization operation.
     *
     * @param  Request  $request  The scoped operation.
     * @param  SiteEnvironmentSync  $sync  The native operation gateway.
     * @return RedirectResponse|JsonResponse The confirmed result or retained uncertainty.
     */
    public function reconcileSync(Request $request, SiteEnvironmentSync $sync): RedirectResponse|JsonResponse
    {
        $site = $this->site($request);
        $run = SiteSyncRun::where('site_id', $site->id)->findOrFail($request->route('run'));
        $request->validate(['resume_monitoring' => ['sometimes', 'accepted']]);
        $resume = $run->selection !== null && $request->boolean('resume_monitoring');
        IssueActions::forRequest($request)->authorize($resume ? 'sync.resume' : 'sync.check', $site, $run);
        try {
            if ($resume) {
                $sync->resume($run);
            } else {
                $sync->reconcile($run, inspectOnly: true);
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
        IssueActions::forRequest($request)->authorize('sync.release', $site, $run);
        try {
            $sync->release($run);
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['sync' => $exception->getMessage()]);
        }

        return back()->with('status', Copy::text('messages.sites.environments.actions.the-inspected-synchronization-was-released-no-content'));
    }

    /**
     * Show scoped custom-domain setup using the operator's existing address permissions.
     *
     * @param  Request  $request  Authorized operator environment request.
     * @param  SiteEnvironmentOperations  $operations  Available domains and managed addresses.
     * @return View Environment-specific domain management.
     */
    public function domain(Request $request, SiteEnvironmentOperations $operations): View
    {
        $environment = $this->environment($request);
        $site = $environment->site;

        return view('aeris::customer.environment-domain', [
            'layout' => 'aeris::layouts.app', 'customerView' => false,
            'organization' => $site->organization, 'site' => $site, 'environment' => $environment,
            'isOwner' => true, 'included' => true, 'billingActive' => true,
            'canChangeAddress' => $operations->canChangeAddress($site),
            'domains' => $operations->availableCustomDomains($site)->filter(fn ($domain) => $domain->cloudflareHostname === null
                || $domain->cloudflareHostname->site_environment_id === $environment->id),
            'resources' => CloudflareHostname::with('domain')->where('site_environment_id', $environment->id)->get(),
            'addresses' => $operations->managedAddressOptions($environment, true),
        ]);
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
        $customer = $request->routeIs('customer.*');
        $authorize = $customer ? function () use ($request, $environment, $domain) {
            $organization = app(CustomerDomainEntitlements::class)->authorize($request, $environment);
            abort_if(CloudflareHostname::where('site_environment_id', $environment->id)
                ->where('organization_domain_id', '!=', $domain->id)->exists(), 409);

            return $organization;
        } : null;
        if ($authorize !== null) {
            DB::transaction($authorize);
        }
        $actor = $customer ? null : app(OrganizationAccess::class)->actor($request);
        try {
            Cache::lock('organization-domain:'.$domain->id, 240)->block(5, function () use ($environment, $domain, $data, $operations, $hostnames, $actor, $authorize, $customer): void {
                $current = $environment->fresh();
                $operations->assertSyncIdle($current->site);
                $operations->assertIdle($current);
                abort_unless($current->status === 'ready' && $current->url === $data['expected_url']
                    && $operations->canChangeAddress($current->site), 409);
                $available = $operations->availableCustomDomains($current->site)->firstWhere('id', $domain->id);
                if ($available === null && $domain->cloudflareHostname?->site_environment_id === $current->id
                    && $current->url === 'https://'.$domain->hostname) {
                    $available = $domain;
                }
                if ($available === null) {
                    throw ValidationException::withMessages(['public_url' => Copy::text('pages.sites.show.environment-card.address-picker.unavailable')]);
                }
                if (! isset($operations->managedAddressOptions($current)[$data['public_url']])) {
                    $existing = $available->cloudflareHostname;
                    if (($data['action'] ?? 'prepare') === 'check' || $existing?->site_environment_id === $current->id) {
                        throw ValidationException::withMessages(['public_url' => Copy::text('pages.sites.show.environment-card.address-picker.setup-mismatch')]);
                    }
                    if ($existing !== null) {
                        abort_if($customer, 409);
                        if ((int) ($data['replace_setup'] ?? 0) !== $existing->id) {
                            throw ValidationException::withMessages(['replace_setup' => Copy::text('pages.sites.show.environment-card.address-picker.replace-required')]);
                        }
                        $hostnames->delete($current->site->organization_id, $domain->id, $domain->hostname, $actor);
                    }
                    $hostnames->prepare($current->site->organization_id, $domain->id, $current->id, $actor, $authorize);
                }
                $hostnames->check($domain);
                if ($authorize !== null) {
                    DB::transaction($authorize);
                }
            });
        } catch (LockTimeoutException $exception) {
            report($exception);

            if ($request->expectsJson()) {
                return $this->domainSetupResponse($environment, $domain, $operations, Copy::text('pages.sites.show.environment-card.address-picker.busy'));
            }

            return back()->withErrors(['domain' => Copy::text('pages.sites.show.environment-card.address-picker.busy')]);
        } catch (RuntimeException $exception) {
            if ($customer && $exception instanceof HttpExceptionInterface) {
                throw $exception;
            }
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
            if ($request->routeIs('customer.*')) {
                DB::transaction(fn () => app(CustomerDomainEntitlements::class)->authorize($request, $environment));
            }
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
        $revision = DB::transaction(function () use ($request, $environment, $operations, $url, $customAddress): int {
            if ($customAddress) {
                if ($request->routeIs('customer.*')) {
                    app(CustomerDomainEntitlements::class)->authorize($request, $environment);
                }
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
        $organization = (string) $request->route('organization');
        if ($request->routeIs('customer.*')) {
            return app(CustomerAccess::class)->managedSite($request, $organization, $request->route('site'))
                ->load('environments', 'rootEnvironment');
        }
        $access = app(OrganizationAccess::class);
        $organization = $access->lockForManagement($organization, $access->actor($request));

        return $organization->sites()->with('environments', 'rootEnvironment')->findOrFail($request->route('site'));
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
        if (! $managedVanity) {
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
        if ($request->routeIs('customer.*')) {
            return 'customer.sites.environments';
        }

        return 'organizations.sites.environments';
    }

    /**
     * Build scoped form parameters in route order.
     *
     * @param  Request  $request  The scoped route.
     * @param  Site  $site  The authorized site.
     * @return array<string, string> The organization and site ULIDs.
     */
    private function parameters(Request $request, Site $site): array
    {
        return ['organization' => $site->organization_id, 'site' => $site->id];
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
            'recordUrl' => route(str_replace('.environments', '', $prefix).'.show', $parameters),
            'customerView' => $request->routeIs('customer.*'),
            'layout' => $request->routeIs('customer.*') ? 'aeris::layouts.customer' : 'aeris::layouts.app'];
    }
}
