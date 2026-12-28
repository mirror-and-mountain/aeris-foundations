<?php

namespace MM\Aeris\Analytics\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use InvalidArgumentException;
use MM\Aeris\Analytics\Services\AnalyticsReconciler;

class DeleteAnalyticsResource implements ShouldQueue
{
    use Queueable;

    public const TEAM = 'team';

    public const WEBSITE = 'website';

    public int $tries = 10;

    public int $timeout = 120;

    /**
     * Queue deletion of a removed site's Umami team or website.
     *
     * @param  string  $kind  Resource kind: team or website.
     * @param  string  $id  Umami resource ID.
     * @return void
     */
    public function __construct(public string $kind, public string $id)
    {
        if (! in_array($kind, [self::TEAM, self::WEBSITE], true)) {
            throw new InvalidArgumentException('Unknown analytics resource kind.');
        }
    }

    /**
     * Back off for up to an hour while Umami is unavailable.
     *
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [60, 300, 900, 1800, 3600];
    }

    /**
     * Delete the resource; Umami treats missing resources as already deleted.
     *
     * @param  AnalyticsReconciler  $reconciler  Analytics reconciler.
     * @return void
     */
    public function handle(AnalyticsReconciler $reconciler): void
    {
        $this->kind === self::TEAM ? $reconciler->deleteTeam($this->id) : $reconciler->deleteWebsite($this->id);
    }
}
