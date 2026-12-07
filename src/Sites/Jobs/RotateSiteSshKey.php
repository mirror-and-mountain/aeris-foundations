<?php

namespace MM\Aeris\Sites\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Sites\Services\SiteSshKeys;

class RotateSiteSshKey implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 180;

    public int $backoff = 60;

    /**
     * Queue a non-secret environment identifier for scheduled key maintenance.
     *
     * @param  int  $environmentId  The identity's environment.
     * @return void
     */
    public function __construct(public int $environmentId) {}

    /**
     * Reconcile a pending identity or rotate an expired key without enabling SSH.
     *
     * @param  SiteSshKeys  $keys  The encrypted identity manager.
     * @return void
     */
    public function handle(SiteSshKeys $keys): void
    {
        $environment = SiteEnvironment::find($this->environmentId);
        if ($environment === null) {
            Log::info('SSH rotation cancelled because its environment was deleted.', ['environment_id' => $this->environmentId]);

            return;
        }
        $keys->ensure($environment);
    }
}
