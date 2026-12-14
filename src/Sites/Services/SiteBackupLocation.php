<?php

namespace MM\Aeris\Sites\Services;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareR2Storage;
use MM\Aeris\Integrations\Models\Integration;
use MM\Aeris\Support\Copy;

class SiteBackupLocation
{
    /**
     * Create the location validator.
     *
     * @param  CloudflareR2Storage  $storage  Available Cloudflare storage profiles.
     * @return void
     */
    public function __construct(private CloudflareR2Storage $storage) {}

    /**
     * Resolve submitted input or the operator's configured default.
     *
     * @param  array<string, mixed>  $input  Site creation or update input.
     * @return string The validated location handle.
     */
    public function fromInput(array $input): string
    {
        if (! array_key_exists('backup_location', $input)) {
            return $this->storage->defaultLocation();
        }

        return Validator::make($input, [
            'backup_location' => ['required', 'string', Rule::in(array_keys($this->storage->availableLocations()))],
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
        $integration = Integration::where('provider', 'cloudflare')->lockForUpdate()->first();
        $location = $this->fromInput($input);
        $settings = $integration?->settings ?? [];
        if (! array_key_exists('backup_location', $input)) {
            $currentDefault = $settings['backup_storage'] ?? 'aeris';
            if ($currentDefault === 'r2') {
                $profile = $settings['r2_profile_id'] ?? null;
                $currentDefault = 'aeris-r2:'.(is_string($profile) ? $profile : '');
            }
            if ($location !== $currentDefault) {
                throw ValidationException::withMessages(['backup_location' => Copy::text('forms.sites.backup-location.settings-changed')]);
            }
        }
        if ($location !== 'aeris' && (! $integration?->connected() || ! $integration->enabled
            || ($settings['storage_enabled'] ?? false) !== true || ($settings['cleanup_pending'] ?? false)
            || ! isset($this->storage->verifiedLocations($integration)[$location]))) {
            throw ValidationException::withMessages(['backup_location' => Copy::text('forms.sites.backup-location.unavailable-error')]);
        }

        return $location;
    }
}
