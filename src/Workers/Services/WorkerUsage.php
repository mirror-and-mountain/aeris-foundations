<?php

namespace MM\Aeris\Workers\Services;

use MM\Aeris\Backups\Models\SiteBackup;
use MM\Aeris\CustomerPortal\Models\PortalPurchase;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Sites\Models\SiteRecovery;
use MM\Aeris\Sites\Models\SiteSyncRun;
use MM\Aeris\Workers\Models\WorkerBundleBuild;
use MM\Aeris\Workers\Models\WorkerConnection;

class WorkerUsage
{
    /**
     * Include retained source workers as well as recovery destinations.
     */
    public function hasSites(int $workerId, ?string $organizationId = null): bool
    {
        $purchases = PortalPurchase::where('worker_connection_id', $workerId)
            ->where(fn ($query) => $query->whereNotNull('reserved_slug')->orWhere('hold_release_pending', true));
        if ($organizationId !== null) {
            $purchases->where('organization_id', $organizationId);
        }
        if ($purchases->exists()) {
            return true;
        }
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

    /**
     * Protect uncertain operations and prepared certificate maintenance.
     *
     * @param  WorkerConnection  $worker  Worker to inspect.
     * @return bool Whether retained work prevents retirement or identity changes.
     */
    public function hasPendingWork(WorkerConnection $worker): bool
    {
        return $worker->pending_tls_renewal !== null || SiteBackup::where('worker_connection_id', $worker->id)
            ->where(fn ($query) => $query->where('worker_cleanup_pending', true)
                ->orWhereIn('state', ['queued', 'running', 'transferring', 'unknown', 'failed']))->exists()
            || WorkerBundleBuild::where('worker_connection_id', $worker->id)
                ->where('state', 'ready')->where('expires_at', '>', now())->exists()
            || in_array($worker->update_state, ['accepted', 'running', 'uncertain'], true);
    }
}
