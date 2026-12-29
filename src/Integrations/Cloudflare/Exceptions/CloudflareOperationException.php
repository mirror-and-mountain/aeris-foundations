<?php

namespace MM\Aeris\Integrations\Cloudflare\Exceptions;

use MM\Aeris\Support\Problems\OperationFailure;
use MM\Aeris\Support\Problems\Problem;

class CloudflareOperationException extends OperationFailure
{
    /**
     * Treat Cloudflare failures as routing problems that Aeris retries.
     *
     * @return Problem Default problem.
     */
    protected function defaultProblem(): Problem
    {
        return Problem::RouteFailed;
    }
}
