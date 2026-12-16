<?php

namespace MM\Aeris\Portal\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use MM\Aeris\Backups\Models\SiteBackup;
use MM\Aeris\Sites\Models\RuntimeUpgradeRun;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Sites\Models\SiteRecovery;
use MM\Aeris\Sites\Models\SiteSyncRun;
use MM\Aeris\Workers\Services\WorkerVersion;
use Throwable;

class OperationTelemetry
{
    private const STATES = ['reserved', 'submitted', 'queued', 'running', 'transferring', 'ready', 'succeeded', 'failed', 'unknown', 'cancelled', 'settled'];

    private const PHASES = ['queued', 'running', 'safety_backup', 'synchronizing', 'backing_up', 'uploading', 'restoring',
        'routing', 'awaiting_routing', 'complete', 'released', 'transferring', 'failed', 'succeeded', 'cancelled',
        'cancellation_requested', 'packaging', 'stopping', 'starting', 'dumping', 'archiving', 'preparing', 'pausing', 'resuming', 'cleanup',
        'fencing', 'exporting', 'awaiting_credentials', 'creating', 'reserved', 'submitting', 'submitting recovery',
        'queued recovery', 'unconfirmed', 'awaiting emergency inspection', 'cancelled by emergency stop', 'cancelled before acceptance',
        'confirming', 'creating safety backup', 'verifying safety backup', 'stopping environment', 'preparing fresh database',
        'starting fresh database', 'importing safety backup', 'starting site', 'verifying recovery backup',
        'stopping environment for recovery', 'preparing recovery database', 'starting recovery database',
        'importing recovery database', 'restoring backup files'];

    /**
     * Observe committed operation transitions without recording worker output.
     *
     * @return void
     */
    public static function observe(): void
    {
        SiteEnvironment::created(function (SiteEnvironment $environment): void {
            if ($environment->status === 'provisioning' && ! $environment->worker_claim_confirmed) {
                self::provisioning($environment, 'requested');
            }
        });
        SiteEnvironment::updated(function (SiteEnvironment $environment): void {
            if ($environment->getOriginal('status') !== 'provisioning') {
                return;
            }
            if ($environment->wasChanged('status') && in_array($environment->status, ['ready', 'failed'], true)) {
                $event = $environment->status === 'ready' ? 'succeeded'
                    : ($environment->worker_claim_confirmed ? 'failed' : 'unconfirmed');
                self::provisioning($environment, $event);
            } elseif ($environment->wasChanged('worker_claim_confirmed') && $environment->worker_claim_confirmed) {
                self::provisioning($environment, 'started');
            }
        });
        foreach ([SiteBackup::class, SiteSyncRun::class, SiteRecovery::class, RuntimeUpgradeRun::class] as $class) {
            $class::created(fn (Model $model) => self::model($model, 'requested'));
            $class::updated(function (Model $model): void {
                $preflightFailed = $model instanceof RuntimeUpgradeRun && $model->state === 'reserved'
                    && $model->wasChanged('error') && $model->error;
                if (! $model->wasChanged(['state', 'phase', 'cancel_requested', 'transfer_cancel_requested_at']) && ! $preflightFailed) {
                    return;
                }
                $state = $model->getAttribute('state');
                $cancel = ($model->wasChanged('cancel_requested') && $model->getAttribute('cancel_requested'))
                    || ($model->wasChanged('transfer_cancel_requested_at') && $model->getAttribute('transfer_cancel_requested_at'));
                $event = $cancel ? 'cancellation_requested' : match ($state) {
                    'failed' => 'failed', 'cancelled' => 'cancelled', 'ready', 'succeeded' => 'succeeded',
                    'unknown', 'settled' => 'unconfirmed', default => $model->wasChanged('state') && $state === 'running' ? 'started' : 'phase',
                };
                if ($preflightFailed) {
                    $event = 'failed';
                }
                if ($model instanceof RuntimeUpgradeRun && $model->recovery_id !== null) {
                    if ($model->wasChanged('recovery_id')) {
                        $event = 'recovery_requested';
                    } elseif ($state === 'succeeded' && $model->outcome === 'recovered') {
                        $event = 'recovered';
                    }
                }
                self::model($model, $event);
            });
        }
    }

    /**
     * Record provisioning observations without worker output or credentials.
     *
     * @param  SiteEnvironment  $environment  Reserved environment.
     * @param  string  $event  Recorded provisioning transition.
     * @return void
     */
    private static function provisioning(SiteEnvironment $environment, string $event): void
    {
        self::afterCommit(['event' => $event, 'operation' => 'provisioning',
            'site_id' => $environment->site_id, 'environment_id' => self::id($environment->id),
            'worker_id' => self::id($environment->worker_connection_id)], in_array($event, ['failed', 'unconfirmed'], true));
    }

    /**
     * Capture allowlisted operation metadata for writing after its transaction commits.
     *
     * @param  Model  $model  Operation snapshot.
     * @param  string  $event  Recorded transition.
     * @return void
     */
    public static function model(Model $model, string $event): void
    {
        $type = match (true) {
            $model instanceof SiteBackup => 'backup',
            $model instanceof SiteSyncRun => 'sync',
            $model instanceof SiteRecovery => in_array($model->kind, ['restore', 'clone', 'migration', 'fresh'], true) ? $model->kind : 'recovery',
            $model instanceof RuntimeUpgradeRun => 'runtime',
            default => null,
        };
        if ($type === null) {
            return;
        }
        $id = (string) $model->getKey();
        $context = [
            'event' => $event, 'operation' => $type,
            'operation_id' => preg_match('/\A[0-9a-f-]{36}\z/i', $id) ? $id : null,
            'site_id' => Str::isUlid($model->getAttribute('site_id')) ? $model->getAttribute('site_id') : null,
            'environment_id' => self::id($model->getAttribute('site_environment_id')),
            'worker_id' => self::id($model->getAttribute('worker_connection_id') ?? $model->getAttribute('destination_worker_id')),
            'state' => self::known($model->getAttribute('state') ?? 'queued', self::STATES),
            'phase' => self::known($model->getAttribute('phase') ?? 'queued', self::PHASES),
        ];
        if ($model instanceof RuntimeUpgradeRun) {
            foreach (['previous_version', 'version'] as $field) {
                $value = $model->getAttribute($field);
                $context[$field] = is_string($value) && WorkerVersion::valid($value) ? $value : null;
            }
            $context['outcome'] = self::known($model->outcome, ['upgraded', 'recovered']);
            $context['recovery'] = $model->recovery_id !== null;
        }
        if ($model instanceof SiteSyncRun || $model instanceof SiteRecovery) {
            $placements = $model instanceof SiteSyncRun ? $model->placement : $model->environments;
            $context['environment_ids'] = [];
            $context['worker_ids'] = [];
            foreach (is_array($placements) ? array_slice($placements, 0, 16) : [] as $placement) {
                if (! is_array($placement)) {
                    continue;
                }
                $environment = self::id($placement['id'] ?? $placement['environment_id'] ?? $placement['source_environment_id'] ?? null);
                $worker = self::id($placement['worker_connection_id'] ?? $placement['worker_id'] ?? null);
                if ($environment !== null) {
                    $context['environment_ids'][] = $environment;
                }
                if ($worker !== null) {
                    $context['worker_ids'][] = $worker;
                }
            }
        }
        self::afterCommit($context, in_array($event, ['failed', 'unconfirmed', 'monitoring_failed'], true));
    }

    /**
     * Record a site lifecycle transition without worker output.
     *
     * @param  string  $event  Recorded transition.
     * @param  string  $action  Requested action.
     * @param  string  $siteId  Site ULID.
     * @param  int|null  $environmentId  Selected environment.
     * @param  int|null  $workerId  Selected worker.
     * @return void
     */
    public static function lifecycle(string $event, string $action, string $siteId, ?int $environmentId, ?int $workerId): void
    {
        if (! in_array($event, ['requested', 'succeeded', 'failed'], true) || ! in_array($action, ['start', 'stop', 'remove'], true)) {
            return;
        }
        self::afterCommit(['event' => $event, 'operation' => 'lifecycle', 'action' => $action,
            'site_id' => $siteId, 'environment_id' => $environmentId, 'worker_id' => $workerId], $event === 'failed');
    }

    public static function rpc(string $method, string $path, ?int $workerId, ?int $status, int $durationMs): void
    {
        $path = preg_replace('#\A/v1/sites/[^/]+#', '/v1/sites/{environment}', $path);
        $path = preg_replace('#/(backups|restores|environment-sync)/[^/]+#', '/$1/{operation}', $path);
        $allowed = ['v1', 'sites', '{environment}', 'start', 'stop', 'remove', 'abort', 'resources', 'resource-plan',
            'refresh-wordpress', 'wordpress-administrators', 'ssh', 'automation', 'theme-editor', 'browser', 'desktop',
            'environment-sync', '{operation}', 'restore', 'cancel', 'tables', 'environment-config', 'address',
            'ingress', 'backups', 'restores', 'bundle', 'worker', 'updates', 'cloudflare', 'connector',
            'distributed-sync', 'fence', 'status', 'export', 'seed-export', 'import', 'release', 'seed-cancel', 'uptime'];
        if (! str_starts_with($path, '/v1/') || array_diff(explode('/', ltrim($path, '/')), $allowed) !== []) {
            $path = '/v1/other';
        }
        self::write(['event' => $status !== null && $status < 400 ? 'succeeded' : 'failed', 'operation' => 'worker_rpc',
            'method' => in_array($method, ['GET', 'POST', 'PUT', 'DELETE'], true) ? $method : 'OTHER',
            'path' => $path, 'worker_id' => $workerId, 'http_status' => $status, 'duration_ms' => max(0, $durationMs)], $status === null || $status >= 400);
    }

    private static function id(mixed $value): ?int
    {
        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    private static function known(mixed $value, array $allowed): string
    {
        return is_string($value) && in_array($value, $allowed, true) ? $value : 'other';
    }

    private static function afterCommit(array $context, bool $warning): void
    {
        DB::afterCommit(fn () => self::write($context, $warning));
    }

    private static function write(array $context, bool $warning): void
    {
        try {
            LocalAuditLog::write('aeris-operations', 'Portal operation', $context, $warning);
        } catch (Throwable) {
            error_log('Aeris operation telemetry could not be written.');
        }
    }
}
