<?php

namespace MM\Aeris\Services;

use Aws\Exception\AwsException;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\Storage;
use MM\Aeris\Models\Integration;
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
            throw new CloudflareOperationException(Copy::text('messages.cloudflare-r2-storage.choose-a-valid-backup-storage-option-dadcaf5'));
        }
        if (! $enabled && $selection === 'r2') {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare-r2-storage.choose-aeris-storage-driver-before-disabling-r2-4b71b3b'));
        }
        if ($enabled) {
            $api = app(CloudflareApi::class);
            $account = $api->identifier($settings['account_id'] ?? null, '/\A[a-f0-9]{32}\z/i');
            $bucket = $api->r2BucketName($input['r2_bucket'] ?? null);
            $profileId = hash('sha256', $account.'/'.$bucket);
            $profiles = $settings['r2_profiles'] ?? [];
            $secrets = $credentials['r2_profiles'] ?? [];
            if (! is_array($profiles) || ! is_array($secrets)) {
                throw new CloudflareOperationException(Copy::text('messages.cloudflare-r2-storage.the-saved-r2-profiles-are-invalid-inspect-b23dff5'));
            }
            $previous = $secrets[$profileId] ?? [];
            $key = $input['r2_access_key_id'] ?? '';
            $secret = $input['r2_secret_access_key'] ?? '';
            if (($key !== '' && $secret === '') || ($key === '' && $secret !== '')) {
                throw new CloudflareOperationException(Copy::text('messages.cloudflare-r2-storage.enter-both-the-r2-access-key-id-6104034'));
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
                    ? 'messages.runtime.r2-bucket-credentials-existing'
                    : 'messages.runtime.r2-bucket-credentials-created'));
            }
            $profiles[$profileId] = ['account_id' => $account, 'bucket' => $bucket];
            $secrets[$profileId] = ['access_key_id' => $key, 'secret_access_key' => $secret, 'management_token' => $token];
            $settings['r2_profiles'] = $profiles;
            $settings['r2_profile_id'] = $profileId;
            $credentials['r2_profiles'] = $secrets;
        }
        $settings['storage_enabled'] = $enabled;
        $settings['backup_storage'] = $selection;
        $integration->settings = $settings;
        $integration->credentials = $credentials;
        $integration->enabled = (bool) ($settings['domains_enabled'] ?? $integration->enabled) || $enabled;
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
            throw new CloudflareOperationException(Copy::text('messages.cloudflare-r2-storage.the-bucket-was-created-but-its-privacy-e8ba09c'));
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
        $integration = Integration::where('provider', 'cloudflare')->first();
        $settings = $integration?->settings ?? [];
        $selection = $settings['backup_storage'] ?? 'aeris';
        if ($selection === 'aeris') {
            return null;
        }
        if ($integration?->enabled !== true || $selection !== 'r2' || ($settings['storage_enabled'] ?? false) !== true
            || ! is_string($settings['r2_profile_id'] ?? null)) {
            throw new RuntimeException(Copy::text('messages.cloudflare-r2-storage.cloudflare-r2-is-selected-but-its-storage-9258bd1'));
        }
        $handle = self::PREFIX.$settings['r2_profile_id'];
        $this->assertPrivate($handle);

        return $handle;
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
            throw new CloudflareOperationException(Copy::text('messages.cloudflare-r2-storage.enable-and-save-r2-storage-before-testing-59fd7e6'));
        }
        [$profile, $credentials] = $this->profileFromIntegration($integration, self::PREFIX.$settings['r2_profile_id']);
        if (! preg_match('/\A[a-f0-9]{32}\z/i', $credentials['access_key_id'])) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare-r2-storage.the-r2-access-key-id-must-contain-4ae5eda'));
        }
        if (! preg_match('/\A[a-f0-9]{64}\z/i', $credentials['secret_access_key'])) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare-r2-storage.the-r2-secret-access-key-must-contain-dfeb3df'));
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
                throw new RuntimeException(Copy::text('messages.cloudflare-r2-storage.could-not-prepare-r2-verification-9144872'));
            }
            try {
                fwrite($stream, $value);
                rewind($stream);
                $written = true;
                if (! $disk->writeStream($key, $stream, ['visibility' => 'private'])) {
                    throw new RuntimeException(Copy::text('messages.cloudflare-r2-storage.r2-write-failed-e2fa51d'));
                }
            } finally {
                fclose($stream);
            }
            $operation = 'read-back';
            $read = $disk->readStream($key);
            if (! is_resource($read)) {
                throw new RuntimeException(Copy::text('messages.cloudflare-r2-storage.r2-read-failed-1210302'));
            }
            try {
                if (stream_get_contents($read) !== $value) {
                    throw new RuntimeException(Copy::text('messages.cloudflare-r2-storage.r2-returned-unexpected-data-8202b45'));
                }
            } finally {
                fclose($read);
            }
        } catch (Throwable $exception) {
            $failure = Copy::text('messages.runtime.r2-check-failed', [
                'operation' => $operation, 'diagnostic' => $this->failureDiagnostic($exception),
            ]);
        }
        if ($written) {
            $operation = 'delete';
            try {
                if (! $disk->delete($key)) {
                    throw new RuntimeException(Copy::text('messages.cloudflare-r2-storage.r2-cleanup-failed-7fb4f34'));
                }
                $operation = 'absence check';
                if ($disk->fileExists($key)) {
                    throw new RuntimeException(Copy::text('messages.cloudflare-r2-storage.r2-cleanup-failed-7fb4f34'));
                }
            } catch (Throwable $exception) {
                throw new CloudflareOperationException(($failure === null ? '' : $failure.' ')
                    .Copy::text('messages.runtime.r2-cleanup-unconfirmed', [
                        'operation' => $operation, 'diagnostic' => $this->failureDiagnostic($exception),
                    ]));
            }
        }
        if ($failure !== null) {
            throw new CloudflareOperationException(Copy::text('messages.runtime.r2-verification-failed', ['reason' => $failure]));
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
            throw new RuntimeException(Copy::text('messages.cloudflare-r2-storage.the-no-acl-option-requires-a-laravel-f4fec43'));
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
            throw new RuntimeException(Copy::text('messages.cloudflare-r2-storage.the-cloudflare-r2-backup-profile-is-unavailable-92a48d1'));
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
        if (! preg_match('/\Aaeris-r2:([a-f0-9]{64})\z/', $handle, $matches)) {
            throw new RuntimeException(Copy::text('messages.cloudflare-r2-storage.the-cloudflare-r2-backup-profile-handle-is-1b001fb'));
        }
        $profile = $integration->settings['r2_profiles'][$matches[1]] ?? null;
        $credentials = $integration->credentials['r2_profiles'][$matches[1]] ?? null;
        if (! is_array($profile) || ! is_array($credentials)) {
            throw new RuntimeException(Copy::text('messages.cloudflare-r2-storage.the-recorded-cloudflare-r2-backup-profile-or-23a4a13'));
        }
        $api = app(CloudflareApi::class);
        $account = $api->identifier($profile['account_id'] ?? null, '/\A[a-f0-9]{32}\z/i');
        $bucket = $api->r2BucketName($profile['bucket'] ?? null);
        if (! hash_equals($matches[1], hash('sha256', $account.'/'.$bucket))) {
            throw new RuntimeException(Copy::text('messages.cloudflare-r2-storage.the-recorded-cloudflare-r2-backup-profile-was-56ea71e'));
        }
        $this->validateCredentials($credentials['access_key_id'] ?? null, $credentials['secret_access_key'] ?? null);

        return [['account_id' => $account, 'bucket' => $bucket], $credentials];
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
                throw new RuntimeException(Copy::text('messages.cloudflare-r2-storage.the-r2-backup-disk-must-use-the-23e5c75'));
            }
            $this->withoutAcl($disk);

            return $disk;
        } catch (Throwable) {
            throw new RuntimeException(Copy::text('messages.cloudflare-r2-storage.could-not-initialize-the-cloudflare-r2-backup-a98a31b'));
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
            throw new CloudflareOperationException(Copy::text('messages.cloudflare-r2-storage.enter-valid-r2-access-key-credentials-7760c6c'));
        }
    }
}
