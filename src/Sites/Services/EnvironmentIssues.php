<?php

namespace MM\Aeris\Sites\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use MM\Aeris\CustomerPortal\Services\CustomerSsh;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareRoute;
use MM\Aeris\Sites\Models\RuntimeUpgradeRun;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Sites\Models\SiteRecovery;
use MM\Aeris\Sites\Models\SiteSyncRun;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\Problems\OperationProblems;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Services\AerisWorker;
use Throwable;

/**
 * The single source of truth for problems shown on site pages and for fixing stuck environments.
 */
class EnvironmentIssues
{
    /** Attributes that clear a recorded environment issue. */
    public const CLEARED = ['issue_action' => null, 'issue_reason' => null, 'issue_definite' => false, 'issue_at' => null];

    /** Direct worker actions that Aeris can settle from the worker's current state. */
    public const PLAIN_ACTIONS = ['start', 'stop', 'remove', 'resources', 'emergency-stop'];

    /** Reservations owned and shown by their own operation panels. */
    private const MANAGED_PREFIXES = ['recovery:', 'sync:', 'runtime:', 'demo:', 'cleanup:', 'billing-'];

    /** Seconds an in-flight request may hold a reservation before it is reported as stuck. */
    private const GRACE_SECONDS = 180;

    /**
     * Clear a reservation the worker definitively refused and remember why.
     *
     * @param  int  $environmentId  Environment that held the reservation.
     * @param  string  $action  Reserved action.
     * @param  int  $revision  Revision the reservation was taken at.
     * @param  string|null  $reason  Sanitized worker explanation.
     * @return void
     */
    public static function recordRejected(int $environmentId, string $action, int $revision, ?string $reason): void
    {
        DB::transaction(function () use ($environmentId, $action, $revision, $reason): void {
            $current = SiteEnvironment::lockForUpdate()->find($environmentId);
            if (! $current || $current->status_revision !== $revision || $current->worker_action_pending !== $action) {
                return;
            }
            $current->update(['worker_action_pending' => null, 'status_revision' => $revision + 1,
                'issue_action' => $action, 'issue_reason' => $reason, 'issue_definite' => true, 'issue_at' => now()]);
        });
    }

    /**
     * Mark a retained reservation as needing a check because its outcome is unknown.
     *
     * @param  int  $environmentId  Environment that holds the reservation.
     * @param  string  $action  Reserved action.
     * @param  int  $revision  Revision the reservation was taken at.
     * @return void
     */
    public static function recordUnconfirmed(int $environmentId, string $action, int $revision): void
    {
        SiteEnvironment::whereKey($environmentId)->where('status_revision', $revision)->where('worker_action_pending', $action)
            ->update(['issue_action' => $action, 'issue_reason' => null, 'issue_definite' => false, 'issue_at' => now()]);
    }

    /**
     * Explain a definite worker refusal in one sentence.
     *
     * @param  string  $action  Refused action.
     * @param  string|null  $reason  Sanitized worker explanation.
     * @return string Readable message.
     */
    public static function rejectionMessage(string $action, ?string $reason): string
    {
        return Copy::text('pages.shared.issues.rejected', ['reason' => $reason ?? Copy::text('pages.shared.issues.reasons.rejected-generic')]);
    }

    /**
     * Decide whether a worker observation proves an environment is idle where Aeris expects it.
     *
     * @param  SiteEnvironment  $environment  Environment snapshot.
     * @param  array<string, mixed>  $state  Worker site observation.
     * @return bool Whether the reservation can be cleared from this observation.
     */
    public static function provesIdle(SiteEnvironment $environment, array $state): bool
    {
        return $state['port'] === $environment->port && $state['url'] === $environment->url
            && in_array($state['status'], ['ready', 'stopped', 'removed', 'failed', 'purge_failed'], true)
            && ($environment->worker_action_pending !== 'resources' || ResourceAllocations::valid($state['resources'] ?? null, $environment->name));
    }

    /**
     * Report whether a reservation belongs to a live operation with its own panel and controls.
     *
     * @param  string|null  $pending  Reserved action.
     * @return bool Whether the reservation is managed elsewhere.
     */
    public static function managed(?string $pending): bool
    {
        foreach (self::MANAGED_PREFIXES as $prefix) {
            if (str_starts_with($pending ?? '', $prefix)) {
                return ! self::orphaned($pending);
            }
        }

        return false;
    }

    /**
     * Report whether an operation reservation outlived the record that owns it.
     *
     * @param  string|null  $pending  Reserved action.
     * @return bool Whether nothing can release the reservation except a worker check.
     */
    public static function orphaned(?string $pending): bool
    {
        [$kind, $id] = array_pad(explode(':', $pending ?? '', 2), 2, '');
        $model = match ($kind) {
            'runtime' => RuntimeUpgradeRun::class,
            'sync' => SiteSyncRun::class,
            'recovery' => SiteRecovery::class,
            default => null,
        };

        return $model !== null && $id !== '' && ! $model::whereKey($id)->exists();
    }

    /**
     * Report whether an environment is blocked by a reservation that is no longer in flight.
     *
     * @param  SiteEnvironment  $environment  Environment to inspect.
     * @return bool Whether the block needs a check.
     */
    public static function stuck(SiteEnvironment $environment): bool
    {
        if (! $environment->worker_action_pending && ! $environment->worker_deletion_pending) {
            return false;
        }
        if (! $environment->worker_deletion_pending && self::managed($environment->worker_action_pending)) {
            return false;
        }

        return $environment->issue_at !== null || self::orphaned($environment->worker_action_pending)
            || ($environment->updated_at?->lt(now()->subSeconds(self::GRACE_SECONDS)) ?? true);
    }

    /**
     * Report the safe repeat action for an environment issue, if repeating it cannot hide an unknown outcome.
     *
     * @param  SiteEnvironment  $environment  Environment with the issue.
     * @param  string  $kind  Issue category.
     * @return string|null 'start' to repeat a refused start, 'ssh' to retry SSH access now, or null.
     */
    public static function retryable(SiteEnvironment $environment, string $kind): ?string
    {
        if ($environment->worker_action_pending || $environment->worker_deletion_pending || ! $environment->worker_claim_confirmed
            || $environment->site?->emergency_stop_requested_at !== null) {
            return null;
        }
        if ($kind === 'rejected' && $environment->issue_definite && $environment->issue_action === 'start'
            && in_array($environment->status, ['stopped', 'removed'], true)) {
            return 'start';
        }
        if ($kind === 'ssh' && $environment->ssh_reconcile_pending) {
            return 'ssh';
        }

        return null;
    }

    /**
     * List every problem on a site in display order, each tied to one environment or the whole site.
     *
     * @param  Site  $site  Site with environments loaded.
     * @param  array<string, Collection>  $context  Optional recoveries, syncRuns, backups, runtimeRuns and routes.
     * @param  bool  $customer  Whether to return customer-safe wording without operator detail.
     * @return Collection<int, array<string, mixed>> Issues with environment, title, reason, detail, time and action.
     */
    public function forSite(Site $site, array $context = [], bool $customer = false): Collection
    {
        $recoveries = collect($context['recoveries'] ?? []);
        $syncRuns = collect($context['syncRuns'] ?? []);
        $backups = collect($context['backups'] ?? []);
        $runtimeRuns = collect($context['runtimeRuns'] ?? []);
        $routes = collect($context['routes'] ?? []);
        $issues = collect();
        if ($site->emergency_stop_requested_at) {
            $issues->push($this->issue('site-emergency', null, 'emergency', Copy::text('pages.shared.issues.titles.emergency'),
                Copy::text($customer ? 'pages.shared.issues.reasons.emergency-customer' : 'pages.shared.issues.reasons.emergency'),
                $customer ? null : $this->placementDetail($site->emergency_stop_results ?? []),
                $site->emergency_stop_requested_at, $customer ? null : 'release'));
        }
        foreach ($site->environments as $environment) {
            foreach ($this->environmentIssues($site, $environment, $backups, $customer) as $issue) {
                $issues->push($issue);
            }
        }
        foreach ($recoveries as $recovery) {
            if (! OperationProblems::quiet($recovery) && ($recovery->error || in_array($recovery->state, ['unknown', 'failed'], true))) {
                $ids = array_column($recovery->environments ?? [], 'environment_id');
                $issues->push($this->operationIssue('recovery-'.$recovery->id, $customer && count($ids) === 1 ? $site->environments->firstWhere('id', $ids[0]) : null,
                    'recovery', Copy::text('pages.shared.issues.titles.recovery'), $recovery, 'link', '#site-recovery-status', $customer));
            }
        }
        foreach ($syncRuns as $run) {
            if (! OperationProblems::quiet($run) && (($run->error && in_array($run->state, ['queued', 'running', 'unknown'], true)) || $run->state === 'unknown'
                || ($run->state === 'failed' && $site->environments->contains('worker_action_pending', 'sync:'.$run->id)))) {
                $issues->push($this->operationIssue('sync-'.$run->id, null, 'sync', Copy::text('pages.shared.issues.titles.sync'),
                    $run, 'link', '#environment-sync', $customer));
            }
        }
        foreach ($runtimeRuns as $run) {
            if (! OperationProblems::quiet($run) && ($run->error || in_array($run->state, ['unknown', 'failed', 'settled', 'cancelled'], true))) {
                $environment = $site->environments->firstWhere('worker_action_pending', 'runtime:'.$run->id);
                $issues->push($this->operationIssue('runtime-'.$run->id, $environment, 'runtime', Copy::text('pages.shared.issues.titles.runtime'),
                    $run, 'link', '#runtime-'.$run->id, $customer));
            }
        }
        foreach ($backups as $backup) {
            $environment = $site->environments->firstWhere('id', $backup->site_environment_id);
            $active = in_array($backup->state, ['queued', 'running', 'transferring', 'unknown'], true);
            if ((! OperationProblems::quiet($backup) && $backup->error && ($backup->state !== 'ready' || $backup->worker_cleanup_pending) && ($active || $backup->worker_cleanup_pending))
                || $backup->state === 'unknown' || $backup->transfer_cancel_requested_at) {
                $issues->push($this->operationIssue('backup-'.$backup->id, $environment, 'backup', Copy::text('pages.shared.issues.titles.backup-run'),
                    $backup, $active && ! $backup->transfer_cancel_requested_at ? 'cancel-transfer' : 'link', $active ? (string) $backup->id : '#backups', $customer));
            }
        }
        foreach ($routes as $route) {
            if ($route->error) {
                $environment = $site->environments->firstWhere('id', $route->site_environment_id);
                $issues->push($this->issue('route-'.$route->id, $environment, 'route', Copy::text('pages.shared.issues.titles.route',
                    ['environment' => $this->name($environment?->name)]), $customer ? Copy::text('pages.shared.issues.reasons.customer-team') : $route->error,
                    null, $route->updated_at, $customer ? null : 'route', $environment ? '#environment-'.$environment->id : null, subject: $route));
            }
        }

        return $issues->map(fn (array $issue) => $issue + ['owner' => $this->owner($issue)])->values();
    }

    /**
     * Build the issue for a recovery, sync, runtime change or backup, hiding operator detail from customers.
     *
     * @param  string  $key  Stable identifier.
     * @param  SiteEnvironment|null  $environment  Affected environment.
     * @param  string  $kind  Issue category.
     * @param  string  $title  What went wrong.
     * @param  Model  $operation  Operation with the problem.
     * @param  string  $action  Operator action.
     * @param  string|null  $target  Operator action target.
     * @param  bool  $customer  Whether to use customer-safe wording.
     * @return array<string, mixed> Issue.
     */
    private function operationIssue(string $key, ?SiteEnvironment $environment, string $kind, string $title, Model $operation,
        string $action, ?string $target, bool $customer): array
    {
        $at = $operation->getAttribute('failing_since') ?? $operation->updated_at;
        if ($customer) {
            $reason = OperationProblems::problem($operation)?->retrying() ? 'customer-retrying' : 'customer-team';

            return $this->issue($key, $environment, $kind, $title, Copy::text('pages.shared.issues.reasons.'.$reason), null, $at, null, subject: $operation);
        }

        return $this->issue($key, $environment, $kind, $title, $operation->error ?: Copy::text('pages.shared.issues.reasons.linked'),
            $operation->error_detail, $at, $action, $target, subject: $operation);
    }

    /**
     * Report who will resolve an issue: Aeris retrying on its own, the site's own managers, or the operator team.
     *
     * @param  array<string, mixed>  $issue  Issue entry.
     * @return string 'retrying', 'customer' or 'team'.
     */
    private function owner(array $issue): string
    {
        if ($issue['problem'] !== null) {
            return $issue['problem']->retrying() ? 'retrying' : 'team';
        }
        if (in_array($issue['kind'], ['emergency', 'placement', 'route'], true)) {
            return 'team';
        }

        return $issue['action'] === 'check' || $issue['retry'] !== null ? 'customer' : 'team';
    }

    /**
     * Describe the problems on one environment, most important first.
     *
     * @param  Site  $site  Owning site.
     * @param  SiteEnvironment  $environment  Environment to describe.
     * @param  Collection  $backups  Site backups for recognizing in-flight backup reservations.
     * @param  bool  $customer  Whether to use customer-safe wording.
     * @return array<int, array<string, mixed>> Environment issues.
     */
    private function environmentIssues(Site $site, SiteEnvironment $environment, Collection $backups, bool $customer): array
    {
        $issues = [];
        $name = $this->name($environment->name);
        $pending = $environment->worker_action_pending;
        $emergency = $site->emergency_stop_requested_at !== null;
        $detail = fn (?string $text) => $customer ? null : $text;
        if (! $environment->worker_claim_confirmed) {
            if (! self::managed($pending) && ! ($environment->status === 'provisioning' && ! self::stuck($environment))) {
                $root = $environment->id === $site->rootEnvironment?->id && $site->environments->count() === 1;
                $issues[] = $this->issue('environment-'.$environment->id.'-placement', $environment, 'placement',
                    Copy::text('pages.shared.issues.titles.placement', ['environment' => $name]),
                    $customer ? Copy::text('pages.shared.issues.reasons.customer-placement') : ($environment->error ?: Copy::text('pages.shared.issues.reasons.placement')),
                    null, $environment->updated_at, $customer ? null : ($root ? 'reservation' : 'check'));
            }

            return $issues;
        }
        $backupRunning = $pending === 'backup' && $backups->contains(fn ($backup) => $backup->site_environment_id === $environment->id
            && in_array($backup->state, ['queued', 'running', 'transferring'], true));
        if (! $emergency && ! $backupRunning && self::stuck($environment)) {
            $action = $environment->worker_deletion_pending ? 'deletion' : ($pending ?? 'operation');
            $titleKey = in_array($action, ['start', 'stop', 'remove', 'resources', 'address', 'backup', 'deletion'], true) ? $action : 'operation';
            $issues[] = $this->issue('environment-'.$environment->id.'-blocked', $environment, 'blocked',
                Copy::text('pages.shared.issues.titles.'.$titleKey, ['environment' => $name]),
                Copy::text($customer ? 'pages.shared.issues.reasons.customer-unconfirmed' : 'pages.shared.issues.reasons.unconfirmed'),
                $detail($environment->error), $environment->issue_at ?? $environment->updated_at,
                self::managed($pending) ? 'link' : ($pending === 'address' && $environment->pending_url && ! $customer ? 'address' : 'check'),
                self::managed($pending) ? $this->panel($pending) : null);

            return $issues;
        }
        if ($environment->issue_action && $environment->issue_definite && ! $pending && ! $this->settled($environment)) {
            $titleKey = in_array($environment->issue_action, ['start', 'stop', 'remove', 'resources'], true) ? $environment->issue_action : 'operation';
            $issues[] = $this->issue('environment-'.$environment->id.'-rejected', $environment, 'rejected',
                Copy::text('pages.shared.issues.titles.'.$titleKey, ['environment' => $name]),
                $environment->issue_reason ?? Copy::text('pages.shared.issues.reasons.rejected-generic'),
                null, $environment->issue_at, 'check', retry: self::retryable($environment, 'rejected'));
        }
        if (! $pending && ! $environment->worker_deletion_pending && $environment->status === 'failed' && $environment->error) {
            $issues[] = $this->issue('environment-'.$environment->id.'-error', $environment, 'error',
                Copy::text('pages.shared.issues.titles.error', ['environment' => $name]),
                $customer ? Copy::text('pages.shared.issues.reasons.customer-error') : $environment->error,
                null, $environment->status_checked_at ?? $environment->updated_at, 'check');
        } elseif ($environment->status_check_error) {
            $issues[] = $this->issue('environment-'.$environment->id.'-status-check', $environment, 'status-check',
                Copy::text('pages.shared.issues.titles.status-check', ['environment' => $name]),
                $customer ? Copy::text('pages.shared.issues.reasons.customer-status-check') : $environment->status_check_error,
                null, $environment->status_checked_at, 'check');
        }
        if ($environment->ssh_reconcile_pending && $environment->ssh_reconcile_attempts > 0) {
            $issues[] = $this->issue('environment-'.$environment->id.'-ssh', $environment, 'ssh',
                Copy::text('pages.shared.issues.titles.ssh', ['environment' => $name]),
                $customer ? Copy::text('pages.shared.issues.reasons.customer-ssh') : ($environment->ssh_reconcile_error ?? Copy::text('pages.shared.issues.reasons.customer-ssh')),
                $environment->ssh_reconcile_retry_at ? Copy::text('pages.shared.issues.ssh-retry', ['time' => $environment->ssh_reconcile_retry_at->timezone(config('app.timezone'))->format('g:i A T')]) : null,
                $environment->updated_at, 'check', retry: self::retryable($environment, 'ssh'));
        }

        return $issues;
    }

    /**
     * Return the page section that owns a managed reservation.
     *
     * @param  string|null  $pending  Reserved action.
     * @return string Anchor.
     */
    private function panel(?string $pending): string
    {
        return match (explode(':', $pending ?? '', 2)[0]) {
            'runtime' => '#runtime-'.substr($pending, 8),
            'sync' => '#environment-sync',
            'recovery' => '#site-recovery-status',
            default => '#backups',
        };
    }

    /**
     * Report whether the environment already reached the state a refused action wanted.
     *
     * @param  SiteEnvironment  $environment  Environment with a recorded refusal.
     * @return bool Whether the refusal no longer matters.
     */
    private function settled(SiteEnvironment $environment): bool
    {
        return match ($environment->issue_action) {
            'start' => $environment->status === 'ready',
            'stop' => in_array($environment->status, ['stopped', 'removed'], true),
            'remove' => $environment->status === 'removed',
            default => false,
        };
    }

    /**
     * Check an environment against its worker and clear whatever the evidence allows.
     *
     * @param  SiteEnvironment  $environment  Authorized environment.
     * @param  bool  $force  Release a plain reservation the worker cannot vouch for, after typed operator confirmation.
     * @return array{resolved: bool, message: string, force: bool, site_deleted: bool} Outcome and whether forcing is available.
     */
    public function resolve(SiteEnvironment $environment, bool $force = false): array
    {
        $environment->refresh();
        $site = $environment->site()->firstOrFail();
        if ($site->emergency_stop_requested_at !== null) {
            return $this->outcome(false, Copy::text('pages.shared.issues.outcomes.emergency'));
        }
        $pending = $environment->worker_action_pending;
        if (self::managed($pending)) {
            return $this->outcome(false, Copy::text('pages.shared.issues.outcomes.managed'));
        }
        if ($pending || $environment->worker_deletion_pending || ! $environment->worker_claim_confirmed) {
            return $this->resolveBlocked($site, $environment, $force);
        }
        $operations = app(SiteEnvironmentOperations::class);
        try {
            $operations->refresh($environment);
            SiteEnvironment::whereKey($environment->id)->update(self::CLEARED);
        } catch (Throwable $exception) {
            report($exception);
            SiteEnvironment::whereKey($environment->id)->update(['status_checked_at' => now(),
                'status_check_error' => Copy::text('pages.shared.issues.reasons.unreachable')]);

            return $this->outcome(false, Copy::text('pages.shared.issues.outcomes.unreachable'));
        }
        if ($environment->ssh_reconcile_pending && ! app(CustomerSsh::class)->reconcile($environment->id)) {
            return $this->outcome(false, Copy::text('pages.shared.issues.outcomes.ssh'));
        }

        return $this->outcome(true, Copy::text('pages.shared.issues.outcomes.checked'));
    }

    /**
     * Clear a stuck reservation from worker evidence, or explain why it must stay.
     *
     * @param  Site  $site  Owning site.
     * @param  SiteEnvironment  $environment  Reserved environment.
     * @param  bool  $force  Whether the operator confirmed a forced release.
     * @return array{resolved: bool, message: string, force: bool, site_deleted: bool} Outcome.
     */
    private function resolveBlocked(Site $site, SiteEnvironment $environment, bool $force): array
    {
        $pending = $environment->worker_action_pending;
        $root = $site->rootEnvironment;
        if (! $root) {
            return $this->outcome(false, Copy::text('pages.shared.issues.reasons.generic'));
        }
        $operations = app(SiteEnvironmentOperations::class);
        try {
            $worker = match (true) {
                ! $environment->worker_claim_confirmed && $environment->worker_connection_id !== null => AerisWorker::forConnection(WorkerConnection::findOrFail($environment->worker_connection_id)),
                $root->worker_connection_id === $environment->worker_connection_id => $operations->workerFor($root),
                default => $operations->workerForIndividual($environment),
            };
            $result = collect($worker->sites())->firstWhere('slug', $environment->worker_site_slug);
        } catch (Throwable $exception) {
            report($exception);
            if ($environment->worker_deletion_pending && $this->removable($site, $environment)) {
                if ($force) {
                    return $this->remove($environment, $environment->id === $root->id);
                }

                return $this->outcome(false, Copy::text('pages.shared.issues.outcomes.unreachable'), true);
            }
            $forceable = $this->forceable($environment);
            if ($force && $forceable) {
                return $this->release($environment, null);
            }

            return $this->outcome(false, Copy::text('pages.shared.issues.outcomes.unreachable'), $forceable);
        }
        if ($result === null) {
            if (! $this->removable($site, $environment)) {
                return $this->outcome(false, Copy::text('pages.shared.issues.outcomes.missing-blocked'));
            }
            if (! $force && ! $environment->worker_deletion_pending) {
                return $this->outcome(false, Copy::text('pages.shared.issues.outcomes.missing'), true);
            }

            return $this->remove($environment, $environment->id === $root->id);
        }
        if (! $environment->worker_claim_confirmed) {
            if (! $environment->worker_deletion_pending && self::provesIdle($environment, $result)) {
                return $this->release($environment, $result, adopt: true);
            }

            return $this->outcome(false, Copy::text('pages.shared.issues.outcomes.disagrees'));
        }
        if (in_array($result['status'], ['provisioning', 'operating', 'purging', 'starting', 'stopping'], true)) {
            return $this->outcome(false, Copy::text('pages.shared.issues.outcomes.working'));
        }
        if (! self::provesIdle($environment, $result)) {
            $forceable = $this->forceable($environment);
            if ($force && $forceable) {
                return $this->release($environment, null);
            }

            return $this->outcome(false, Copy::text('pages.shared.issues.outcomes.disagrees'), $forceable);
        }

        return $this->release($environment, $result);
    }

    /**
     * Report whether an operator may release a reservation without worker proof.
     *
     * @param  SiteEnvironment  $environment  Reserved environment.
     * @return bool Whether a typed forced release is allowed.
     */
    private function forceable(SiteEnvironment $environment): bool
    {
        return $environment->worker_claim_confirmed && ! $environment->worker_deletion_pending
            && in_array($environment->worker_action_pending, [...self::PLAIN_ACTIONS, 'address', 'backup'], true);
    }

    /**
     * Clear a reservation, applying the worker's observed state when one was proven.
     *
     * @param  SiteEnvironment  $environment  Snapshot taken before the worker check.
     * @param  array<string, mixed>|null  $result  Worker observation, or null for a forced release.
     * @param  bool  $adopt  Confirm an unconfirmed claim because the worker's site matches this environment exactly.
     * @return array{resolved: bool, message: string, force: bool, site_deleted: bool} Outcome.
     */
    private function release(SiteEnvironment $environment, ?array $result, bool $adopt = false): array
    {
        DB::transaction(function () use ($environment, $result, $adopt): void {
            $site = Site::lockForUpdate()->findOrFail($environment->site_id);
            abort_if($site->emergency_stop_requested_at !== null, 409);
            $current = SiteEnvironment::lockForUpdate()->findOrFail($environment->id);
            $this->assertUnchanged($current, $environment);
            $attributes = ['worker_action_pending' => null, 'pending_url' => null,
                'status_revision' => $current->status_revision + 1, ...self::CLEARED];
            if ($result !== null) {
                $attributes += ['worker_deletion_pending' => false, 'status' => $result['status'], 'error' => $result['error']];
                if ($adopt) {
                    $attributes['worker_claim_confirmed'] = true;
                }
                if ($current->worker_action_pending === 'resources') {
                    $attributes['resource_allocation'] = $result['resources'];
                    $attributes['size_snapshot'] = EnvironmentSizes::snapshotFromWorker($current->name, $result);
                    $plan = $site->resource_plan;
                    if ($plan !== null) {
                        $plan[$current->name] = $result['resources'];
                        $site->update(['resource_plan' => $plan]);
                    }
                }
            } else {
                $attributes['status_check_error'] = Copy::text('pages.shared.issues.reasons.forced');
            }
            $current->update($attributes);
        });

        return $this->outcome(true, Copy::text($result === null ? 'pages.shared.issues.outcomes.forced' : 'pages.shared.issues.outcomes.cleared'));
    }

    /**
     * Forget an environment the worker confirmed it no longer has.
     *
     * @param  SiteEnvironment  $environment  Snapshot taken before the worker check.
     * @param  bool  $root  Whether removing it also removes the site.
     * @return array{resolved: bool, message: string, force: bool, site_deleted: bool} Outcome.
     */
    private function remove(SiteEnvironment $environment, bool $root): array
    {
        DB::transaction(function () use ($environment, $root): void {
            $site = Site::lockForUpdate()->findOrFail($environment->site_id);
            abort_if($site->emergency_stop_requested_at !== null, 409);
            $current = SiteEnvironment::lockForUpdate()->findOrFail($environment->id);
            $this->assertUnchanged($current, $environment);
            $current->deleteOrFail();
            if ($root) {
                $site->deleteOrFail();
            }
        });

        return $this->outcome(true, Copy::text('pages.shared.issues.outcomes.removed'), siteDeleted: $root);
    }

    /**
     * Report whether an environment record can be removed without leaving routes or the site's address behind.
     *
     * @param  Site  $site  Owning site.
     * @param  SiteEnvironment  $environment  Environment to remove.
     * @return bool Whether removal is safe.
     */
    private function removable(Site $site, SiteEnvironment $environment): bool
    {
        $root = $environment->id === $site->rootEnvironment?->id;

        return ! (($root && (! $environment->worker_deletion_pending || $site->environments()->count() !== 1))
            || CloudflareRoute::where('site_environment_id', $environment->id)->exists()
            || ($root && $site->organizationDomain?->cloudflareHostname()->exists()));
    }

    /**
     * Refuse to act on evidence gathered for a reservation that has since changed.
     *
     * @param  SiteEnvironment  $current  Locked environment.
     * @param  SiteEnvironment  $snapshot  Environment the worker check was made for.
     * @return void
     */
    private function assertUnchanged(SiteEnvironment $current, SiteEnvironment $snapshot): void
    {
        abort_unless($current->status_revision === $snapshot->status_revision
            && $current->worker_claim_confirmed === $snapshot->worker_claim_confirmed
            && $current->worker_action_pending === $snapshot->worker_action_pending
            && $current->worker_deletion_pending === $snapshot->worker_deletion_pending
            && $current->worker_connection_id === $snapshot->worker_connection_id
            && $current->worker_site_slug === $snapshot->worker_site_slug
            && $current->url === $snapshot->url && $current->pending_url === $snapshot->pending_url, 409,
            Copy::text('pages.shared.issues.outcomes.changed'));
    }

    /**
     * Build a resolution outcome.
     *
     * @param  bool  $resolved  Whether the problem was cleared.
     * @param  string  $message  Readable outcome.
     * @param  bool  $force  Whether a forced release is available.
     * @param  bool  $siteDeleted  Whether the whole site was removed.
     * @return array{resolved: bool, message: string, force: bool, site_deleted: bool} Outcome.
     */
    private function outcome(bool $resolved, string $message, bool $force = false, bool $siteDeleted = false): array
    {
        return ['resolved' => $resolved, 'message' => $message, 'force' => $force, 'site_deleted' => $siteDeleted];
    }

    /**
     * Build one issue entry.
     *
     * @param  string  $key  Stable identifier.
     * @param  SiteEnvironment|null  $environment  Affected environment, or null for the whole site.
     * @param  string  $kind  Issue category.
     * @param  string  $title  What went wrong.
     * @param  string  $reason  Why, in plain language.
     * @param  string|null  $detail  Operator-only technical detail.
     * @param  Carbon|null  $at  When it started.
     * @param  string|null  $action  Primary action.
     * @param  string|null  $target  Action target such as an anchor.
     * @param  string|null  $retry  Safe repeat action offered alongside the primary action.
     * @param  Model|null  $subject  Operation the issue belongs to, used to offer its resolution actions.
     * @return array<string, mixed> Issue.
     */
    private function issue(string $key, ?SiteEnvironment $environment, string $kind, string $title, string $reason,
        ?string $detail, ?Carbon $at, ?string $action, ?string $target = null, ?string $retry = null, ?Model $subject = null): array
    {
        return ['key' => $key, 'environment' => $environment, 'subject' => $subject ?? $environment,
            'problem' => $subject !== null ? OperationProblems::problem($subject) : null,
            'scope' => $environment ? $this->name($environment->name) : Copy::text('pages.shared.issues.site-wide'),
            'kind' => $kind, 'title' => $title, 'reason' => $reason, 'detail' => $detail !== $reason ? $detail : null,
            'at' => $at, 'action' => $action, 'target' => $target, 'retry' => $retry];
    }

    /**
     * Summarize emergency stop placements for operators.
     *
     * @param  array<int, array<string, mixed>>  $results  Recorded placements.
     * @return string|null One line per placement.
     */
    private function placementDetail(array $results): ?string
    {
        if ($results === []) {
            return Copy::text('pages.shared.issues.no-placements');
        }

        return collect($results)->map(fn ($target) => Copy::text('pages.shared.issues.placement', [
            'worker' => $target['worker_id'] ?? '?', 'slug' => $target['slug'] ?? '?',
            'state' => ucfirst((string) ($target['state'] ?? 'unknown')),
            'message' => $target['observation'] ?? $target['message'] ?? '',
        ]))->implode("\n");
    }

    /**
     * Return the display name of an environment.
     *
     * @param  string|null  $name  Environment key.
     * @return string Display name.
     */
    private function name(?string $name): string
    {
        return $name === null ? Copy::text('pages.shared.issues.site-wide')
            : (string) config('aeris-copy.pages.sites.show.environment-card.environment-names.'.$name, ucfirst($name));
    }
}
