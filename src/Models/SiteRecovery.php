<?php

namespace MM\Aeris\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SiteRecovery extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /**
     * Decode durable progress without storing credentials in operation metadata.
     *
     * @return array<string, string> Native recovery attributes.
     */
    protected function casts(): array
    {
        return ['site_id' => 'integer', 'destination_worker_id' => 'integer', 'environments' => 'array',
            'routing' => 'array', 'manual_routing_confirmed' => 'boolean', 'finished_at' => 'datetime'];
    }
}
