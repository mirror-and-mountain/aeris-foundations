<?php

namespace MM\Aeris\Support\Problems;

use MM\Aeris\Support\Copy;

/**
 * The fixed list of reasons an operation can stop making progress, and who can resolve each one.
 */
enum Problem: string
{
    case WorkerUnreachable = 'worker_unreachable';
    case WorkerFailed = 'worker_failed';
    case WorkerConfiguration = 'worker_configuration';
    case RejectedByWorker = 'rejected_by_worker';
    case OutcomeUnconfirmed = 'outcome_unconfirmed';
    case Interrupted = 'interrupted';
    case DestinationChanged = 'destination_changed';
    case CapacityUncertain = 'capacity_uncertain';
    case RouteFailed = 'route_failed';
    case ReservationConflict = 'reservation_conflict';
    case OperationFailed = 'operation_failed';
    case Unexpected = 'unexpected';

    /** Consecutive failures tolerated before a retrying problem is shown. */
    public const QUIET_FAILURES = 3;

    /** Seconds a retrying problem may last before it is shown. */
    public const QUIET_SECONDS = 120;

    /**
     * Report whether Aeris keeps retrying this problem automatically.
     *
     * @return bool Whether the queue job should retry instead of stopping for a decision.
     */
    public function retrying(): bool
    {
        return in_array($this, [self::WorkerUnreachable, self::WorkerFailed, self::RouteFailed,
            self::ReservationConflict, self::OperationFailed, self::Unexpected], true);
    }

    /**
     * Report who can resolve this problem.
     *
     * @return string 'retrying' while Aeris retries, 'operator' when a portal decision is needed, or 'host' when the worker host must change.
     */
    public function audience(): string
    {
        return match (true) {
            $this->retrying() => 'retrying',
            $this === self::WorkerConfiguration => 'host',
            default => 'operator',
        };
    }

    /**
     * Explain the problem in one operator-facing sentence.
     *
     * @return string Readable reason.
     */
    public function reason(): string
    {
        return Copy::text('pages.shared.issues.problems.'.$this->value);
    }
}
