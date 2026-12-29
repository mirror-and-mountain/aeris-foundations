<?php

namespace MM\Aeris\Workers\Jobs;

use Exception;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use MM\Aeris\Alerts\AlertType;
use MM\Aeris\Alerts\Services\AlertEvents;
use MM\Aeris\Workers\Exceptions\WorkerBundleFailure;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Services\InfrastructureInstallationPolicy;
use MM\Aeris\Workers\Services\WorkerBundle;
use MM\Aeris\Workers\Services\WorkerBundleArchive;
use MM\Aeris\Workers\Services\WorkerPrivateFiles;
use Throwable;

class BuildProvisioningWorkerBundle implements ShouldQueue
{
    use Queueable;

    public int $timeout = 900;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    /**
     * Queue only the infrastructure run UUID, never credentials or archive bytes.
     *
     * @param  string  $runId  Saved provisioning run UUID.
     * @return void
     */
    public function __construct(public string $runId) {}

    /**
     * Build a worker from the immutable run snapshots outside the web request.
     *
     * @param  WorkerBundle  $builder  Fixed-source compiler.
     * @param  InfrastructureInstallationPolicy  $policies  Snapshot validator.
     * @param  WorkerBundleArchive  $archives  Encrypted private download storage.
     * @return void
     */
    public function handle(WorkerBundle $builder, InfrastructureInstallationPolicy $policies, WorkerBundleArchive $archives): void
    {
        if (! DB::table('infrastructure_runs')->where('id', $this->runId)->where('bundle_state', 'queued')
            ->whereNull('bootstrap_token_used_at')->update(['bundle_state' => 'building', 'bundle_error' => null, 'updated_at' => now()])) {
            return;
        }

        $files = null;
        try {
            $run = DB::table('infrastructure_runs')->where('id', $this->runId)->first();
            if (! $run) {
                throw new WorkerBundleFailure('The provisioning run is no longer available.');
            }
            $snapshot = $policies->forRun($run);
            if ($snapshot['releases'] === null) {
                throw new WorkerBundleFailure('The provisioning run has no complete immutable release selection.');
            }
            $address = explode('/', (string) $run->private_address, 2)[0];
            $port = $snapshot['profile']->worker->api_port;
            $resources = $snapshot['policy']->resources;
            $data = [
                'name' => 'Provisioned worker '.$run->id,
                'url' => 'https://'.$address.':'.$port,
                'version' => $snapshot['releases']->worker_version,
                'runtime_version' => $snapshot['releases']->runtime_version,
                'runtime_reference' => $snapshot['releases']->runtime_reference,
                'os' => 'linux',
                'arch' => 'amd64',
                'unattended' => true,
                'resource_defaults' => [
                    'cpu_millis' => $resources->cpu_millis,
                    'memory_mb' => $resources->memory_mb,
                    'max_environments' => $resources->max_environments,
                    'environment_type_limits' => $resources->environment_type_limits,
                    'hosting_size_policy' => $resources->hosting_size_policy,
                ],
            ];
            $files = new WorkerPrivateFiles;
            $result = $builder->build($data, $files);
            $archives->store($this->runId, $result['archive']);
            DB::transaction(function () use ($run, $result, $data): void {
                $locked = DB::table('infrastructure_runs')->where('id', $this->runId)->lockForUpdate()->first();
                if (! $locked || $locked->bundle_state !== 'building' || $locked->bootstrap_token_used_at !== null
                    || $locked->worker_connection_id !== null) {
                    throw new WorkerBundleFailure('The provisioning bundle is no longer eligible for publication.');
                }
                $worker = WorkerConnection::create([
                    'name' => $data['name'],
                    'url' => $data['url'],
                    'token' => $result['token'],
                    'tls_identity' => $result['tls_identity'],
                    'source_version' => $data['version'],
                    'bundle_platform' => 'linux/amd64',
                    'tls_expires_at' => now()->addDays(825),
                ]);
                $worker->forceFill(['worker_pool_id' => $run->worker_pool_id])->saveOrFail();
                DB::table('infrastructure_runs')->where('id', $this->runId)->update([
                    'worker_connection_id' => $worker->id,
                    'bundle_state' => 'ready',
                    'bundle_error' => null,
                    'updated_at' => now(),
                ]);
            });
        } catch (Exception $exception) {
            $this->failed($exception);
            $archives->delete($this->runId);
        } finally {
            $files?->clean();
        }
    }

    /**
     * Mark failed builds without persisting exception traces or secret material.
     *
     * @param  Throwable|null  $exception  Original failure, never chained or logged.
     * @return void
     */
    public function failed(#[\SensitiveParameter] ?Throwable $exception): void
    {
        $message = $exception instanceof WorkerBundleFailure
            ? $exception->getMessage()
            : 'Worker bundle build failed ('.($exception ? class_basename($exception) : 'queue failure').').';
        report(new WorkerBundleFailure($message));
        DB::table('infrastructure_runs')->where('id', $this->runId)->whereIn('bundle_state', ['queued', 'building'])
            ->update(['bundle_state' => 'failed', 'bundle_error' => $message, 'updated_at' => now()]);
        app(WorkerBundleArchive::class)->delete($this->runId);
        app(AlertEvents::class)->infrastructure($this->runId, AlertType::InfrastructureFailed);
    }
}
