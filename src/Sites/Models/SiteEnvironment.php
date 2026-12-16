<?php

namespace MM\Aeris\Sites\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use MM\Aeris\Api\Services\WebhookEvents;
use MM\Aeris\Sites\Support\SiteUrl;
use MM\Aeris\Support\Concerns\TransactionalModelEvents;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Services\WorkerPools;

class SiteEnvironment extends Model
{
    use TransactionalModelEvents;

    protected $fillable = ['name', 'title', 'worker_site_slug', 'port', 'url', 'pending_url', 'status', 'error', 'worker_connection_id', 'worker_claim_confirmed', 'status_revision', 'worker_deletion_pending', 'worker_action_pending', 'status_checked_at', 'status_check_error', 'resource_allocation', 'size_snapshot', 'runtime_version', 'issue_action', 'issue_reason', 'issue_definite', 'issue_at'];

    /**
     * Capture actual state transitions rather than initial API acceptance or polling errors.
     *
     * @return void
     */
    protected static function booted(): void
    {
        static::saving(function (self $environment): void {
            if ($environment->isDirty('worker_connection_id') && $environment->worker_connection_id !== null) {
                $worker = WorkerConnection::whereKey($environment->worker_connection_id)->lockForUpdate()->first();
                if ($worker !== null) {
                    $site = $environment->site()->firstOrFail();
                    app(WorkerPools::class)->assertPlacement($worker, $site->organization_id, $site->slug);
                }
            }
        });
        static::created(fn (self $environment) => app(WebhookEvents::class)->changed($environment, true));
        static::updated(fn (self $environment) => app(WebhookEvents::class)->changed($environment));
        static::deleted(fn (self $environment) => app(WebhookEvents::class)->record($environment, 'environment.deleted'));
    }

    /**
     * Resolve a safe browser URL without linking a browser to worker-local ports.
     *
     * @return string|null The public HTTPS URL of a ready environment.
     */
    public function browserUrl(): ?string
    {
        if ($this->displayStatus() !== 'ready' || ! $this->worker_claim_confirmed || $this->worker_deletion_pending
            || $this->worker_action_pending || ! SiteUrl::valid($this->url, (int) $this->port)) {
            return null;
        }

        return str_starts_with($this->url, 'https://') ? $this->url : null;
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
     * Show the selected size only while its recorded limits still match.
     *
     * @return string Recorded size name or a custom/unrecorded label.
     */
    public function sizeLabel(): string
    {
        $snapshot = $this->size_snapshot;
        if (is_array($snapshot) && is_string($snapshot['name'] ?? null) && is_array($snapshot['allocation'] ?? null)
            && ($snapshot['allocation'] ?? null) == $this->resource_allocation) {
            return $snapshot['name'];
        }

        return Copy::text('pages.workers.show.size-custom');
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
            'status_checked_at' => 'datetime', 'status_check_expires_at' => 'datetime', 'status_check_due_at' => 'datetime', 'status_check_started_at' => 'datetime',
            'scheduled_backup_attempted_at' => 'datetime', 'resource_allocation' => 'array', 'size_snapshot' => 'array',
            'uptime_enabled' => 'boolean', 'uptime_sequence' => 'integer', 'uptime_status' => 'array', 'ssh_public_keys' => 'array',
            'ssh_reconcile_pending' => 'boolean', 'ssh_shutdown_pending' => 'boolean',
            'issue_definite' => 'boolean', 'issue_at' => 'datetime', 'ssh_reconcile_attempts' => 'integer', 'ssh_reconcile_retry_at' => 'datetime'];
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
