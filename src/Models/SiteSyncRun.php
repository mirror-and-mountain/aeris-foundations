<?php

namespace MM\Aeris\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class SiteSyncRun extends Model
{
    use HasUuids;

    protected $fillable = ['site_id', 'source', 'destination', 'state', 'temporary_ssh', 'cancel_requested', 'ssh_restored', 'error', 'finished_at',
        'selection', 'placement', 'phase', 'safety_backup_id'];

    /**
     * Interpret persisted consent and completion metadata.
     *
     * @return array<string, string> The execution casts.
     */
    protected function casts(): array
    {
        return ['temporary_ssh' => 'boolean', 'cancel_requested' => 'boolean', 'ssh_restored' => 'boolean', 'finished_at' => 'datetime',
            'selection' => 'array', 'placement' => 'array'];
    }
}
