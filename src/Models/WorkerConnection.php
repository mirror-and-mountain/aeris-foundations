<?php

namespace MM\Aeris\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;
use MM\Aeris\Support\Copy;

class WorkerConnection extends Model
{
    protected $fillable = ['name', 'url', 'token', 'server_label', 'tags', 'tls_identity', 'source_version', 'bundle_platform', 'tls_expires_at', 'installed_version', 'updates_supported', 'updates_unavailable_reason', 'connection_status', 'checked_at', 'last_seen_at', 'connection_error', 'update_state', 'update_version', 'update_checked_at', 'update_error'];

    protected $hidden = ['token', 'tls_identity', 'status_fence', 'status_check_lease', 'cloudflare_connector_status'];

    /**
     * Invalidate outstanding observations when credentials or observed state changes.
     *
     * @return void
     */
    protected static function booted(): void
    {
        static::saving(function (self $worker): void {
            if ($worker->isDirty(['url', 'token', 'tls_identity'])) {
                $worker->forceFill(['cloudflare_compatible' => null, 'cloudflare_checked_at' => null,
                    'cloudflare_connector_status' => null, 'cloudflare_error' => null]);
            }
            if ($worker->isDirty(['url', 'token', 'tls_identity', 'installed_version', 'updates_supported', 'updates_unavailable_reason',
                'connection_status', 'checked_at', 'last_seen_at', 'connection_error',
                'update_state', 'update_version', 'update_checked_at', 'update_error'])) {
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
        return ['token' => 'encrypted', 'tags' => 'array', 'tls_identity' => 'encrypted:array', 'tls_expires_at' => 'datetime',
            'updates_supported' => 'boolean', 'checked_at' => 'datetime', 'last_seen_at' => 'datetime', 'update_checked_at' => 'datetime',
            'status_check_expires_at' => 'datetime', 'status_check_due_at' => 'datetime', 'status_check_started_at' => 'datetime',
            'cloudflare_enabled' => 'boolean', 'cloudflare_compatible' => 'boolean', 'cloudflare_checked_at' => 'datetime', 'cloudflare_connector_status' => 'array'];
    }

    /**
     * Describe check freshness without mistaking registration for connectivity.
     *
     * @return string
     */
    public function connectionStatusLabel(): string
    {
        if (in_array($this->update_state, ['accepted', 'running', 'uncertain'], true)) {
            return Copy::text('workers.connection-status.updating');
        }
        if ($this->checked_at === null) {
            return Copy::text('workers.connection-status.never-checked');
        }
        if ($this->checked_at->lt(now()->subMinutes(5))) {
            return Copy::text('workers.connection-status.stale');
        }

        return Copy::text('workers.connection-status.'.($this->connection_status === 'online' ? 'online' : 'offline'));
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
}
