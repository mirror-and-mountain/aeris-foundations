<?php

namespace MM\Aeris\Integrations\Cloudflare\Services;

use Illuminate\Support\Facades\DB;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareDeployment;
use MM\Aeris\Sites\Services\EnvironmentHostnames;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Services\AerisWorker;
use RuntimeException;

class CloudflareWorkerCompatibility
{
    /**
     * Read a recent observation without making page rendering contact every worker.
     *
     * @param  WorkerConnection  $worker  Registered worker.
     * @return array{compatible: bool|null, message: string, checked_at: string|null, mode: string, operational: bool, routing_message: string, can_create_tunnel: bool} Current observation and addressing policy.
     */
    public function status(WorkerConnection $worker): array
    {
        $compatible = $worker->cloudflare_compatible;
        if ($worker->cloudflare_checked_at === null || $worker->cloudflare_checked_at->lt(now()->subMinutes(5))) {
            $compatible = null;
            $message = Copy::text('pages.workers.compatibility.stale');
        } elseif ($compatible === null) {
            $message = $worker->cloudflare_error ?? Copy::text('pages.workers.compatibility.unknown');
        } else {
            $message = $compatible
                ? Copy::text('pages.workers.compatibility.compatible')
                : Copy::text('pages.workers.compatibility.incompatible');
        }

        $api = app(CloudflareApi::class);
        $enabled = $api->workerDomains($worker->id);
        $deployment = CloudflareDeployment::where('worker_connection_id', $worker->id)->first();
        $connector = $worker->cloudflare_connector_status ?? [];
        $operational = $enabled && $compatible === true && $deployment?->tunnel_id !== null
            && in_array($deployment->state, ['configured', 'running'], true)
            && is_string($api->setting('zone_name')) && app(EnvironmentHostnames::class)->validBaseDomain($api->setting('zone_name'))
            && $deployment->account_id === $api->setting('account_id') && $deployment->zone_id === $api->setting('zone_id')
            && ($connector['running'] ?? false) && ($connector['tunnel_id'] ?? null) === $deployment->tunnel_id;

        return ['compatible' => $compatible, 'message' => $message,
            'checked_at' => $worker->cloudflare_checked_at?->toIso8601String(),
            'mode' => $enabled ? 'cloudflare' : 'local', 'operational' => $operational,
            'can_create_tunnel' => $api->automaticDomains() && $compatible === true && $deployment === null
                && ! $worker->cloudflareTunnel()->exists()
                && ($connector['running'] ?? null) === false
                && array_key_exists('tunnel_id', $connector) && $connector['tunnel_id'] === null,
            'routing_message' => Copy::text('pages.workers.routing.'.(! $enabled ? 'local' : ($operational ? 'operational' : 'not-operational')))];
    }

    /**
     * Ask the worker whether cloudflared is available to its service account.
     *
     * @param  WorkerConnection  $worker  Worker to contact using its saved credentials.
     * @return array{compatible: bool|null, message: string, checked_at: string|null, mode: string, operational: bool, routing_message: string, can_create_tunnel: bool} Explicit compatibility and routing result.
     */
    public function check(WorkerConnection $worker): array
    {
        $status = null;
        $error = null;
        try {
            $status = AerisWorker::forConnection($worker)->connectorStatus();
        } catch (RuntimeException $exception) {
            report($exception);
            $error = Copy::text('pages.workers.compatibility.failed');
        }
        $current = DB::transaction(function () use ($worker, $status, $error): WorkerConnection {
            $current = WorkerConnection::lockForUpdate()->findOrFail($worker->id);
            abort_unless(hash_equals($this->fingerprint($worker), $this->fingerprint($current)), 409,
                Copy::text('messages.shared.guards.the-worker-connection-changed-during-the-check'));
            $current->forceFill(['cloudflare_compatible' => $status['available'] ?? null,
                'cloudflare_checked_at' => now(), 'cloudflare_connector_status' => $status,
                'cloudflare_error' => $error])->saveOrFail();

            return $current;
        });

        return $this->status($current);
    }

    /**
     * Reject stale observations when a worker's endpoint or credentials change.
     *
     * @param  WorkerConnection  $worker  Registered worker.
     * @return string Non-secret connection fingerprint.
     */
    private function fingerprint(WorkerConnection $worker): string
    {
        return hash('sha256', $worker->url.'|'
            .$worker->getRawOriginal('token').'|'.$worker->getRawOriginal('tls_identity'));
    }
}
