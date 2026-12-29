<?php

namespace MM\Aeris\Sites\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class RuntimeUpgradeRun extends Model
{
    use HasUuids;

    protected $fillable = ['site_id', 'organization_id', 'site_environment_id', 'worker_connection_id', 'worker_site_slug',
        'version', 'reference', 'previous_version', 'previous_reference', 'placement', 'state', 'phase',
        'outcome', 'recovery_id', 'error', 'error_code', 'error_detail', 'failure_count', 'failing_since'];

    /**
     * Decode the exact reserved environment placement.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['failure_count' => 'integer', 'failing_since' => 'datetime', 'organization_id' => 'string', 'worker_connection_id' => 'integer', 'placement' => 'array'];
    }
}
