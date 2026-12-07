<?php

namespace MM\Aeris\Alerts\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use MM\Aeris\Support\Models;

class AlertSubscription extends Model
{
    protected $guarded = ['id'];

    /**
     * Decode the explicitly selected event names.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['events' => 'array', 'organization_id' => 'integer'];
    }

    /**
     * Resolve the current account, including host model extensions.
     *
     * @return BelongsTo
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(Models::user());
    }
}
