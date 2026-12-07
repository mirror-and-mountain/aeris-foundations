<?php

namespace MM\Aeris\Demos\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class DemoRequest extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected $hidden = ['idempotency_hash'];

    /**
     * Cast durable request snapshots and deadlines.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'api_token_id' => 'integer', 'source_site_id' => 'integer', 'source_environment_id' => 'integer',
            'site_id' => 'integer', 'worker_connection_id' => 'integer', 'resources' => 'array',
            'reset_tables' => 'array', 'lifetime_seconds' => 'integer', 'provision_by' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
        ];
    }
}
