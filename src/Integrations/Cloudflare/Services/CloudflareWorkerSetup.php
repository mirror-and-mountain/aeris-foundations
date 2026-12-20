<?php

namespace MM\Aeris\Integrations\Cloudflare\Services;

use Illuminate\Support\Facades\DB;
use MM\Aeris\Integrations\Cloudflare\Exceptions\CloudflareOperationException;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareDeployment;
use MM\Aeris\Sites\Models\SiteRecovery;
use MM\Aeris\Sites\Services\EnvironmentHostnames;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Models\WorkerConnection;

class CloudflareWorkerSetup
{
    /**
     * Prepare and independently verify a worker's managed routing before enabling it.
     *
     * @param  WorkerConnection  $worker  Registered worker.
     * @return void
     */
    public function prepare(WorkerConnection $worker): void
    {
        $api = app(CloudflareApi::class);
        if (SiteRecovery::where('destination_worker_id', $worker->id)->whereIn('state', ['queued', 'running', 'unknown', 'failed'])->exists()) {
            throw new CloudflareOperationException(Copy::text('pages.workers.routing.errors.recovery-active'));
        }
        if (! $api->automaticDomains()) {
            throw new CloudflareOperationException(Copy::text('pages.workers.routing.errors.service-disabled'));
        }
        if (! is_string($api->setting('zone_name')) || ! app(EnvironmentHostnames::class)->validBaseDomain($api->setting('zone_name'))) {
            throw new CloudflareOperationException(Copy::text('pages.workers.routing.errors.zone-unverified'));
        }
        app(CloudflareRouting::class)->ensureWorkerTunnel($worker->id);
        app(CloudflareWorkerCompatibility::class)->check($worker->fresh());
        app(CloudflareSettingsLock::class)->synchronized(fn () => DB::transaction(function () use ($worker, $api): void {
            $current = WorkerConnection::lockForUpdate()->findOrFail($worker->id);
            if (SiteRecovery::where('destination_worker_id', $current->id)->whereIn('state', ['queued', 'running', 'unknown', 'failed'])->exists()) {
                throw new CloudflareOperationException(Copy::text('pages.workers.routing.errors.recovery-active'));
            }
            if (! $api->automaticDomains()) {
                throw new CloudflareOperationException(Copy::text('pages.workers.routing.errors.service-disabled'));
            }
            $deployment = CloudflareDeployment::where('worker_connection_id', $current->id)->lockForUpdate()->first();
            if ($current->cloudflare_compatible !== true || $current->cloudflare_checked_at === null
                || $current->cloudflare_checked_at->lt(now()->subMinutes(5))
                || $deployment?->tunnel_id === null || ! in_array($deployment->state, ['configured', 'running'], true)
                || $deployment->account_id !== $api->setting('account_id') || $deployment->zone_id !== $api->setting('zone_id')
                || ! ($current->cloudflare_connector_status['running'] ?? false)
                || ($current->cloudflare_connector_status['tunnel_id'] ?? null) !== $deployment->tunnel_id) {
                throw new CloudflareOperationException(Copy::text('pages.workers.routing.errors.connector-unconfirmed'));
            }
            $current->forceFill(['cloudflare_enabled' => true])->saveOrFail();
        }), 'worker', 'pages.workers.routing.errors.settings-busy');
    }
}
