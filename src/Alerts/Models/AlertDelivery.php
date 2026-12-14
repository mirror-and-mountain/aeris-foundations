<?php

namespace MM\Aeris\Alerts\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class AlertDelivery extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    /**
     * Decode the safe event snapshot and delivery timestamps.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['context' => 'array', 'user_id' => 'integer', 'portal_user_id' => 'integer', 'organization_id' => 'integer',
            'next_attempt_at' => 'datetime', 'leased_until' => 'datetime', 'started_at' => 'datetime', 'sent_at' => 'datetime'];
    }
}
