<?php

namespace MM\Aeris\Integrations\Cloudflare\Services;

use Aws\Exception\AwsException;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use MM\Aeris\Integrations\Cloudflare\Exceptions\CloudflareOperationException;
use MM\Aeris\Integrations\Models\Integration;
use MM\Aeris\Support\Copy;
use RuntimeException;
use Throwable;

class CloudflareR2Storage
{
    private const PREFIX = 'aeris-r2:';

    /**
     * Configure an unsaved integration without discarding historical profiles.
     *
     * @param  Integration  $integration  Integration with updated account and management credentials.
     * @param  array<string, mixed>  $input  Validated storage form fields.
     * @return void
     */
    public function configure(Integration $integration, #[\SensitiveParameter] array $input): void
    {
        if (! array_key_exists('storage_enabled', $input)) {
            return;
        }
        $enabled = filter_var($input['storage_enabled'], FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
        $settings = $integration->settings ?? [];
        $credentials = $integration->credentials ?? [];
        $selection = $input['backup_storage'] ?? $settings['backup_storage'] ?? 'aeris';
        if ($enabled === null || ! in_array($selection, ['aeris', 'r2'], true)) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare.storage.choose-a-valid-backup-storage-option'));
        }
        if (! $enabled && $selection === 'r2') {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare.storage.choose-aeris-storage-driver-before-disabling-r2'));
        }
        if (! $enabled) {
            $this->assertCanDisable();
        }
        if ($enabled) {
            $api = app(CloudflareApi::class);
            $account = $api->identifier($settings['account_id'] ?? null, '/\A[a-f0-9]{32}\z/i');
            $bucket = $api->r2BucketName($input['r2_bucket'] ?? null);
            $profileId = hash('sha256', $account.'/'.$bucket);
            $profiles = $settings['r2_profiles'] ?? [];
            $secrets = $credentials['r2_profiles'] ?? [];
            if (! is_array($profiles) || ! is_array($secrets)) {
                throw new CloudflareOperationException(Copy::text('messages.cloudflare.storage.the-saved-r2-profiles-are-invalid-inspect'));
            }
            $legacyId = $settings['r2_profile_id'] ?? null;
            if (is_string($legacyId) && isset($profiles[$legacyId]) && is_array($profiles[$legacyId])
                && ! array_key_exists('verified', $profiles[$legacyId])) {
                $profiles[$legacyId]['verified'] = ($settings['storage_verified'] ?? false) === true;
            }
            $previous = $secrets[$profileId] ?? [];
            $key = $input['r2_access_key_id'] ?? '';
            $secret = $input['r2_secret_access_key'] ?? '';
            if (($key !== '' && $secret === '') || ($key === '' && $secret !== '')) {
                throw new CloudflareOperationException(Copy::text('messages.cloudflare.storage.enter-both-the-r2-access-key-id'));
            }
            $key = $key !== '' ? $key : ($previous['access_key_id'] ?? null);
            $secret = $secret !== '' ? $secret : ($previous['secret_access_key'] ?? null);
            $missingCredentials = $key === null || $secret === null;
            if (! $missingCredentials) {
                $this->validateCredentials($key, $secret);
            }
            $token = $api->r2ManagementToken($integration);
            $exists = $api->r2BucketExists($integration, $bucket);
            if ($exists) {
                $api->assertR2BucketPrivate($integration, $account, $bucket);
            } else {
                $this->createBucket($integration, ['r2_bucket' => $bucket]);
            }
            if ($missingCredentials) {
                throw new CloudflareOperationException(Copy::text($exists
                    ? 'messages.shared.runtime.r2-bucket-credentials-existing'
                    : 'messages.shared.runtime.r2-bucket-credentials-created'));
            }
            $profiles[$profileId] = ['account_id' => $account, 'bucket' => $bucket, 'verified' => false];
            $secrets[$profileId] = ['access_key_id' => $key, 'secret_access_key' => $secret, 'management_token' => $token];
            $settings['r2_profiles'] = $profiles;
            $settings['r2_profile_id'] = $profileId;
            $credentials['r2_profiles'] = $secrets;
        }
        $settings['storage_enabled'] = $enabled;
        $settings['backup_storage'] = $selection;
        $integration->settings = $settings;
        $integration->credentials = $credentials;
        $integration->enabled = (bool) ($settings['domains_enabled'] ?? $integration->enabled) || $enabled
            || (bool) ($settings['email_enabled'] ?? false) || (bool) ($settings['customer_email_enabled'] ?? false);
    }

    /**
     * Create one explicitly named bucket without saving the integration.
     *
     * @param  Integration  $integration  Unsaved account and management credentials.
     * @param  array<string, mixed>  $input  Requested bucket name.
     * @return array<string, mixed> Confirmed bucket metadata.
     */
    public function createBucket(Integration $integration, array $input): array
    {
        $api = app(CloudflareApi::class);
        $bucket = $api->r2BucketName($input['r2_bucket'] ?? null);
        $result = $api->createR2Bucket($integration, $bucket);
        $account = $api->identifier($integration->settings['account_id'] ?? null, '/\A[a-f0-9]{32}\z/i');
        try {
            $api->assertR2BucketPrivate($integration, $account, $bucket);
        } catch (CloudflareOperationException) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare.storage.the-bucket-was-created-but-its-privacy'));
        }

        return $result;
    }

    /**
     * Select the current profile, or defer to the configured Aeris disk.
     *
     * @return string|null Durable R2 handle or null for Aeris storage.
     */
    public function selectedDisk(): ?string
    {
        $location = $this->defaultLocation();
        if ($location === 'aeris') {
            return null;
        }
        $this->assertPrivate($location);

        return $location;
    }

    /**
     * List storage locations currently available for new site selections.
     *
     * @return array<string, string> Location handles mapped to display-safe labels.
     */
    public function availableLocations(): array
    {
        $integration = Integration::where('provider', 'cloudflare')->first();
        $locations = ['aeris' => 'Aeris'];
        if ($this->storageAvailable($integration)) {
            foreach ($this->verifiedLocations($integration) as $handle => $bucket) {
                $locations[$handle] = Copy::text('pages.integrations.cloudflare.r2-profile-label', ['bucket' => $bucket]);
            }
        }

        return $locations;
    }

    /**
     * Resolve the configured default, rejecting unavailable R2 selections.
     *
     * @return string The Aeris location or a verified R2 handle.
     */
    public function defaultLocation(): string
    {
        $integration = Integration::where('provider', 'cloudflare')->first();
        $settings = $integration?->settings ?? [];
        $selection = $settings['backup_storage'] ?? 'aeris';
        if ($selection === 'r2') {
            $id = $settings['r2_profile_id'] ?? null;
            $selection = is_string($id) ? self::PREFIX.$id : '';
        }
        if ($selection === 'aeris') {
            return 'aeris';
        }
        if (! is_string($selection) || ! $this->storageAvailable($integration)
            || ! isset($this->verifiedLocations($integration)[$selection])) {
            throw new RuntimeException(Copy::text('messages.cloudflare.storage.cloudflare-r2-is-selected-but-its-storage'));
        }

        return $selection;
    }

    /**
     * Determine whether R2 is enabled on a connected, stable integration.
     *
     * @param  Integration|null  $integration  Current Cloudflare integration.
     * @return bool Whether R2 locations may be selected.
     */
    private function storageAvailable(?Integration $integration): bool
    {
        return $integration?->enabled === true
            && ($integration->settings['storage_enabled'] ?? false) === true
            && ($integration->settings['cleanup_pending'] ?? false) === false
            && $integration->connected();
    }

    /**
     * Label a recorded location independently of its current availability.
     *
     * @param  string  $handle  Aeris location or recorded R2 handle.
     * @return string Display-safe label, including an unavailable-profile fallback.
     */
    public function locationLabel(string $handle): string
    {
        if ($handle === 'aeris') {
            return 'Aeris';
        }
        if (! str_starts_with($handle, self::PREFIX)) {
            throw new RuntimeException(Copy::text('messages.cloudflare.storage.the-cloudflare-r2-backup-profile-handle-is'));
        }
        try {
            $integration = Integration::where('provider', 'cloudflare')->first();
            if ($integration !== null) {
                return Copy::text('pages.integrations.cloudflare.r2-profile-label', [
                    'bucket' => $this->profileMetadata($integration, $handle)['bucket'],
                ]);
            }
        } catch (RuntimeException) {
            // Backup tables must remain usable when the recorded profile is invalid.
        }

        return Copy::text('pages.integrations.cloudflare.r2-profile-unavailable');
    }

    /**
     * Reject R2 disablement while sites have assigned R2 locations.
     *
     * @return void
     */
    public function assertCanDisable(): void
    {
        if ($this->hasSiteDependencies()) {
            throw new CloudflareOperationException(Copy::text('messages.integrations.management.r2-sites-need-storage'));
        }
    }

    /**
     * Include legacy sites inheriting an R2 default when checking storage dependencies.
     *
     * @return bool Whether a site currently depends on R2.
     */
    public function hasSiteDependencies(): bool
    {
        $selection = Integration::where('provider', 'cloudflare')->first()?->settings['backup_storage'] ?? 'aeris';
        $legacyUsesR2 = is_string($selection) && ($selection === 'r2' || str_starts_with($selection, self::PREFIX));

        return DB::table('sites')->where(function ($query) use ($legacyUsesR2): void {
            $query->where('backup_location', 'like', self::PREFIX.'%');
            if ($legacyUsesR2) {
                $query->orWhereNull('backup_location');
            }
        })->exists();
    }

    /**
     * List verified profiles with valid credentials, including while storage is disabled.
     *
     * @param  Integration  $integration  Integration holding profile history.
     * @return array<string, string> R2 handles mapped to bucket labels.
     */
    public function verifiedLocations(Integration $integration): array
    {
        $settings = $integration->settings ?? [];
        $profiles = $settings['r2_profiles'] ?? [];
        if (! is_array($profiles)) {
            return [];
        }
        $locations = [];
        foreach ($profiles as $id => $profile) {
            if (! is_string($id) || ! is_array($profile)) {
                continue;
            }
            $verified = $profile['verified'] ?? (($settings['r2_profile_id'] ?? null) === $id
                && ($settings['storage_verified'] ?? false) === true);
            if ($verified !== true) {
                continue;
            }
            try {
                [$validated, $credentials] = $this->profileFromIntegration($integration, self::PREFIX.$id);
                $token = $credentials['management_token'] ?? null;
                if (! is_string($token) || $token === '' || strlen($token) > 4096 || preg_match('/[\x00-\x20\x7f]/', $token)) {
                    continue;
                }
                $locations[self::PREFIX.$id] = $validated['bucket'];
            } catch (RuntimeException) {
                continue;
            }
        }

        return $locations;
    }

    /**
     * Resolve a saved R2 profile independently of the current selection.
     *
     * @param  string  $handle  Durable backup storage handle.
     * @return Filesystem Newly built stream-capable disk with fresh credentials.
     */
    public function disk(string $handle): Filesystem
    {
        [$profile, $credentials] = $this->profile($handle);

        return $this->build($profile, $credentials);
    }

    /**
     * Verify a saved bucket is private before writing a backup.
     *
     * @param  string  $handle  Durable backup storage handle.
     * @return void
     */
    public function assertPrivate(string $handle): void
    {
        [$profile, $credentials] = $this->profile($handle);
        $integration = new Integration(['credentials' => ['token' => $credentials['management_token'] ?? null]]);
        app(CloudflareApi::class)->assertR2BucketPrivate($integration, $profile['account_id'], $profile['bucket']);
    }

    /**
     * Verify a saved R2 configuration with a private temporary object.
     *
     * @param  Integration  $integration  Saved storage configuration.
     * @return void
     */
    public function testConnection(Integration $integration): void
    {
        $settings = $integration->settings ?? [];
        if (($settings['storage_enabled'] ?? false) !== true || ! is_string($settings['r2_profile_id'] ?? null)) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare.storage.enable-and-save-r2-storage-before-testing'));
        }
        [$profile, $credentials] = $this->profileFromIntegration($integration, self::PREFIX.$settings['r2_profile_id']);
        if (! preg_match('/\A[a-f0-9]{32}\z/i', $credentials['access_key_id'])) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare.storage.the-r2-access-key-id-must-contain'));
        }
        if (! preg_match('/\A[a-f0-9]{64}\z/i', $credentials['secret_access_key'])) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare.storage.the-r2-secret-access-key-must-contain'));
        }
        app(CloudflareApi::class)->assertR2BucketPrivate($integration, $profile['account_id'], $profile['bucket']);
        $disk = $this->build($profile, $credentials);
        $key = 'site-backups/r2-check-'.bin2hex(random_bytes(16)).'.probe';
        $value = bin2hex(random_bytes(32));
        $written = false;
        $failure = null;
        $operation = 'upload';
        try {
            $stream = fopen('php://memory', 'w+b');
            if ($stream === false) {
                throw new RuntimeException(Copy::text('messages.cloudflare.storage.could-not-prepare-r2-verification'));
            }
            try {
                fwrite($stream, $value);
                rewind($stream);
                $written = true;
                if (! $disk->writeStream($key, $stream, ['visibility' => 'private'])) {
                    throw new RuntimeException(Copy::text('messages.cloudflare.storage.r2-write-failed'));
                }
            } finally {
                fclose($stream);
            }
            $operation = 'read-back';
            $read = $disk->readStream($key);
            if (! is_resource($read)) {
                throw new RuntimeException(Copy::text('messages.cloudflare.storage.r2-read-failed'));
            }
            try {
                if (stream_get_contents($read) !== $value) {
                    throw new RuntimeException(Copy::text('messages.cloudflare.storage.r2-returned-unexpected-data'));
                }
            } finally {
                fclose($read);
            }
        } catch (Throwable $exception) {
            $failure = Copy::text('messages.shared.runtime.r2-check-failed', [
                'operation' => $operation, 'diagnostic' => $this->failureDiagnostic($exception),
            ]);
        }
        if ($written) {
            $operation = 'delete';
            try {
                if (! $disk->delete($key)) {
                    throw new RuntimeException(Copy::text('messages.cloudflare.storage.r2-cleanup-failed'));
                }
                $operation = 'absence check';
                if ($disk->fileExists($key)) {
                    throw new RuntimeException(Copy::text('messages.cloudflare.storage.r2-cleanup-failed'));
                }
            } catch (Throwable $exception) {
                throw new CloudflareOperationException(($failure === null ? '' : $failure.' ')
                    .Copy::text('messages.shared.runtime.r2-cleanup-unconfirmed', [
                        'operation' => $operation, 'diagnostic' => $this->failureDiagnostic($exception),
                    ]));
            }
        }
        if ($failure !== null) {
            throw new CloudflareOperationException(Copy::text('messages.shared.runtime.r2-verification-failed', ['reason' => $failure]));
        }
    }

    /**
     * Extract safe S3 status and error codes without exposing signed requests or secrets.
     *
     * @param  Throwable  $exception  Adapter failure that may wrap an AWS error.
     * @return string Safe provider diagnostics, if available.
     */
    private function failureDiagnostic(Throwable $exception): string
    {
        do {
            if ($exception instanceof AwsException) {
                $status = $exception->getStatusCode();
                $code = $exception->getAwsErrorCode();

                return ($status === null ? '' : ' HTTP '.$status.'.')
                    .(is_string($code) && preg_match('/\A[A-Za-z][A-Za-z0-9_]{0,79}\z/', $code) ? ' S3 error: '.$code.'.' : '')
                    .($exception->isConnectionError() ? ' Connection to R2 failed.' : '');
            }
            $exception = $exception->getPrevious();
        } while ($exception !== null);

        return '';
    }

    /**
     * Remove unsupported private ACLs only from Aeris archive and test uploads.
     *
     * @param  Filesystem  $disk  Laravel S3 filesystem.
     * @return void
     */
    public function withoutAcl(Filesystem $disk): void
    {
        if (! $disk instanceof AwsS3V3Adapter) {
            throw new RuntimeException(Copy::text('messages.cloudflare.storage.the-no-acl-option-requires-a-laravel'));
        }
        $handlers = $disk->getClient()->getHandlerList();
        if (! $handlers->hasMiddleware('aeris-private-backup-no-acl')) {
            $handlers->appendInit(function ($next) {
                return function ($command, $request = null) use ($next) {
                    if (in_array($command->getName(), ['PutObject', 'CreateMultipartUpload'], true)
                        && ($command['ACL'] ?? null) === 'private'
                        && preg_match('~(?:^|/)site-backups/(?:[0-9a-f-]+\.tar\.gz|r2-check-[0-9a-f]+\.probe)\z~', $command['Key'] ?? '')) {
                        unset($command['ACL']);
                    }

                    return $next($command, $request);
                };
            }, 'aeris-private-backup-no-acl');
        }
    }

    /**
     * Resolve a profile from freshly queried integration settings.
     *
     * @param  string  $handle  Durable storage handle.
     * @return array{array<string, string>, array<string, string>} Profile and secrets.
     */
    private function profile(string $handle): array
    {
        $integration = Integration::where('provider', 'cloudflare')->first();
        if ($integration === null) {
            throw new RuntimeException(Copy::text('messages.cloudflare.storage.the-cloudflare-r2-backup-profile-is-unavailable'));
        }

        return $this->profileFromIntegration($integration, $handle);
    }

    /**
     * Validate the immutable account, bucket and encrypted credentials of a profile.
     *
     * @param  Integration  $integration  Integration holding profile history.
     * @param  string  $handle  Durable storage handle.
     * @return array{array<string, string>, array<string, string>} Profile and secrets.
     */
    private function profileFromIntegration(Integration $integration, string $handle): array
    {
        $profile = $this->profileMetadata($integration, $handle);
        $id = substr($handle, strlen(self::PREFIX));
        $credentials = $integration->credentials['r2_profiles'][$id] ?? null;
        if (! is_array($credentials)) {
            throw new RuntimeException(Copy::text('messages.cloudflare.storage.the-recorded-cloudflare-r2-backup-profile-or'));
        }
        $this->validateCredentials($credentials['access_key_id'] ?? null, $credentials['secret_access_key'] ?? null);

        return [$profile, $credentials];
    }

    /**
     * Validate the immutable account and bucket identity of a recorded profile.
     *
     * @param  Integration  $integration  Integration holding profile history.
     * @param  string  $handle  Durable storage handle.
     * @return array{account_id: string, bucket: string} Validated profile identity.
     */
    private function profileMetadata(Integration $integration, string $handle): array
    {
        if (! preg_match('/\Aaeris-r2:([a-f0-9]{64})\z/', $handle, $matches)) {
            throw new RuntimeException(Copy::text('messages.cloudflare.storage.the-cloudflare-r2-backup-profile-handle-is'));
        }
        $profile = $integration->settings['r2_profiles'][$matches[1]] ?? null;
        if (! is_array($profile)) {
            throw new RuntimeException(Copy::text('messages.cloudflare.storage.the-recorded-cloudflare-r2-backup-profile-or'));
        }
        $api = app(CloudflareApi::class);
        $account = $api->identifier($profile['account_id'] ?? null, '/\A[a-f0-9]{32}\z/i');
        $bucket = $api->r2BucketName($profile['bucket'] ?? null);
        if (! hash_equals($matches[1], hash('sha256', $account.'/'.$bucket))) {
            throw new RuntimeException(Copy::text('messages.cloudflare.storage.the-recorded-cloudflare-r2-backup-profile-was'));
        }

        return ['account_id' => $account, 'bucket' => $bucket];
    }

    /**
     * Construct an uncached private stream-based R2 adapter.
     *
     * @param  array<string, string>  $profile  Immutable account and bucket.
     * @param  array<string, string>  $credentials  Encrypted S3 credentials.
     * @return AwsS3V3Adapter Private R2 filesystem.
     */
    private function build(array $profile, #[\SensitiveParameter] array $credentials): AwsS3V3Adapter
    {
        try {
            $disk = Storage::build([
                'driver' => 's3', 'key' => $credentials['access_key_id'], 'secret' => $credentials['secret_access_key'],
                'region' => 'auto', 'bucket' => $profile['bucket'],
                'endpoint' => 'https://'.$profile['account_id'].'.r2.cloudflarestorage.com',
                'visibility' => 'private', 'stream_reads' => true, 'throw' => true,
                'request_checksum_calculation' => 'when_required',
                'response_checksum_validation' => 'when_required',
            ]);
            if (! $disk instanceof AwsS3V3Adapter) {
                throw new RuntimeException(Copy::text('messages.cloudflare.storage.the-r2-backup-disk-must-use-the'));
            }
            $this->withoutAcl($disk);

            return $disk;
        } catch (Throwable) {
            throw new RuntimeException(Copy::text('messages.cloudflare.storage.could-not-initialize-the-cloudflare-r2-backup'));
        }
    }

    /**
     * Reject missing or malformed S3 credentials without displaying them.
     *
     * @param  mixed  $key  R2 access key ID.
     * @param  mixed  $secret  R2 secret access key.
     * @return void
     */
    private function validateCredentials(#[\SensitiveParameter] mixed $key, #[\SensitiveParameter] mixed $secret): void
    {
        if (! is_string($key) || ! is_string($secret) || $key === '' || $secret === ''
            || strlen($key) > 4096 || strlen($secret) > 4096
            || preg_match('/[\x00-\x20\x7f]/', $key.$secret)) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare.storage.enter-valid-r2-access-key-credentials'));
        }
    }
}
