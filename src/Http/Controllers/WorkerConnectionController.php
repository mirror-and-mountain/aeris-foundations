<?php

namespace MM\Aeris\Http\Controllers;

use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use MM\Aeris\Models\CloudflareDeployment;
use MM\Aeris\Models\OrganizationWorkerAssignment;
use MM\Aeris\Models\SiteEnvironment;
use MM\Aeris\Models\WorkerConnection;
use MM\Aeris\Services\AerisWorker;
use RuntimeException;

class WorkerConnectionController extends Controller
{
    /**
     * Show saved worker connections.
     *
     * @return View
     */
    public function index(): View
    {
        return view('aeris::workers.index', [
            'workers' => WorkerConnection::query()->select(['id', 'name', 'url', 'server_label', 'tags'])
                ->with('cloudflareTunnel')->orderBy('server_label')->orderBy('name')->get(),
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

        return redirect()->route('workers.index')->with('status', 'Worker connection saved.');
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
     * @return RedirectResponse
     */
    public function update(Request $request, WorkerConnection $worker): RedirectResponse
    {
        $data = $this->validated($request, $worker);
        $changed = DB::connection()->transaction(function () use ($worker, $data): bool {
            $worker = WorkerConnection::query()->lockForUpdate()->findOrFail($worker->id);
            if ($data['url'] !== $worker->url && (SiteEnvironment::where('worker_connection_id', $worker->id)->exists()
                || OrganizationWorkerAssignment::where('worker_connection_id', $worker->id)->exists()
                || $worker->cloudflareTunnel()->exists() || CloudflareDeployment::where('worker_connection_id', $worker->id)->exists())) {
                return false;
            }
            $worker->fill(['name' => $data['name'], 'url' => $data['url'], 'server_label' => $data['server_label'], 'tags' => $data['tags']]);
            if (isset($data['password'])) {
                $worker->token = $data['password'];
            }
            $worker->saveOrFail();

            return true;
        });
        if (! $changed) {
            return back()->withErrors(['url' => 'This worker has site environments, organization assignments or a tunnel reservation; its URL cannot be changed.']);
        }

        return redirect()->route('workers.index')->with('status', 'Worker connection updated.');
    }

    /**
     * Test a saved connection using its encrypted credential.
     *
     * @param  WorkerConnection  $worker
     * @return RedirectResponse
     */
    public function check(WorkerConnection $worker): RedirectResponse
    {
        try {
            (new AerisWorker($worker->url, $worker->token))->check();
        } catch (RuntimeException $exception) {
            report($exception);

            return redirect()->route('workers.index')->withErrors(['worker' => $exception->getMessage()]);
        }

        return redirect()->route('workers.index')->with('status', 'Worker connection verified.');
    }

    /**
     * Remove a connection record without operating on its worker or sites.
     *
     * @param  WorkerConnection  $worker
     * @return RedirectResponse
     */
    public function destroy(WorkerConnection $worker): RedirectResponse
    {
        $deleted = DB::connection()->transaction(function () use ($worker): bool {
            $worker = WorkerConnection::query()->lockForUpdate()->findOrFail($worker->id);
            if (SiteEnvironment::where('worker_connection_id', $worker->id)->exists()
                || OrganizationWorkerAssignment::where('worker_connection_id', $worker->id)->exists()
                || $worker->cloudflareTunnel()->exists() || CloudflareDeployment::where('worker_connection_id', $worker->id)->exists()) {
                return false;
            }
            $worker->deleteOrFail();

            return true;
        });
        if (! $deleted) {
            return redirect()->route('workers.index')->withErrors(['worker' => 'This worker has site environments, organization assignments or a tunnel reservation and cannot be removed.']);
        }

        return redirect()->route('workers.index')->with('status', 'Worker connection removed. No sites were changed.');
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
