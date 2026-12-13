<?php

namespace MM\Aeris\CustomerPortal\Services;

use Illuminate\Support\Facades\Log;
use Throwable;

class CustomerFailureLog
{
    /**
     * Record only the operation, internal record ID and exception class.
     *
     * @param  string  $operation  Failed operation.
     * @param  Throwable  $exception  Failure without its message or trace.
     * @param  int|null  $purchaseId  Affected purchase, if known.
     * @param  int|null  $environmentId  Affected environment, if known.
     * @return void
     */
    public static function record(string $operation, Throwable $exception, ?int $purchaseId = null, ?int $environmentId = null): void
    {
        Log::error('Customer portal operation failed', array_filter([
            'operation' => $operation,
            'purchase_id' => $purchaseId,
            'environment_id' => $environmentId,
            'exception' => $exception::class,
        ], fn ($value) => $value !== null));
    }
}
