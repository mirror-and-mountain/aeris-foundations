<?php

namespace MM\Aeris\Backups\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use MM\Aeris\Backups\Models\SiteBackup;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Support\Copy;
use Throwable;

class ScheduledSiteBackups
{
    public const ENVIRONMENTS = ['development', 'staging', 'production'];

    public static function policies(): array
    {
        $saved = PortalSetting::current()->backup_policies ?? [];
        $policies = [];
        foreach (self::ENVIRONMENTS as $name) {
            $policy = $saved[$name] ?? [];
            $policies[$name] = [
                'frequency_hours' => (int) ($policy['frequency_hours'] ?? 0),
                'max_count' => (int) ($policy['max_count'] ?? 10),
                'max_age_days' => (int) ($policy['max_age_days'] ?? 30),
            ];
        }

        return $policies;
    }

    /**
     * Claim each due interval once. A crash or failed dispatch consumes the interval,
     * rather than risking a second operation whose first dispatch is uncertain.
     */
    public function dispatchDue(): int
    {
        $queued = 0;
        SiteEnvironment::whereIn('name', self::ENVIRONMENTS)->with('site')->orderBy('id')->chunkById(100, function ($environments) use (&$queued): void {
            foreach ($environments as $environment) {
                Cache::lock('scheduled-backup-policy', 1200)->block(5, function () use ($environment, &$queued): void {
                    $claimed = DB::transaction(function () use ($environment): bool {
                        PortalSetting::whereKey(1)->lockForUpdate()->first();
                        $frequency = self::policies()[$environment->name]['frequency_hours'];
                        if ($frequency < 1) {
                            return false;
                        }
                        $attempt = now();

                        return (bool) SiteEnvironment::whereKey($environment->id)
                            ->where(fn ($query) => $query->whereNull('scheduled_backup_attempted_at')
                                ->orWhere('scheduled_backup_attempted_at', '<=', $attempt->copy()->subHours($frequency)))
                            ->update(['scheduled_backup_attempted_at' => $attempt, 'scheduled_backup_error' => Copy::text('pages.settings.backups.started')]);
                    });
                    if (! $claimed) {
                        return;
                    }
                    try {
                        $backup = app(SiteBackups::class)->queue($environment->fresh(), true);
                        $backup = $backup->fresh();
                        $error = $backup->state === 'unknown'
                            ? Copy::text('pages.settings.backups.dispatch-error')
                            : null;
                        SiteEnvironment::whereKey($environment->id)->update(['scheduled_backup_error' => $error]);
                        if ($error === null) {
                            $queued++;
                        }
                    } catch (Throwable $exception) {
                        report($exception);
                        SiteEnvironment::whereKey($environment->id)->update([
                            'scheduled_backup_error' => Copy::text('pages.settings.backups.skipped'),
                        ]);
                    }
                });
            }
        });

        return $queued;
    }

    /**
     * Evaluate again while the backup and its environment retention lock are held.
     */
    public function eligibleForDeletion(SiteBackup $backup): bool
    {
        if ($backup->provenance !== 'scheduled' || $backup->state !== 'ready'
            || $backup->worker_cleanup_pending || $backup->site_environment_id === null || $backup->finished_at === null) {
            return false;
        }
        $policy = self::policies()[$backup->environment] ?? null;
        if ($policy === null || $policy['max_count'] < 1 || $policy['max_age_days'] < 1) {
            return false;
        }
        $ordered = SiteBackup::where('site_environment_id', $backup->site_environment_id)
            ->where('provenance', 'scheduled')->where('state', 'ready')->whereNotNull('finished_at')
            ->orderByDesc('finished_at')->orderByDesc('id')->pluck('id');
        $position = $ordered->search($backup->id);
        if ($position === false || $position === 0) {
            return false;
        }

        return $position >= $policy['max_count'] || $backup->finished_at->lt(now()->utc()->subDays($policy['max_age_days']));
    }

    public function prune(): int
    {
        $deleted = 0;
        SiteBackup::where('provenance', 'scheduled')->where('state', 'ready')
            ->whereNotNull('site_environment_id')->orderBy('id')->chunkById(100, function ($backups) use (&$deleted): void {
                foreach ($backups as $backup) {
                    try {
                        Cache::lock('scheduled-backup-policy', 1200)->block(5, function () use ($backup, &$deleted): void {
                            $removed = DB::transaction(function () use ($backup): bool {
                                if (PortalSetting::whereKey(1)->lockForUpdate()->first() === null) {
                                    return false;
                                }
                                app(SiteBackups::class)->delete($backup, retention: true);

                                return ! SiteBackup::whereKey($backup->id)->exists();
                            });
                            $deleted += (int) $removed;
                        });
                    } catch (Throwable $exception) {
                        report($exception);
                    }
                }
            });

        return $deleted;
    }
}
