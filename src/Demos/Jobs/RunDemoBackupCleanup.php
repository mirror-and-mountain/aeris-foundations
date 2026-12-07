<?php

namespace MM\Aeris\Demos\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use MM\Aeris\Backups\Models\SiteBackup;
use MM\Aeris\Demos\Services\DemoCleanup;

class RunDemoBackupCleanup implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 300;

    public int $backoff = 60;

    public int $uniqueFor = 600;

    /**
     * Queue only the backup identifier.
     *
     * @param  string  $backupId  Demo source backup UUID.
     * @return void
     */
    public function __construct(public string $backupId) {}

    /**
     * Suppress duplicate cleanup jobs for the same backup.
     *
     * @return string The backup identifier.
     */
    public function uniqueId(): string
    {
        return $this->backupId;
    }

    /**
     * Clean a settled, unreferenced demo source backup.
     *
     * @param  DemoCleanup  $cleanup  Demo cleanup service.
     * @return void
     */
    public function handle(DemoCleanup $cleanup): void
    {
        $backup = SiteBackup::find($this->backupId);
        if ($backup !== null) {
            $cleanup->cleanBackup($backup);
        }
    }
}
