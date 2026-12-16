<?php

namespace MM\Aeris\Workers\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareTunnel;
use MM\Aeris\Support\Copy;

class WorkerConnection extends Model
{
    protected $fillable = ['name', 'url', 'token', 'server_label', 'tags', 'tls_identity', 'source_version', 'bundle_platform', 'tls_expires_at', 'installed_version', 'updates_supported', 'updates_unavailable_reason', 'connection_status', 'checked_at', 'last_seen_at', 'connection_error', 'update_state', 'update_version', 'update_checked_at', 'update_error', 'resource_status', 'pool_runtime_ready', 'pool_runtime_checked_at'];

    protected $hidden = ['token', 'tls_identity', 'pending_tls_renewal', 'status_fence', 'status_check_lease', 'cloudflare_connector_status'];

    /**
     * Invalidate outstanding observations when credentials or observed state changes.
     *
     * @return void
     */
    protected static function booted(): void
    {
        static::saving(function (self $worker): void {
            $pending = $worker->getOriginal('pending_tls_renewal');
            if ($pending !== null && $worker->isDirty(['url', 'token', 'tls_identity'])
                && ! ($worker->pending_tls_renewal === null && ! $worker->isDirty(['url', 'token'])
                    && $worker->tls_identity === $pending['identity'])) {
                throw new \LogicException(Copy::text('pages.workers.show.identity.paused'));
            }
            if ($worker->isDirty(['url', 'token', 'tls_identity'])) {
                $worker->forceFill(['cloudflare_compatible' => null, 'cloudflare_checked_at' => null,
                    'cloudflare_connector_status' => null, 'cloudflare_error' => null]);
            }
            if ($worker->isDirty(['url', 'token', 'tls_identity', 'worker_pool_id'])) {
                $worker->pool_runtime_ready = null;
                $worker->pool_runtime_checked_at = null;
            }
            if ($worker->isDirty(['url', 'token', 'tls_identity', 'installed_version', 'updates_supported', 'updates_unavailable_reason',
                'connection_status', 'checked_at', 'last_seen_at', 'connection_error',
                'update_state', 'update_version', 'update_checked_at', 'update_error',
                'worker_pool_id', 'pool_runtime_ready', 'pool_runtime_checked_at'])) {
                $worker->status_fence = (string) Str::uuid();
            }
        });
    }

    /**
     * Encrypt worker credentials at rest.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['worker_pool_id' => 'integer', 'pool_runtime_ready' => 'boolean', 'pool_runtime_checked_at' => 'datetime', 'token' => 'encrypted', 'tags' => 'array', 'tls_identity' => 'encrypted:array', 'pending_tls_renewal' => 'encrypted:array', 'tls_expires_at' => 'datetime',
            'updates_supported' => 'boolean', 'checked_at' => 'datetime', 'last_seen_at' => 'datetime', 'update_checked_at' => 'datetime',
            'status_check_expires_at' => 'datetime', 'status_check_due_at' => 'datetime', 'status_check_started_at' => 'datetime',
            'cloudflare_enabled' => 'boolean', 'cloudflare_compatible' => 'boolean', 'cloudflare_checked_at' => 'datetime', 'cloudflare_connector_status' => 'array', 'resource_status' => 'array'];
    }

    /**
     * Describe check freshness without mistaking registration for connectivity.
     *
     * @return string
     */
    public function connectionStatusLabel(): string
    {
        if (in_array($this->update_state, ['accepted', 'running', 'uncertain'], true)) {
            return Copy::text('pages.workers.connection-status.updating');
        }
        if ($this->checked_at === null) {
            return Copy::text('pages.workers.connection-status.never-checked');
        }
        if ($this->checked_at->lt(now()->subMinutes(5))) {
            return Copy::text('pages.workers.connection-status.stale');
        }

        return Copy::text('pages.workers.connection-status.'.($this->connection_status === 'online' ? 'online' : 'offline'));
    }

    /**
     * Reuse existing site status badge colors for worker observations.
     *
     * @return string
     */
    public function connectionStatusClass(): string
    {
        if (in_array($this->update_state, ['accepted', 'running', 'uncertain'], true)) {
            return 'provisioning';
        }
        if ($this->checked_at === null || $this->checked_at->lt(now()->subMinutes(5))) {
            return 'stopped';
        }

        return $this->connection_status === 'online' ? 'ready' : 'failed';
    }

    /**
     * Reuse existing site status badge colors for update outcomes.
     *
     * @return string
     */
    public function updateStatusClass(): string
    {
        return match ($this->update_state) {
            'succeeded' => 'ready',
            'failed', 'rejected' => 'failed',
            'accepted', 'running', 'uncertain' => 'provisioning',
            default => 'stopped',
        };
    }

    /**
     * Get this worker's optional Cloudflare tunnel reservation.
     *
     * @return HasOne<CloudflareTunnel, $this>
     */
    public function cloudflareTunnel(): HasOne
    {
        return $this->hasOne(CloudflareTunnel::class);
    }

    /**
     * Get the optional infrastructure pool without interpreting descriptive tags as policy.
     *
     * @return BelongsTo
     */
    public function workerPool(): BelongsTo
    {
        return $this->belongsTo(WorkerPool::class);
    }
}
