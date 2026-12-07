<?php

namespace MM\Aeris\Sites\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use MM\Aeris\Alerts\AlertType;
use MM\Aeris\Alerts\Services\AlertEvents;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Services\AerisWorker;
use RuntimeException;

class EnvironmentUptime
{
    /**
     * Save a monitoring revision on a new or transaction-locked environment.
     *
     * @param  SiteEnvironment  $environment  Reserved or locked environment.
     * @param  bool  $enabled  Explicit monitoring preference.
     * @return void
     */
    public function setEnabled(SiteEnvironment $environment, bool $enabled): void
    {
        if ((bool) $environment->uptime_enabled !== $enabled) {
            $environment->forceFill(['uptime_enabled' => $enabled, 'uptime_token' => (string) Str::uuid(),
                'uptime_sequence' => 0, 'uptime_status' => null, 'uptime_error' => null,
                'status_revision' => $environment->status_revision + 1, 'status_check_due_at' => now()])->saveOrFail();
        }
    }

    /**
     * Reconcile a preference revision with the worker outside database locks.
     *
     * @param  SiteEnvironment  $environment  Fenced monitoring snapshot.
     * @param  AerisWorker  $worker  Its owning worker.
     * @param  array<string, mixed>|null  $status  Optional capability/status from the site response.
     * @return array{status: ?array, error: ?string}
     */
    public function poll(SiteEnvironment $environment, AerisWorker $worker, ?array $status): array
    {
        if ($environment->uptime_token === null || ($status === null && ! $environment->uptime_enabled)) {
            return ['status' => null, 'error' => null];
        }
        try {
            if ($status === null) {
                throw new RuntimeException('Worker does not support down detection.');
            }
            if (($status['token'] ?? null) !== $environment->uptime_token || $status['enabled'] !== $environment->uptime_enabled) {
                $status = $worker->configureUptime($environment->worker_site_slug, $environment->uptime_enabled,
                    $environment->uptime_token, $environment->url);
            }

            return ['status' => $status, 'error' => null];
        } catch (RuntimeException $exception) {
            report(new RuntimeException('Environment '.$environment->id.' down detection could not be reconciled ('.class_basename($exception).'). Check worker connectivity and monitoring support.'));

            return ['status' => null, 'error' => Copy::text('messages.alerts.uptime-unavailable')];
        }
    }

    /**
     * Consume retained transitions once, within the environment observation transaction.
     *
     * @param  SiteEnvironment  $environment  Locked and identity-checked current record.
     * @param  array{status: ?array, error: ?string}  $observation  Validated worker response.
     * @return void
     */
    public function apply(SiteEnvironment $environment, array $observation): void
    {
        $status = $observation['status'];
        $error = $observation['error'];
        if ($error !== null || $status === null) {
            $environment->forceFill(['uptime_error' => $error])->save();

            return;
        }
        $workerChanged = isset($environment->uptime_status['worker_connection_id'])
            && $environment->uptime_status['worker_connection_id'] !== $environment->worker_connection_id;
        if (($status['token'] ?? null) !== $environment->uptime_token || $status['enabled'] !== $environment->uptime_enabled
            || (! $workerChanged && $status['sequence'] < $environment->uptime_sequence)) {
            $environment->forceFill(['uptime_error' => Copy::text('messages.alerts.uptime-unavailable')])->save();
            report(new RuntimeException('Environment '.$environment->id.' returned an inconsistent down-detection revision.'));

            return;
        }
        $lastSequence = $workerChanged ? 0 : $environment->uptime_sequence;
        foreach ($status['transitions'] as $transition) {
            if ($transition['sequence'] <= $lastSequence || ! $environment->uptime_enabled) {
                continue;
            }
            if ($transition['sequence'] !== $lastSequence + 1) {
                $error = Copy::text('messages.alerts.uptime-history-gap');
                report(new RuntimeException('Environment '.$environment->id.' down-detection history has a gap.'));
            }
            app(AlertEvents::class)->environment($environment,
                $transition['state'] === 'down' ? AlertType::EnvironmentDown : AlertType::EnvironmentRecovered,
                'uptime:'.$environment->worker_connection_id.':'.$environment->uptime_token.':'.$transition['sequence'],
                ['occurred_at' => $transition['at'], 'uptime_token' => $environment->uptime_token]);
            $lastSequence = $transition['sequence'];
        }
        $environment->forceFill(['uptime_status' => $status + ['worker_connection_id' => $environment->worker_connection_id, 'observed_at' => now()->toIso8601String()],
            'uptime_sequence' => $status['sequence'], 'uptime_error' => $error])->save();
    }

    /**
     * Distinguish stale observations from a confirmed healthy application.
     *
     * @param  SiteEnvironment  $environment  Displayed record.
     * @return string Editable display-state key.
     */
    public static function displayState(SiteEnvironment $environment): string
    {
        if (! $environment->uptime_enabled) {
            return 'disabled';
        }
        if ($environment->uptime_error || $environment->status_check_error) {
            return 'unknown';
        }
        $status = $environment->uptime_status;
        if ($status === null || ($status['token'] ?? null) !== $environment->uptime_token) {
            return 'pending';
        }
        if (($status['worker_connection_id'] ?? null) !== $environment->worker_connection_id) {
            return 'pending';
        }
        $checkedAt = $status['checked_at'] ?? $status['observed_at'] ?? null;
        if ($checkedAt !== null && CarbonImmutable::parse($checkedAt)->lt(now()->subMinutes(5))) {
            return 'unknown';
        }

        return $status['state'];
    }
}
