<?php

namespace MM\Aeris\Services;

use MM\Aeris\Models\Site;
use MM\Aeris\Models\SiteBackup;
use MM\Aeris\Models\SiteEnvironment;
use MM\Aeris\Models\SiteRecovery;
use MM\Aeris\Models\SiteSyncRun;
use MM\Aeris\Models\WorkerBundleBuild;
use MM\Aeris\Models\WorkerConnection;

class WorkerUsage
{
    /**
     * Include retained source workers as well as recovery destinations.
     */
    public function hasSites(int $workerId, ?int $organizationId = null): bool
    {
        $environments = SiteEnvironment::where('worker_connection_id', $workerId);
        $recoveries = SiteRecovery::whereIn('state', ['queued', 'running', 'unknown', 'failed']);
        if ($organizationId !== null) {
            $environments->whereHas('site', fn ($query) => $query->where('organization_id', $organizationId));
            $recoveries->whereHas('site', fn ($query) => $query->where('organization_id', $organizationId));
        }
        if ($environments->exists()) {
            return true;
        }

        foreach ($recoveries->cursor() as $recovery) {
            if ($recovery->destination_worker_id === $workerId) {
                return true;
            }
            foreach ($recovery->environments ?? [] as $environment) {
                if ((int) ($environment['worker_id'] ?? 0) === $workerId) {
                    return true;
                }
            }
        }

        $syncs = SiteSyncRun::whereIn('state', ['queued', 'running', 'unknown', 'failed'])->whereNotNull('placement');
        if ($organizationId !== null) {
            $syncs->whereIn('site_id', Site::where('organization_id', $organizationId)->select('id'));
        }
        foreach ($syncs->cursor() as $sync) {
            foreach ($sync->placement ?? [] as $environment) {
                if ((int) ($environment['worker_connection_id'] ?? 0) === $workerId) {
                    return true;
                }
            }
        }

        return false;
    }

    public function hasPendingWork(WorkerConnection $worker): bool
    {
        return SiteBackup::where('worker_connection_id', $worker->id)
            ->where(fn ($query) => $query->where('worker_cleanup_pending', true)
                ->orWhereIn('state', ['queued', 'running', 'transferring', 'unknown', 'failed']))->exists()
            || WorkerBundleBuild::where('worker_connection_id', $worker->id)
                ->where('state', 'ready')->where('expires_at', '>', now())->exists()
            || in_array($worker->update_state, ['accepted', 'running', 'uncertain'], true);
    }
}
