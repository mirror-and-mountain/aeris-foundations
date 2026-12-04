<?php

namespace MM\Aeris\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use MM\Aeris\Support\SiteUrl;

class SiteEnvironment extends Model
{
    protected $fillable = ['name', 'title', 'worker_site_slug', 'port', 'url', 'pending_url', 'status', 'error', 'worker_connection_id', 'worker_claim_confirmed', 'status_revision', 'worker_deletion_pending', 'worker_action_pending', 'status_checked_at', 'status_check_error'];

    /**
     * Resolve a safe browser URL without linking a remote browser to worker-local ports.
     *
     * @return string|null The public URL or a same-host local-development URL.
     */
    public function browserUrl(): ?string
    {
        if ($this->displayStatus() !== 'ready' || ! $this->worker_claim_confirmed || $this->worker_deletion_pending
            || $this->worker_action_pending || ! SiteUrl::valid($this->url, (int) $this->port)) {
            return null;
        }
        if (str_starts_with($this->url, 'https://')) {
            return $this->url;
        }

        return config('aeris.allow_local_site_links', false) ? $this->url : null;
    }

    /**
     * Describe a ready runtime as running without changing the worker protocol.
     *
     * @return string The user-facing worker status.
     */
    public function statusLabel(): string
    {
        $status = $this->displayStatus();

        return $status === 'ready' ? 'running' : $status;
    }

    /**
     * Avoid presenting failed or stale observations as a confirmed runtime state.
     *
     * @return string The current status for badges and browser links.
     */
    public function displayStatus(): string
    {
        if (! $this->worker_action_pending && ! $this->worker_deletion_pending
            && in_array($this->status, ['ready', 'stopped', 'removed'], true)
            && ($this->status_check_error || ($this->status_checked_at ?? $this->updated_at)?->lt(now()->subMinutes(5)))) {
            return 'unknown';
        }

        return $this->status ?? 'unknown';
    }

    /**
     * Cast the optional cross-database worker identifier.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['port' => 'integer', 'worker_connection_id' => 'integer', 'worker_claim_confirmed' => 'boolean', 'status_revision' => 'integer', 'worker_deletion_pending' => 'boolean',
            'status_checked_at' => 'datetime', 'status_check_expires_at' => 'datetime', 'status_check_due_at' => 'datetime', 'status_check_started_at' => 'datetime'];
    }

    /**
     * Get the site that owns this environment.
     *
     * @return BelongsTo
     */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /**
     * Resolve the separately stored worker connection, if one is assigned.
     *
     * @return BelongsTo
     */
    public function workerConnection(): BelongsTo
    {
        return $this->belongsTo(WorkerConnection::class);
    }
}
