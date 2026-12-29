<?php

namespace MM\Aeris\Workers\Jobs;

use Exception;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use LogicException;
use MM\Aeris\Alerts\AlertType;
use MM\Aeris\Alerts\Services\AlertEvents;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareDeployment;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareApi;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareWorkerSetup;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Services\WorkerPools;
use RuntimeException;
use Throwable;

class PrepareProvisionedWorker implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 120;

    public int $tries = 1;

    public int $uniqueFor = 1200;

    public bool $failOnTimeout = true;

    /**
     * Queue only the registered worker identifier, never credentials.
     *
     * @param  int  $workerId  Auto-provisioned worker.
     * @return void
     */
    public function __construct(public int $workerId) {}

    /**
     * Deduplicate scheduled setup while a job is queued or running.
     *
     * @return string Worker-specific reservation key.
     */
    public function uniqueId(): string
    {
        return (string) $this->workerId;
    }

    /**
     * Hand setup to the long-running bundle queue after a successful health check.
     *
     * @param  WorkerConnection  $worker  Freshly observed worker.
     * @return void
     */
    public static function dispatchIfNeeded(WorkerConnection $worker): void
    {
        if (! self::eligible($worker)) {
            return;
        }
        $connection = config('aeris.worker_bundle_queue_connection', 'database');
        if (! in_array(config('queue.connections.'.$connection.'.driver'), ['database', 'redis'], true)
            || (int) config('queue.connections.'.$connection.'.retry_after', 0) <= 900) {
            throw new LogicException('Automatic worker routing requires the durable worker bundle queue with retry_after greater than 900 seconds.');
        }
        self::dispatch($worker->id)->onConnection($connection)->onQueue('worker-bundles');
    }

    /**
     * Recheck eligibility before using the same guarded setup as the manual action.
     *
     * @param  CloudflareWorkerSetup  $setup  Managed tunnel creation and independent verification.
     * @return void
     */
    public function handle(CloudflareWorkerSetup $setup): void
    {
        $worker = WorkerConnection::find($this->workerId);
        if ($worker !== null && self::eligible($worker)) {
            try {
                $setup->prepare($worker);
            } catch (Exception $exception) {
                $this->failed($exception);
            }
        }
    }

    /**
     * Keep manual, disabled, unfinished and previously attempted workers untouched.
     *
     * @param  WorkerConnection  $worker  Current registered worker.
     * @return bool Whether a new managed tunnel may be prepared automatically.
     */
    private static function eligible(WorkerConnection $worker): bool
    {
        return $worker->worker_pool_id !== null && $worker->workerPool?->enabled === true
            && app(WorkerPools::class)->enabled() && app(WorkerPools::class)->resourcesReady($worker)
            && app(CloudflareApi::class)->automaticDomains()
            && $worker->cloudflare_enabled !== true && $worker->cloudflare_error === null
            && ! $worker->cloudflareTunnel()->exists()
            && ! CloudflareDeployment::where('worker_connection_id', $worker->id)->exists()
            && DB::table('infrastructure_runs')->where('worker_connection_id', $worker->id)
                ->where('worker_pool_id', $worker->worker_pool_id)->where('operation', 'provision')
                ->where('bundle_state', 'consumed')->exists();
    }

    /**
     * Surface failed or interrupted setup without retrying uncertain provider mutations.
     *
     * @param  Throwable|null  $exception  Original failure; never expose tokens or request details.
     * @return void
     */
    public function failed(#[\SensitiveParameter] ?Throwable $exception): void
    {
        WorkerConnection::whereKey($this->workerId)->update([
            'cloudflare_error' => Copy::text('pages.workers.routing.automatic-failed'),
        ]);
        report(new RuntimeException('Automatic Cloudflare setup failed for worker '.$this->workerId.' ('
            .($exception ? class_basename($exception) : 'queue failure').'). Inspect the worker and retained Cloudflare reservations before retrying.'));
        $run = DB::table('infrastructure_runs')->where('worker_connection_id', $this->workerId)->where('operation', 'provision')->value('id');
        if ($run !== null) {
            app(AlertEvents::class)->infrastructure($run, AlertType::InfrastructureFailed);
        }
    }
}
