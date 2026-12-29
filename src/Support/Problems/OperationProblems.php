<?php

namespace MM\Aeris\Support\Problems;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use MM\Aeris\Alerts\Services\AlertEvents;
use MM\Aeris\Portal\Services\OperationTelemetry;
use Throwable;

/**
 * Records one problem per operation and decides when a retrying failure becomes visible.
 *
 * Operations (recoveries, syncs, backups and runtime runs) share the columns error, error_code,
 * error_detail, failure_count and failing_since.
 */
class OperationProblems
{
    /** States in which an operation is still being advanced by its queue job. */
    public const ACTIVE = ['reserved', 'submitted', 'queued', 'running', 'transferring'];

    /** Attributes that clear a recorded problem. */
    public const CLEARED = ['error' => null, 'error_code' => null, 'error_detail' => null, 'failure_count' => 0, 'failing_since' => null];

    /**
     * Record a failed attempt on every operation matched by the query.
     *
     * @param  Builder  $query  Guarded query for the still-active operation.
     * @param  Throwable  $exception  Failure raised by the attempt.
     * @return Problem|null The recorded problem, or null when the operation is no longer active.
     */
    public static function record(Builder $query, Throwable $exception): ?Problem
    {
        $classified = OperationFailure::classify($exception);
        $query->clone()->whereNull('failing_since')->update(['failing_since' => now()]);
        $changed = $query->clone()->update(['error' => mb_substr($classified['message'], 0, 2000),
            'error_code' => $classified['problem']->value, 'error_detail' => $classified['detail'],
            'failure_count' => DB::raw('failure_count + 1')]);

        return $changed > 0 ? $classified['problem'] : null;
    }

    /**
     * Record a failed job attempt and stop retrying when the problem needs a decision.
     *
     * @param  Builder  $query  Guarded query for the still-active operation.
     * @param  Model  $operation  Operation being advanced, used for telemetry and alerts.
     * @param  Throwable  $exception  Failure raised by the attempt.
     * @return bool True when the job should rethrow and retry; false when it was held for an operator.
     */
    public static function attempt(Builder $query, Model $operation, Throwable $exception): bool
    {
        $problem = DB::transaction(function () use ($query, $exception): ?Problem {
            $problem = self::record($query, $exception);
            if ($problem !== null && ! $problem->retrying()) {
                self::hold($query);
            }

            return $problem;
        });
        if ($problem === null) {
            return false;
        }
        OperationTelemetry::model($operation, 'monitoring_failed');
        if ($problem->retrying()) {
            return true;
        }
        if ($fresh = $operation->newQuery()->find($operation->getKey())) {
            app(AlertEvents::class)->operation($fresh);
        }

        return false;
    }

    /**
     * Stop retrying and wait for an operator decision, keeping the recorded problem.
     *
     * @param  Builder  $query  Guarded query for the still-active operation.
     * @param  array<string, mixed>  $attributes  Extra attributes such as a phase.
     * @return int Changed rows.
     */
    public static function hold(Builder $query, array $attributes = []): int
    {
        return $query->update(['state' => 'unknown', ...$attributes]);
    }

    /**
     * Settle operations into a problem state with a standard or specific explanation.
     *
     * @param  Builder  $query  Guarded query.
     * @param  Problem  $problem  Problem code.
     * @param  array<string, mixed>  $attributes  State and other attributes to set.
     * @param  string|null  $message  Explanation, or the problem's standard reason.
     * @param  string|null  $detail  Technical detail.
     * @return int Changed rows.
     */
    public static function settle(Builder $query, Problem $problem, array $attributes, ?string $message = null, ?string $detail = null): int
    {
        return $query->update([...$attributes, 'error' => $message ?? $problem->reason(), 'error_code' => $problem->value,
            'error_detail' => $detail]);
    }

    /**
     * Clear the recorded problem after a successful attempt.
     *
     * @param  Builder  $query  Guarded query.
     * @return int Changed rows.
     */
    public static function clear(Builder $query): int
    {
        return $query->update(self::CLEARED);
    }

    /**
     * Return the problem an operation currently has, if any.
     *
     * @param  Model  $operation  Recovery, sync, backup or runtime run.
     * @return Problem|null Problem.
     */
    public static function problem(Model $operation): ?Problem
    {
        $recorded = Problem::tryFrom((string) $operation->error_code);
        if (in_array($operation->state, self::ACTIVE, true)) {
            return $operation->error ? ($recorded ?? Problem::OperationFailed) : null;
        }

        return match ($operation->state) {
            'unknown' => $recorded && ! $recorded->retrying() ? $recorded : Problem::OutcomeUnconfirmed,
            'failed' => $recorded && ! $recorded->retrying() ? $recorded : Problem::OperationFailed,
            default => null,
        };
    }

    /**
     * Report whether an active operation is still within its quiet retry window.
     *
     * @param  Model  $operation  Recovery, sync, backup or runtime run.
     * @return bool Whether to show "Retrying…" instead of the problem.
     */
    public static function quiet(Model $operation): bool
    {
        $problem = self::problem($operation);

        return $problem !== null && in_array($operation->state, self::ACTIVE, true) && $problem->retrying()
            && $operation->error_code !== null
            && (int) $operation->failure_count < Problem::QUIET_FAILURES
            && $operation->failing_since !== null
            && $operation->failing_since->gt(now()->subSeconds(Problem::QUIET_SECONDS));
    }

    /**
     * Report whether an operation needs attention rather than progress.
     *
     * @param  Model  $operation  Recovery, sync, backup or runtime run.
     * @return bool Whether the operation has a visible problem.
     */
    public static function visible(Model $operation): bool
    {
        return self::problem($operation) !== null && ! self::quiet($operation);
    }
}
