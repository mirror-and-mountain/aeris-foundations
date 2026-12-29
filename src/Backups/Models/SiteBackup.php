<?php

namespace MM\Aeris\Backups\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Support\Concerns\TransactionalModelEvents;
use MM\Aeris\Support\Models;

class SiteBackup extends Model
{
    use HasUuids, TransactionalModelEvents;

    protected $fillable = ['organization_id', 'site_id', 'site_environment_id', 'worker_connection_id', 'worker_site_slug', 'site_slug', 'environment',
        'state', 'phase', 'size', 'sha256', 'worker_cleanup_pending', 'error', 'error_code', 'error_detail', 'failure_count', 'failing_since', 'finished_at',
        'reservation_action', 'keep_stopped', 'site_recovery_id', 'storage_disk', 'provenance', 'transfer_cancel_requested_at'];

    /**
     * Cast storage and completion metadata.
     *
     * @return array<string, string> Backup attribute casts.
     */
    protected function casts(): array
    {
        return ['failure_count' => 'integer', 'failing_since' => 'datetime', 'size' => 'integer', 'worker_cleanup_pending' => 'boolean', 'keep_stopped' => 'boolean', 'finished_at' => 'datetime',
            'transfer_cancel_requested_at' => 'datetime'];
    }

    /**
     * Get the owner retained independently of the source site.
     *
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Models::organization());
    }

    /**
     * Get the source site when it still exists.
     *
     * @return BelongsTo<Site, $this>
     */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }
}
