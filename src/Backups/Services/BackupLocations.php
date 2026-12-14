<?php

namespace MM\Aeris\Backups\Services;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use MM\Aeris\Features\BackupStorage;
use MM\Aeris\Features\Features;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Support\Copy;
use RuntimeException;
use Throwable;

class BackupLocations
{
    public const LOCAL = 'aeris';

    /**
     * List locations currently available for new selections, starting with local storage.
     *
     * @return array<string, string> Location handles mapped to display labels.
     */
    public function available(): array
    {
        $locations = [self::LOCAL => Copy::text('pages.settings.backups.local-storage')];
        foreach (app(Features::class)->backupStorage() as ['storage' => $storage, 'enabled' => $enabled]) {
            if (! $enabled) {
                continue;
            }
            try {
                foreach (($storage->locations)() as $handle => $label) {
                    if (is_string($handle) && $handle !== self::LOCAL && ($storage->owns)($handle) === true && is_string($label)) {
                        $locations[$handle] = $label;
                    }
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $locations;
    }

    /**
     * Read the saved default without checking availability.
     *
     * @return string Location handle.
     */
    public function selectedDefault(): string
    {
        $location = PortalSetting::current()->default_backup_location;

        return is_string($location) && $location !== '' ? $location : self::LOCAL;
    }

    /**
     * Resolve the default for new sites, rejecting a default that is no longer available.
     *
     * @return string Location handle.
     */
    public function defaultLocation(): string
    {
        $location = $this->selectedDefault();
        if (! isset($this->available()[$location])) {
            throw new RuntimeException(Copy::text('messages.backups.default-location-unavailable'));
        }

        return $location;
    }

    /**
     * Find the provider owning a recorded handle, including providers whose feature is disabled.
     *
     * @param  string|null  $handle  Recorded location or disk handle.
     * @return BackupStorage|null The owning provider, or null for local storage and Laravel disks.
     */
    public function provider(?string $handle): ?BackupStorage
    {
        if ($handle === null || $handle === self::LOCAL) {
            return null;
        }
        foreach (app(Features::class)->backupStorage() as ['storage' => $storage]) {
            if (($storage->owns)($handle) === true) {
                return $storage;
            }
        }

        return null;
    }

    /**
     * Label a recorded location independently of its current availability.
     *
     * @param  string  $handle  Location handle.
     * @return string Display-safe label.
     */
    public function label(string $handle): string
    {
        $storage = $this->provider($handle);
        if ($storage === null) {
            return Copy::text('pages.settings.backups.local-storage');
        }
        try {
            return (string) ($storage->label)($handle);
        } catch (Throwable) {
            return Copy::text('pages.settings.backups.location-unavailable');
        }
    }

    /**
     * Build the filesystem for a provider-owned handle.
     *
     * @param  string  $handle  Provider location handle.
     * @return Filesystem Stream-capable filesystem.
     */
    public function disk(string $handle): Filesystem
    {
        $storage = $this->provider($handle) ?? throw new RuntimeException(Copy::text('messages.backups.default-location-unavailable'));

        return ($storage->disk)($handle);
    }

    /**
     * Run the owning provider's pre-write check.
     *
     * @param  string  $handle  Provider location handle.
     * @return void
     */
    public function prepare(string $handle): void
    {
        $storage = $this->provider($handle);
        if ($storage?->prepare !== null) {
            ($storage->prepare)($handle);
        }
    }

    /**
     * Pin sites still inheriting the default before the default changes.
     *
     * @return void
     */
    public function pinInheritingSites(): void
    {
        DB::table('sites')->whereNull('backup_location')->update(['backup_location' => $this->selectedDefault()]);
    }
}
