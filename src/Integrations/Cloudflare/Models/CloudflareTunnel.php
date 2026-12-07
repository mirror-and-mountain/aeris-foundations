<?php

namespace MM\Aeris\Integrations\Cloudflare\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use MM\Aeris\Workers\Models\WorkerConnection;

class CloudflareTunnel extends Model
{
    protected $fillable = ['account_id', 'request_key', 'name', 'state'];

    /**
     * Get the associated worker connection.
     *
     * @return BelongsTo<WorkerConnection, $this>
     */
    public function workerConnection(): BelongsTo
    {
        return $this->belongsTo(WorkerConnection::class);
    }
}
