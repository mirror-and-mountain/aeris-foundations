<?php

namespace MM\Aeris\Workers\Controllers;

use Closure;
use Exception;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Exceptions\WorkerBundleFailure;
use MM\Aeris\Workers\Jobs\BuildWorkerBundle;
use MM\Aeris\Workers\Models\WorkerBundleBuild;
use MM\Aeris\Workers\Services\WorkerBundle;
use MM\Aeris\Workers\Services\WorkerBundleArchive;
use MM\Aeris\Workers\Services\WorkerBundleSizing;
use Symfony\Component\HttpFoundation\StreamedResponse;

class WorkerBundleController extends Controller
{
    /**
     * Show the authenticated asynchronous build form.
     *
     * @return View
     */
    public function create(): View
    {
        return view('aeris::workers.bundle');
    }

    /**
     * Queue a build without compiling or generating credentials in FPM.
     *
     * @param  Request  $request  Password-confirmed management request.
     * @return RedirectResponse
     */
    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('worker_connections', 'name')],
            'url' => ['required', 'string', 'max:2048', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || ! WorkerBundle::validEndpoint($value)) {
                    $fail('Use a reachable HTTPS worker origin with its API port, without a path or credentials.');
                }
            }],
            'version' => ['required', 'string', 'max:100', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || ! WorkerBundle::validVersion($value)) {
                    $fail('Use a source version tag such as v1.2.3 or v1.2.3-rc.1.');
                }
            }],
            'os' => ['required', Rule::in(['linux', 'darwin'])],
            'arch' => ['required', Rule::in(['amd64', 'arm64'])],
            'host_cpu_cores' => ['nullable', 'required_with:host_memory_mb', 'integer', 'min:1', 'max:1024'],
            'host_memory_mb' => ['nullable', 'required_with:host_cpu_cores', 'integer', 'min:512', 'max:16777216'],
        ]);
        if (isset($data['host_cpu_cores'], $data['host_memory_mb'])) {
            $data['resource_defaults'] = WorkerBundleSizing::recommend((int) $data['host_cpu_cores'], (int) $data['host_memory_mb']);
        }
        $connection = config('aeris.worker_bundle_queue_connection', 'database');
        if (in_array(config('queue.connections.'.$connection.'.driver'), [null, 'sync', 'null', 'deferred', 'background'], true)) {
            return back()->withErrors(['bundle' => Copy::text('messages.workers.installer.actions.configure-a-durable-worker-bundle-queue-database')]);
        }
        if (in_array(config('queue.connections.'.$connection.'.driver'), ['database', 'redis'], true)
            && (int) config('queue.connections.'.$connection.'.retry_after', 0) <= 900) {
            return back()->withErrors(['bundle' => Copy::text('messages.workers.installer.actions.set-the-worker-bundle-queue-retry-after')]);
        }
        $build = null;
        try {
            $build = WorkerBundleBuild::create([
                'portal_user_id' => $request->user('web')->id, 'parameters' => $data, 'expires_at' => now()->addHour(),
            ]);
            DB::afterCommit(function () use ($build, $connection): void {
                try {
                    BuildWorkerBundle::dispatch($build->id)->onConnection($connection)->onQueue('worker-bundles');
                } catch (Exception $exception) {
                    $message = Copy::text('messages.shared.runtime.bundle-enqueue', ['reason' => class_basename($exception)]);
                    report(new WorkerBundleFailure($message));
                    $build->update(['state' => 'failed', 'error' => $message]);
                }
            });
        } catch (Exception $exception) {
            $message = Copy::text('messages.shared.runtime.bundle-enqueue', ['reason' => class_basename($exception)]);
            report(new WorkerBundleFailure($message));
            $build?->update(['state' => 'failed', 'error' => $message]);

            return back()->withErrors(['bundle' => $message]);
        }

        return redirect()->route('workers.bundle.show', $build);
    }

    /**
     * Poll public build state without exposing secrets or archive paths.
     *
     * @param  Request  $request  Authenticated requesting operator.
     * @param  WorkerBundleBuild  $build  Requested build.
     * @return View
     */
    public function show(Request $request, WorkerBundleBuild $build): View
    {
        abort_unless($build->portal_user_id === $request->user('web')->id, 404);

        return view('aeris::workers.bundle-status', ['build' => $build]);
    }

    /**
     * Atomically consume a download; disconnects cannot replay the archive.
     *
     * @param  Request  $request  Password-confirmed requesting operator.
     * @param  WorkerBundleBuild  $build  Ready build.
     * @param  WorkerBundleArchive  $archives  Encrypted private storage.
     * @return StreamedResponse|RedirectResponse Download or explicit unavailable notice.
     */
    public function download(Request $request, WorkerBundleBuild $build, WorkerBundleArchive $archives): StreamedResponse|RedirectResponse
    {
        $claimed = DB::transaction(function () use ($request, $build): bool {
            $locked = WorkerBundleBuild::whereKey($build->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->portal_user_id === $request->user('web')->id, 404);
            if ($locked->state !== 'ready' || ! $locked->expires_at->isFuture()) {
                return false;
            }
            $locked->update(['state' => 'consumed']);

            return true;
        });
        if (! $claimed) {
            return redirect()->route('workers.bundle.show', $build)
                ->withErrors(['bundle' => Copy::text('messages.workers.installer.actions.bundle-download-unavailable')]);
        }
        $data = $build->parameters;
        try {
            $contents = $archives->read($build->id);
        } catch (Exception) {
            report(new WorkerBundleFailure('Claimed worker bundle could not be decrypted or read. Check application key and private download storage; rebuild the unused connection.'));

            return redirect()->route('workers.bundle.show', $build)
                ->withErrors(['bundle' => Copy::text('messages.shared.guards.private-bundle-unavailable-remove-the-unused-connection')]);
        } finally {
            $archives->delete($build->id);
        }

        return response()->streamDownload(function () use ($contents): void {
            echo $contents;
        }, 'aeris-worker-'.$data['version'].'-'.$data['os'].'-'.$data['arch'].'.tar.gz', [
            'Content-Type' => 'application/gzip', 'Content-Length' => (string) strlen($contents),
            'Cache-Control' => 'private, no-store, no-cache, must-revalidate',
            'Pragma' => 'no-cache', 'Expires' => '0', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
