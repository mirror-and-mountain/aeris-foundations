<?php

namespace MM\Aeris\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use MM\Aeris\Models\Site;
use MM\Aeris\Services\SiteEnvironmentOperations;
use MM\Aeris\Support\Copy;
use RuntimeException;
use Throwable;

class ReconcileSiteEnvironment implements ShouldQueue
{
    use Queueable;

    public int $tries = 120;

    public int $timeout = 180;

    public int $backoff = 10;

    /**
     * Retain only durable identifiers, never provisioning passwords or SSH keys.
     *
     * @param  int  $siteId  The logical site.
     * @param  int  $environmentId  The confirmed worker reservation.
     * @return void
     */
    public function __construct(public int $siteId, public int $environmentId) {}

    /**
     * Wait for provisioning and then reconcile managed environment configuration.
     *
     * @param  SiteEnvironmentOperations  $operations  The worker operations service.
     * @return void
     */
    public function handle(SiteEnvironmentOperations $operations): void
    {
        $connection = $this->job?->getConnectionName() ?? $this->connection ?? config('queue.default');
        $retryAfter = config('queue.connections.'.$connection.'.retry_after');
        if (is_int($retryAfter) && $retryAfter <= $this->timeout) {
            throw new RuntimeException(Copy::text('messages.reconcile-site-environment.queue-retry-after-must-exceed-180-seconds-4e5c254'));
        }
        $site = Site::find($this->siteId);
        $environment = $site?->environments()->find($this->environmentId);
        if ($environment === null) {
            Log::info('Managed reconciliation cancelled because its site or environment was deleted.', [
                'site_id' => $this->siteId, 'environment_id' => $this->environmentId,
            ]);

            return;
        }
        $environment = $operations->refresh($environment);
        if (in_array($environment->status, ['provisioning', 'operating'], true)) {
            $this->release(5);

            return;
        }
        if ($environment->status !== 'ready') {
            throw new RuntimeException(Copy::text('messages.reconcile-site-environment.environment-provisioning-did-not-reach-running-inspect-8badac6'));
        }
        $result = $operations->apply($site);
        if ($result['pending'] !== []) {
            $this->release(5);
        }
    }

    /**
     * Surface exhausted provisioning or reconciliation failures on the site record.
     *
     * @param  Throwable|null  $exception  The queue failure.
     * @return void
     */
    public function failed(?Throwable $exception): void
    {
        Site::whereKey($this->siteId)->update([
            'sync_error' => Copy::text('messages.reconcile-site-environment.managed-environment-configuration-could-not-be-completed-dff9876'),
            'sync_applied_at' => null,
        ]);
    }
}
