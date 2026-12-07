<?php

namespace MM\Aeris\Workers\Jobs;

use Exception;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\Models;
use MM\Aeris\Workers\Exceptions\WorkerBundleFailure;
use MM\Aeris\Workers\Models\WorkerBundleBuild;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Services\WorkerBundle;
use MM\Aeris\Workers\Services\WorkerBundleArchive;
use MM\Aeris\Workers\Services\WorkerPrivateFiles;
use Throwable;

class BuildWorkerBundle implements ShouldQueue
{
    use Queueable;

    public int $timeout = 900;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    /**
     * Queue only the build ID, never certificates, tokens or archive bytes.
     *
     * @param  string  $buildId  Saved build UUID.
     * @return void
     */
    public function __construct(public string $buildId) {}

    /**
     * Build outside the web request and atomically publish an expiring result.
     *
     * @param  WorkerBundle  $builder  Fixed-source compiler.
     * @param  WorkerBundleArchive  $archives  Encrypted private download storage.
     * @return void
     */
    public function handle(WorkerBundle $builder, WorkerBundleArchive $archives): void
    {
        if (! WorkerBundleBuild::whereKey($this->buildId)->where('state', 'queued')->where('expires_at', '>', now())
            ->update(['state' => 'building', 'expires_at' => now()->addMinutes(20)])) {
            return;
        }
        $files = null;
        try {
            $build = WorkerBundleBuild::findOrFail($this->buildId);
            if (Models::user()::find($build->portal_user_id)?->role !== PortalRole::SuperAdmin) {
                throw new WorkerBundleFailure(Copy::text('messages.workers.installer.build.the-requesting-operator-no-longer-has-permission-to-build-workers'));
            }
            $files = new WorkerPrivateFiles;
            $result = $builder->build($build->parameters, $files);
            $archives->store($build->id, $result['archive']);
            DB::transaction(function () use ($build, $result): void {
                if (Models::user()::whereKey($build->portal_user_id)->lockForUpdate()->first()?->role !== PortalRole::SuperAdmin) {
                    throw new WorkerBundleFailure(Copy::text('messages.workers.installer.build.the-requesting-operator-no-longer-has-permission-to-publish-workers'));
                }
                $locked = WorkerBundleBuild::whereKey($build->id)->lockForUpdate()->firstOrFail();
                if ($locked->state !== 'building' || $locked->expires_at->isPast()) {
                    throw new WorkerBundleFailure(Copy::text('messages.workers.installer.build.build-expired-before-publication-request-a-new'));
                }
                $data = $locked->parameters;
                $worker = WorkerConnection::create([
                    'name' => $data['name'], 'url' => rtrim($data['url'], '/'), 'token' => $result['token'],
                    'tls_identity' => $result['tls_identity'], 'source_version' => $data['version'],
                    'bundle_platform' => $data['os'].'/'.$data['arch'], 'tls_expires_at' => now()->addDays(825),
                ]);
                $locked->update(['worker_connection_id' => $worker->id, 'state' => 'ready', 'expires_at' => now()->addMinutes(15)]);
            });
        } catch (Exception $exception) {
            $this->failed($exception);
            $archives->delete($this->buildId);
        } finally {
            $files?->clean();
        }
    }

    /**
     * Report only safe failure metadata, including queue timeout failures.
     *
     * @param  Throwable|null  $exception  Original failure, never chained or logged.
     * @return void
     */
    public function failed(#[\SensitiveParameter] ?Throwable $exception): void
    {
        $message = $exception instanceof WorkerBundleFailure ? $exception->getMessage()
            : Copy::text('messages.shared.runtime.bundle-failed', ['reason' => $exception ? class_basename($exception) : 'queue failure']);
        report(new WorkerBundleFailure($message));
        WorkerBundleBuild::whereKey($this->buildId)->whereIn('state', ['queued', 'building'])
            ->update(['state' => 'failed', 'error' => $message]);
        app(WorkerBundleArchive::class)->delete($this->buildId);
    }
}
