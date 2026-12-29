<?php

namespace MM\Aeris\Workers\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use MM\Aeris\Alerts\AlertType;
use MM\Aeris\Alerts\Services\AlertEvents;
use RuntimeException;
use stdClass;

class InfrastructureEvents
{
    /**
     * Record an authenticated, replay-stable connector event without declaring readiness.
     *
     * @param  stdClass  $identity  Run authenticated from GitHub OIDC.
     * @param  array<string, mixed>  $event  Untrusted event payload.
     * @return string Confirmed event identifier.
     */
    public function record(stdClass $identity, array $event): string
    {
        $required = ['contract_version', 'event_id', 'request_id', 'pool_id', 'phase', 'provider'];
        $optional = ['provider_server_id', 'provider_build_id', 'worker_api_url', 'error_code'];
        if (array_diff($required, array_keys($event)) || array_diff(array_keys($event), [...$required, ...$optional])
            || ($event['contract_version'] ?? null) !== 1 || ! is_string($event['event_id'] ?? null)
            || ! Str::isUuid($event['event_id']) || strtolower($event['event_id']) !== $event['event_id']
            || ($event['request_id'] ?? null) !== $identity->id || ! is_int($event['pool_id'] ?? null)
            || $event['pool_id'] !== (int) $identity->worker_pool_id
            || ! in_array($event['phase'] ?? null, ['requested', 'infrastructure_created', 'installation_started',
                'installation_reported', 'failed', 'uncertain'], true)) {
            throw new RuntimeException('Invalid provisioning event.', 422);
        }
        foreach (['provider', 'provider_server_id', 'provider_build_id', 'error_code'] as $name) {
            if (array_key_exists($name, $event) && (! is_string($event[$name])
                || ! preg_match('/\A[A-Za-z0-9][A-Za-z0-9_-]{0,63}\z/', $event[$name]))) {
                throw new RuntimeException('Invalid provisioning event.', 422);
            }
        }
        if (in_array($event['phase'], ['infrastructure_created', 'installation_started', 'installation_reported'], true)
            && (! isset($event['provider_server_id']) || ! isset($event['worker_api_url']))) {
            throw new RuntimeException('Invalid provisioning event.', 422);
        }
        if (in_array($event['phase'], ['failed', 'uncertain'], true) && ! isset($event['error_code'])) {
            throw new RuntimeException('Invalid provisioning event.', 422);
        }
        if (isset($event['worker_api_url'])) {
            $profile = json_decode($identity->profile_payload ?? '', true);
            $port = $profile['worker']['api_port'] ?? null;
            $ip = explode('/', $identity->private_address, 2)[0];
            if (! is_int($port) || $port < 1024 || $port > 65535
                || $event['worker_api_url'] !== 'https://'.$ip.':'.$port) {
                throw new RuntimeException('Invalid provisioning event.', 422);
            }
        }
        ksort($event);
        $payload = json_encode($event, JSON_THROW_ON_ERROR);

        $recorded = DB::transaction(function () use ($identity, $event, $payload): string {
            $run = DB::table('infrastructure_runs')->where('id', $identity->id)->lockForUpdate()->first();
            if (! $run || $run->operation !== 'provision' || $run->run_id !== $identity->run_id
                || $run->ref !== $identity->ref || $run->commit_sha !== $identity->commit_sha
                || $run->repository !== $identity->repository
                || $run->workflow !== $identity->workflow || $run->environment !== $identity->environment
                || $run->worker_pool_id !== $identity->worker_pool_id || $run->private_address !== $identity->private_address
                || $run->profile_payload !== $identity->profile_payload) {
                throw new RuntimeException('The provisioning run changed; inspect it before retrying.', 409);
            }
            $existing = DB::table('infrastructure_run_events')->where('id', $event['event_id'])->first();
            if ($existing) {
                if ($existing->infrastructure_run_id !== $run->id || $existing->payload !== $payload) {
                    throw new RuntimeException('The provisioning event conflicts with an earlier event.', 409);
                }

                return $event['event_id'];
            }
            if (! in_array($run->status, ['queued', 'in_progress', 'waiting', 'requested'], true)) {
                throw new RuntimeException('The provisioning run has finished; inspect its outcome before retrying.', 409);
            }
            if (DB::table('infrastructure_run_events')->where('infrastructure_run_id', $run->id)
                ->where('phase', $event['phase'])->exists()) {
                throw new RuntimeException('The provisioning phase was already recorded.', 409);
            }
            $allowed = match ($run->provisioning_phase) {
                null => ['requested', 'failed', 'uncertain'],
                'requested' => ['infrastructure_created', 'failed', 'uncertain'],
                'infrastructure_created' => ['installation_started', 'failed', 'uncertain'],
                'installation_started' => ['installation_reported', 'failed', 'uncertain'],
                default => [],
            };
            if (! in_array($event['phase'], $allowed, true)) {
                throw new RuntimeException('The provisioning event is out of order.', 409);
            }
            $previous = DB::table('infrastructure_run_events')->where('infrastructure_run_id', $run->id)->get();
            foreach ($previous as $item) {
                $prior = json_decode($item->payload, true, flags: JSON_THROW_ON_ERROR);
                foreach (['provider', 'provider_server_id', 'provider_build_id', 'worker_api_url'] as $field) {
                    if (isset($prior[$field], $event[$field]) && $prior[$field] !== $event[$field]) {
                        throw new RuntimeException('The provisioning identity changed between events.', 409);
                    }
                }
            }
            DB::table('infrastructure_run_events')->insert(['id' => $event['event_id'], 'infrastructure_run_id' => $run->id,
                'phase' => $event['phase'], 'payload' => $payload, 'created_at' => now()]);
            DB::table('infrastructure_runs')->where('id', $run->id)->update([
                'provisioning_phase' => $event['phase'], 'updated_at' => now(),
            ]);

            return $event['event_id'];
        });
        if (in_array($event['phase'], ['failed', 'uncertain'], true)) {
            app(AlertEvents::class)->infrastructure($identity->id, AlertType::InfrastructureFailed);
        }

        return $recorded;
    }
}
