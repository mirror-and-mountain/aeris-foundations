<?php

namespace MM\Aeris\Workers\Exceptions;

use MM\Aeris\Support\Problems\OperationFailure;
use MM\Aeris\Support\Problems\Problem;
use Throwable;

/**
 * A worker definitively refused a request, so it made no change.
 */
class WorkerRejected extends OperationFailure
{
    private const PREFIXES = [
        'site operation conflicts with its current state',
        'invalid site request',
        'site already exists',
        'site not found',
    ];

    /**
     * Record the portal message alongside the worker's own explanation.
     *
     * @param  string  $message  Portal-facing message.
     * @param  int  $code  HTTP status returned by the worker.
     * @param  string|null  $reason  Sanitized worker explanation.
     * @param  Throwable|null  $previous  Underlying failure.
     * @return void
     */
    public function __construct(string $message = '', int $code = 0, private readonly ?string $reason = null, ?Throwable $previous = null)
    {
        parent::__construct($message, $code, $previous, Problem::RejectedByWorker, $reason);
    }

    /**
     * Return the worker's plain-language reason when it gave one.
     *
     * @return string|null Readable reason.
     */
    public function reason(): ?string
    {
        return $this->reason;
    }

    /**
     * Turn a worker error body into a short readable sentence.
     *
     * @param  string  $body  Raw response body.
     * @return string|null Readable reason, or null when the body carries no detail.
     */
    public static function reasonFrom(string $body): ?string
    {
        $decoded = json_decode($body, true);
        if (is_array($decoded)) {
            $body = is_string($decoded['message'] ?? null) ? $decoded['message'] : (is_string($decoded['error'] ?? null) ? $decoded['error'] : '');
        }
        $text = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $body) ?? '');
        foreach (self::PREFIXES as $prefix) {
            if (stripos($text, $prefix) === 0) {
                $text = ltrim(substr($text, strlen($prefix)), ' :;-');
            }
        }
        if ($text === '' || preg_match('/\A[a-z_]+\z/', $text) || ! preg_match('/[a-z]/i', $text)) {
            return null;
        }
        $text = mb_substr($text, 0, 300);

        return mb_strtoupper(mb_substr($text, 0, 1)).mb_substr($text, 1).(preg_match('/[.!?]\z/', $text) ? '' : '.');
    }
}
