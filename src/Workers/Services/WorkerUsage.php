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
     *
     * @param  int  $workerId  Source or destination worker.
     * @param  string|null  $organizationId  Optional owning organization.
     * @return bool Whether sites or unfinished purchases retain this worker.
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

        $ids = $this->siteIds($workerId);

        return $organizationId === null ? $ids !== []
            : Site::whereIn('id', $ids)->where('organization_id', $organizationId)->exists();
    }

    /**
     * Include installed environments and retained recovery or sync placements.
     *
     * @param  int  $workerId  Source or destination worker.
     * @return array<int, string|null> Retained logical sites; null preserves unresolved recovery ownership.
     */
    public function siteIds(int $workerId): array
    {
        $ids = SiteEnvironment::where('worker_connection_id', $workerId)->pluck('site_id')->all();
        $recoveries = SiteRecovery::whereIn('state', ['queued', 'running', 'unknown', 'failed']);
        foreach ($recoveries->cursor() as $recovery) {
            if ($recovery->destination_worker_id === $workerId) {
                $ids[] = $recovery->site_id;
            }
            foreach ($recovery->environments ?? [] as $environment) {
                if ((int) ($environment['worker_id'] ?? 0) === $workerId) {
                    $ids[] = $recovery->site_id;
                }
            }
        }
        $syncs = SiteSyncRun::whereIn('state', ['queued', 'running', 'unknown', 'failed'])->whereNotNull('placement');
        foreach ($syncs->cursor() as $sync) {
            foreach ($sync->placement ?? [] as $environment) {
                if ((int) ($environment['worker_connection_id'] ?? 0) === $workerId) {
                    $ids[] = $sync->site_id;
                }
            }
        }

        return array_values(array_unique($ids));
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
