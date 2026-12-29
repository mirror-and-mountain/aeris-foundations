<?php

namespace MM\Aeris\Sites\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use MM\Aeris\Support\Concerns\TransactionalModelEvents;

class SiteSyncRun extends Model
{
    use HasUuids, TransactionalModelEvents;

    protected $fillable = ['site_id', 'source', 'destination', 'state', 'cancel_requested', 'error', 'error_code', 'error_detail', 'failure_count', 'failing_since', 'finished_at',
        'selection', 'placement', 'phase', 'safety_backup_id', 'operation_generation'];

    /**
     * Interpret persisted consent and completion metadata.
     *
     * @return array<string, string> The execution casts.
     */
    protected function casts(): array
    {
        return ['failure_count' => 'integer', 'failing_since' => 'datetime', 'cancel_requested' => 'boolean', 'finished_at' => 'datetime',
            'selection' => 'array', 'placement' => 'array', 'operation_generation' => 'integer'];
    }
}
