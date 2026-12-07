<?php

namespace MM\Aeris\Organizations\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use MM\Aeris\Workers\Models\WorkerConnection;

class OrganizationWorkerAssignment extends Model
{
    protected $fillable = ['worker_connection_id'];

    /**
     * Resolve the worker stored in the separate management database.
     *
     * @return BelongsTo<WorkerConnection, $this>
     */
    public function workerConnection(): BelongsTo
    {
        return $this->belongsTo(WorkerConnection::class);
    }
}
