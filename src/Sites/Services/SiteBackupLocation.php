<?php

namespace MM\Aeris\Sites\Services;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Backups\Services\BackupLocations;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Support\Copy;
use RuntimeException;

class SiteBackupLocation
{
    /**
     * Create the location validator.
     *
     * @param  BackupLocations  $locations  Locations advertised by core and enabled features.
     * @return void
     */
    public function __construct(private BackupLocations $locations) {}

    /**
     * Resolve submitted input or the operator's configured default.
     *
     * @param  array<string, mixed>  $input  Site creation or update input.
     * @return string The validated location handle.
     */
    public function fromInput(array $input): string
    {
        if (! array_key_exists('backup_location', $input)) {
            try {
                return $this->locations->defaultLocation();
            } catch (RuntimeException $exception) {
                throw ValidationException::withMessages(['backup_location' => $exception->getMessage()]);
            }
        }

        return Validator::make($input, [
            'backup_location' => ['required', 'string', Rule::in(array_keys($this->locations->available()))],
        ])->validate()['backup_location'];
    }

    /**
     * Revalidate against the latest locked settings immediately before writing a location.
     *
     * @param  array<string, mixed>  $input  Site creation or update input.
     * @return string The currently available location handle.
     */
    public function forPersistence(array $input): string
    {
        PortalSetting::query()->whereKey(1)->lockForUpdate()->first();
        $location = $this->fromInput($input);
        if (! array_key_exists('backup_location', $input) && $location !== $this->locations->selectedDefault()) {
            throw ValidationException::withMessages(['backup_location' => Copy::text('forms.sites.backup-location.settings-changed')]);
        }
        if (! isset($this->locations->available()[$location])) {
            throw ValidationException::withMessages(['backup_location' => Copy::text('forms.sites.backup-location.unavailable-error')]);
        }

        return $location;
    }
}
