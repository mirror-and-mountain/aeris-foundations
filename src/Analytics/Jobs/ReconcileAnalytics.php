<?php

namespace MM\Aeris\Analytics\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use MM\Aeris\Analytics\Services\AnalyticsReconciler;

class ReconcileAnalytics implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 600;

    public int $uniqueFor = 900;

    /**
     * Queue one analytics reconciliation pass.
     *
     * @return void
     */
    public function __construct() {}

    /**
     * Run one pass, waiting for any pass already in progress so later changes are never missed.
     *
     * @param  AnalyticsReconciler  $reconciler  Analytics reconciler.
     * @return void
     */
    public function handle(AnalyticsReconciler $reconciler): void
    {
        $ran = Cache::lock('aeris-analytics-reconcile', $this->timeout)->get(function () use ($reconciler): bool {
            $reconciler->run();

            return true;
        });
        if ($ran !== true) {
            $this->release(30);
        }
    }
}
