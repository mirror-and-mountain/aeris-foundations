<?php

namespace MM\Aeris\Support\Problems;

use Illuminate\Http\Client\ConnectionException;
use MM\Aeris\Support\Copy;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * A failure that carries its problem code, so jobs and panels can decide what to show and offer.
 */
class OperationFailure extends RuntimeException
{
    /**
     * Create a failure compatible with RuntimeException's constructor.
     *
     * @param  string  $message  Operator-facing explanation.
     * @param  int  $code  Transport or provider code, such as an HTTP status.
     * @param  Throwable|null  $previous  Underlying failure.
     * @param  Problem|null  $problem  Problem code, or the class default.
     * @param  string|null  $detail  Technical detail shown behind a disclosure.
     * @return void
     */
    public function __construct(string $message = '', int $code = 0, ?Throwable $previous = null,
        private ?Problem $problem = null, private readonly ?string $detail = null)
    {
        parent::__construct($message, $code, $previous);
        $this->problem ??= $this->defaultProblem();
    }

    /**
     * Build a failure for a specific problem.
     *
     * @param  Problem  $problem  Problem code.
     * @param  string|null  $message  Explanation, or the problem's standard reason.
     * @param  string|null  $detail  Technical detail.
     * @param  Throwable|null  $previous  Underlying failure.
     * @return self Failure.
     */
    public static function because(Problem $problem, ?string $message = null, ?string $detail = null, ?Throwable $previous = null): self
    {
        return new self($message ?? $problem->reason(), 0, $previous, $problem, $detail);
    }

    /**
     * Return the problem code.
     *
     * @return Problem Problem.
     */
    public function problem(): Problem
    {
        return $this->problem;
    }

    /**
     * Return technical detail for operators.
     *
     * @return string|null Detail.
     */
    public function detail(): ?string
    {
        return $this->detail;
    }

    /**
     * Return the problem used when none is given.
     *
     * @return Problem Default problem for this class.
     */
    protected function defaultProblem(): Problem
    {
        return Problem::OperationFailed;
    }

    /**
     * Classify any throwable into a problem, an operator message and optional detail.
     *
     * Messages from unexpected errors are never shown because they can contain private paths.
     *
     * @param  Throwable  $exception  Failure raised while advancing an operation.
     * @return array{problem: Problem, message: string, detail: string|null} Classification.
     */
    public static function classify(Throwable $exception): array
    {
        return match (true) {
            $exception instanceof self => ['problem' => $exception->problem(), 'message' => $exception->getMessage() ?: $exception->problem()->reason(),
                'detail' => $exception->detail()],
            $exception instanceof ConnectionException => ['problem' => Problem::WorkerUnreachable, 'message' => Problem::WorkerUnreachable->reason(),
                'detail' => $exception->getMessage()],
            $exception instanceof HttpExceptionInterface && $exception->getStatusCode() === 409 => ['problem' => Problem::ReservationConflict,
                'message' => $exception->getMessage() ?: Problem::ReservationConflict->reason(), 'detail' => null],
            $exception instanceof RuntimeException && $exception->getMessage() !== '' => ['problem' => Problem::OperationFailed,
                'message' => $exception->getMessage(), 'detail' => null],
            default => ['problem' => Problem::Unexpected, 'message' => Copy::text('pages.shared.issues.problems.unexpected'),
                'detail' => class_basename($exception)],
        };
    }
}
