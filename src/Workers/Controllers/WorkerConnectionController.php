<?php

namespace MM\Aeris\Workers\Controllers;

use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareDeployment;
use MM\Aeris\Organizations\Models\OrganizationWorkerAssignment;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\Models;
use MM\Aeris\Workers\Models\WorkerBundleBuild;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Services\AerisWorker;
use MM\Aeris\Workers\Services\WorkerReleases;
use MM\Aeris\Workers\Services\WorkerUpdates;
use MM\Aeris\Workers\Services\WorkerUsage;
use MM\Aeris\Workers\Services\WorkerVersion;
use RuntimeException;

class WorkerConnectionController extends Controller
{
    /**
     * Show saved worker connections.
     *
     * @param  Request  $request  Authenticated operator.
     * @return View
     */
    public function index(Request $request): View
    {
        $workers = WorkerConnection::query()->select(['id', 'name', 'url', 'server_label', 'tags', 'installed_version', 'connection_status', 'checked_at', 'last_seen_at', 'update_state', 'update_version'])
            ->orderBy('server_label')->orderBy('name')->paginate(50);

        return view('aeris::workers.index', [
            'workers' => $workers,
            'readyBundles' => WorkerBundleBuild::where('portal_user_id', $request->user('web')->id)
                ->whereIn('worker_connection_id', $workers->getCollection()->modelKeys())
                ->where('state', 'ready')->where('expires_at', '>', now())
                ->get(['id', 'worker_connection_id', 'expires_at'])->keyBy('worker_connection_id'),
        ]);
    }

    /**
     * Show worker actions without contacting its API during page rendering.
     *
     * @param  Request  $request  Authenticated operator.
     * @param  WorkerConnection  $worker  Registered worker.
     * @param  WorkerReleases  $releases  Cached fixed-source discovery.
     * @return View
     */
    public function show(Request $request, WorkerConnection $worker, WorkerReleases $releases): View
    {
        $discovery = $worker->updates_supported && $worker->installed_version !== null ? $releases->tags() : $releases->cached();

        return view('aeris::workers.show', [
            'worker' => $worker->load('cloudflareTunnel'), 'discovery' => $discovery,
            'upgrades' => $releases->upgrades($discovery['tags'], $worker->installed_version),
            'readyBundle' => WorkerBundleBuild::where('portal_user_id', $request->user('web')->id)
                ->where('worker_connection_id', $worker->id)->where('state', 'ready')
                ->where('expires_at', '>', now())->first(['id', 'expires_at']),
            'environments' => SiteEnvironment::where('worker_connection_id', $worker->id)
                ->with('site.organization')->orderBy('site_id')->orderBy('name')->paginate(50, ['*'], 'environments_page'),
        ]);
    }

    /**
     * Show the new connection form.
     *
     * @return View
     */
    public function create(): View
    {
        return view('aeris::workers.form', ['worker' => new WorkerConnection]);
    }

    /**
     * Store a connection without flashing its token.
     *
     * @param  Request  $request
     * @return RedirectResponse
     */
    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        WorkerConnection::create([
            'name' => $data['name'], 'url' => $data['url'], 'token' => $data['password'],
            'server_label' => $data['server_label'], 'tags' => $data['tags'],
        ]);

        return redirect()->route('workers.index')->with('status', Copy::text('messages.workers.connections.worker-connection-saved'));
    }

    /**
     * Show a connection without revealing its token.
     *
     * @param  WorkerConnection  $worker
     * @return View
     */
    public function edit(WorkerConnection $worker): View
    {
        return view('aeris::workers.form', ['worker' => $worker]);
    }

    /**
     * Update a connection, retaining its token when none is supplied.
     *
     * @param  Request  $request
     * @param  WorkerConnection  $worker
     * @param  WorkerUsage  $usage  Worker dependency and maintenance checks.
     * @return RedirectResponse
     */
    public function update(Request $request, WorkerConnection $worker, WorkerUsage $usage): RedirectResponse
    {
        $data = $this->validated($request, $worker);
        $changed = DB::connection()->transaction(function () use ($worker, $data, $usage): bool {
            $worker = WorkerConnection::query()->lockForUpdate()->findOrFail($worker->id);
            abort_if($worker->pending_tls_renewal !== null, 409, Copy::text('pages.workers.show.identity.paused'));
            if ($data['url'] !== $worker->url && ($worker->tls_identity !== null || $usage->hasSites($worker->id) || $usage->hasPendingWork($worker)
                || OrganizationWorkerAssignment::where('worker_connection_id', $worker->id)->exists()
                || $worker->cloudflareTunnel()->exists() || CloudflareDeployment::where('worker_connection_id', $worker->id)->exists())) {
                return false;
            }
            if ($data['url'] !== $worker->url || isset($data['password'])) {
                $worker->fill(['connection_status' => 'unknown', 'checked_at' => null, 'last_seen_at' => null,
                    'installed_version' => null, 'updates_supported' => false, 'updates_unavailable_reason' => null, 'connection_error' => null]);
            }
            $worker->fill(['name' => $data['name'], 'url' => $data['url'], 'server_label' => $data['server_label'], 'tags' => $data['tags']]);
            if (isset($data['password'])) {
                $worker->token = $data['password'];
            }
            $worker->saveOrFail();

            return true;
        });
        if (! $changed) {
            return back()->withErrors(['url' => Copy::text('messages.workers.connections.this-worker-has-a-bundle-tls-identity')]);
        }

        return redirect()->route('workers.index')->with('status', Copy::text('messages.workers.connections.worker-connection-updated'));
    }

    /**
     * Test a saved connection using its encrypted credential.
     *
     * @param  WorkerConnection  $worker
     * @param  WorkerUpdates  $updates  Bounded observation service.
     * @return RedirectResponse
     */
    public function check(WorkerConnection $worker, WorkerUpdates $updates): RedirectResponse
    {
        $reachable = DB::transaction(function () use ($worker, $updates): bool {
            return $updates->refresh(WorkerConnection::whereKey($worker->id)->lockForUpdate()->firstOrFail());
        });
        if (! $reachable) {
            return redirect()->route('workers.show', $worker)->withErrors(['worker' => Copy::text('messages.workers.connections.worker-connection-check-failed-inspect-its-last')]);
        }

        return redirect()->route('workers.show', $worker)->with('status', Copy::text('messages.workers.connections.worker-connection-verified'));
    }

    /**
     * Explicitly confirm and serialize an authenticated remote update request.
     *
     * @param  Request  $request  Superadministrator MFA/password-confirmed request.
     * @param  WorkerConnection  $worker  Registered target.
     * @param  WorkerUpdates  $updates  Observed-state coordinator.
     * @param  WorkerReleases  $releases  Fixed-source tag discovery.
     * @return RedirectResponse
     */
    public function remoteUpdate(Request $request, WorkerConnection $worker, WorkerUpdates $updates, WorkerReleases $releases): RedirectResponse
    {
        $data = $request->validate([
            'confirmation' => ['required', 'string', Rule::in([$worker->name])],
            'version' => ['required', 'string', 'max:100', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || ! WorkerVersion::valid($value)) {
                    $fail('Choose a valid worker release tag.');
                }
            }],
        ]);
        $result = DB::transaction(function () use ($worker, $updates, $releases, $data): array {
            $locked = WorkerConnection::whereKey($worker->id)->lockForUpdate()->firstOrFail();
            try {
                return ['status' => $updates->start($locked, $data['version'], $releases)];
            } catch (RuntimeException $exception) {
                return ['error' => $exception->getMessage()];
            }
        });
        $response = redirect()->route('workers.show', $worker);

        return isset($result['error']) ? $response->withErrors(['worker' => $result['error']]) : $response->with('status', $result['status']);
    }

    /**
     * Show the worker's current default and available runtime release tags.
     *
     * @param  Request  $request  Authorized request.
     * @param  WorkerConnection  $worker  Registered worker.
     * @param  WorkerReleases  $releases  Published tag discovery.
     * @return View
     */
    public function runtime(Request $request, WorkerConnection $worker, WorkerReleases $releases): View
    {
        $default = null;
        $error = null;
        try {
            $default = AerisWorker::forConnection($worker)->runtimeDefault();
        } catch (RuntimeException $exception) {
            report($exception);
            $error = Copy::text('pages.workers.runtime.unavailable');
        }
        $candidate = $request->session()->get('runtime_candidate');

        return view('aeris::workers.runtime', [
            'worker' => $worker,
            'default' => $default,
            'runtimeError' => $error,
            'discovery' => $releases->tags(),
            'candidate' => is_array($candidate) && ($candidate['worker_id'] ?? null) === $worker->id ? $candidate : null,
        ]);
    }

    /**
     * Resolve a selected release without changing the worker's default.
     *
     * @param  Request  $request  Authorized version selection.
     * @param  WorkerConnection  $worker  Registered worker.
     * @param  WorkerReleases  $releases  Published tag discovery.
     * @return RedirectResponse
     */
    public function resolveRuntime(Request $request, WorkerConnection $worker, WorkerReleases $releases): RedirectResponse
    {
        $data = $request->validate(['version' => ['required', 'string', 'max:128', Rule::in($releases->tags()['tags'])]]);
        try {
            $candidate = DB::transaction(function () use ($worker, $data): array {
                $locked = WorkerConnection::whereKey($worker->id)->lockForUpdate()->firstOrFail();

                return AerisWorker::forConnection($locked)->resolveRuntimeRelease($data['version']);
            });
        } catch (RuntimeException $exception) {
            report($exception);

            return redirect()->route('workers.runtime.show', $worker)->withErrors(['runtime' => Copy::text('pages.workers.runtime.resolve-failed')]);
        }

        $request->session()->put('runtime_candidate', ['worker_id' => $worker->id, ...$candidate]);

        return redirect()->route('workers.runtime.show', $worker);
    }

    /**
     * Approve a resolved immutable release for future environments only.
     *
     * @param  Request  $request  Explicitly confirmed release.
     * @param  WorkerConnection  $worker  Registered worker.
     * @return RedirectResponse
     */
    public function selectRuntime(Request $request, WorkerConnection $worker): RedirectResponse
    {
        $data = $request->validate([
            'confirmation' => ['required', 'string', Rule::in([$worker->name])],
            'version' => ['required', 'string', 'max:128', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || ! WorkerVersion::valid($value)) {
                    $fail(Copy::text('messages.workers.runtime.invalid-version'));
                }
            }],
            'reference' => ['required', 'string', 'regex:#\Aghcr\.io/mirror-and-mountain/aeris-worker-release@sha256:[a-f0-9]{64}\z#'],
        ]);
        $candidate = $request->session()->get('runtime_candidate');
        if (! is_array($candidate) || ($candidate['worker_id'] ?? null) !== $worker->id
            || ($candidate['reference'] ?? null) !== $data['reference']
            || ($candidate['manifest']['version'] ?? null) !== $data['version']) {
            return redirect()->route('workers.runtime.show', $worker)->withErrors(['runtime' => Copy::text('pages.workers.runtime.review-required')]);
        }
        try {
            DB::transaction(function () use ($request, $worker, $data): void {
                $user = Models::user()::query()->lockForUpdate()->findOrFail($request->user('web')->getKey());
                abort_unless($user->role === PortalRole::SuperAdmin, 403);
                $locked = WorkerConnection::whereKey($worker->id)->lockForUpdate()->firstOrFail();
                if ($locked->name !== $data['confirmation']) {
                    throw ValidationException::withMessages(['confirmation' => Copy::text('messages.workers.runtime.confirmation-changed')]);
                }
                AerisWorker::forConnection($locked)->setRuntimeDefault($data['version'], $data['reference']);
                if ($locked->worker_pool_id !== null) {
                    $locked->fill(['pool_runtime_ready' => true, 'pool_runtime_checked_at' => now()])->saveOrFail();
                }
            });
        } catch (RuntimeException $exception) {
            report($exception);

            return redirect()->route('workers.runtime.show', $worker)->withErrors(['runtime' => Copy::text('pages.workers.runtime.selection-uncertain')]);
        }

        $request->session()->forget('runtime_candidate');

        return redirect()->route('workers.runtime.show', $worker)->with('status', Copy::text('pages.workers.runtime.selected'));
    }

    /**
     * Remove a connection record without operating on its worker or sites.
     *
     * @param  WorkerConnection  $worker
     * @return RedirectResponse
     */
    public function destroy(WorkerConnection $worker, WorkerUsage $usage): RedirectResponse
    {
        $deleted = DB::connection()->transaction(function () use ($worker, $usage): bool {
            $worker = WorkerConnection::query()->lockForUpdate()->findOrFail($worker->id);
            if ($usage->hasSites($worker->id) || $usage->hasPendingWork($worker)
                || OrganizationWorkerAssignment::where('worker_connection_id', $worker->id)->exists()
                || $worker->cloudflareTunnel()->exists() || CloudflareDeployment::where('worker_connection_id', $worker->id)->exists()) {
                return false;
            }
            $worker->deleteOrFail();

            return true;
        });
        if (! $deleted) {
            return redirect()->route('workers.index')->withErrors(['worker' => Copy::text('messages.workers.connections.this-worker-has-site-environments-an-unfinished')]);
        }

        return redirect()->route('workers.index')->with('status', Copy::text('messages.workers.connections.worker-connection-removed-no-sites-were-changed'));
    }

    /**
     * Validate the connection and an optional replacement token.
     *
     * @param  Request  $request
     * @param  WorkerConnection|null  $worker
     * @return array{name: string, url: string, password?: ?string, server_label: ?string, tags: list<string>}
     */
    private function validated(Request $request, ?WorkerConnection $worker = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('worker_connections', 'name')->ignore($worker?->id)],
            'server_label' => ['nullable', 'string', 'max:120', 'not_regex:/[\x00-\x1f\x7f]/'],
            'tags' => ['nullable', 'string', 'max:395', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value)) {
                    return;
                }
                $tags = explode(',', $value);
                if (count($tags) > 12) {
                    $fail('Use at most 12 worker tags.');

                    return;
                }
                foreach ($tags as $tag) {
                    if (! preg_match('/\A[a-z0-9][a-z0-9_-]{0,31}\z/i', trim($tag))) {
                        $fail('Use comma-separated tags of up to 32 letters, numbers, underscores or hyphens.');

                        return;
                    }
                }
            }],
            'url' => ['required', 'string', 'max:2048', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || ! AerisWorker::validUrl($value)) {
                    $fail('Use an HTTPS worker URL without credentials, a query, or a fragment. Loopback HTTP is allowed only in local mode.');
                }
            }],
            'password' => [
                Rule::requiredIf($worker === null || $request->input('url') !== $worker->url),
                'nullable', 'string', 'min:32', 'max:1024', 'not_regex:/[\x00-\x1f\x7f]/',
            ],
        ], [
            'password.required' => 'A worker token is required when adding a connection or changing its URL.',
        ]);
        $data['server_label'] = $data['server_label'] ?? null;
        $data['tags'] = isset($data['tags'])
            ? array_values(array_unique(array_map(fn (string $tag): string => strtolower(trim($tag)), explode(',', $data['tags']))))
            : [];

        return $data;
    }
}
