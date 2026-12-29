<?php

namespace MM\Aeris\Workers\Services;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use MM\Aeris\Applications\ApplicationRegistry;
use MM\Aeris\Applications\Contracts\HostedApplication;
use MM\Aeris\Applications\Meros\Exceptions\ThemeEditingOpen;
use MM\Aeris\Portal\Services\OperationTelemetry;
use MM\Aeris\Sites\Services\ResourceAllocations;
use MM\Aeris\Sites\Services\ResourcePlans;
use MM\Aeris\Sites\Support\SiteUrl;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\Problems\OperationFailure;
use MM\Aeris\Support\Problems\Problem;
use MM\Aeris\Workers\Exceptions\WorkerCapacityRejected;
use MM\Aeris\Workers\Exceptions\WorkerRejected;
use MM\Aeris\Workers\Exceptions\WorkerUpdateRejected;
use MM\Aeris\Workers\Models\WorkerConnection;
use RuntimeException;

class AerisWorker
{
    /** Release image roles shared by every hosted application. */
    public const SHARED_RUNTIME_IMAGES = ['development-tools', 'ssh', 'editor'];

    /** Release image roles published separately for each hosted application. */
    public const APPLICATION_RUNTIME_IMAGES = ['runtime', 'setup'];

    private ?int $connectionId = null;

    /**
     * Use a registered worker connection.
     *
     * @param  string  $url
     * @param  string  $token
     * @param  array<string, string>|null  $tlsIdentity  Optional per-worker CA and portal client identity.
     * @return void
     */
    public function __construct(private string $url, #[\SensitiveParameter] private string $token, #[\SensitiveParameter] private ?array $tlsIdentity = null) {}

    /**
     * Use a saved worker's encrypted token and optional per-worker TLS identity.
     *
     * @param  WorkerConnection  $connection  Registered worker.
     * @return AerisWorker
     */
    public static function forConnection(WorkerConnection $connection): self
    {
        $client = new self($connection->url, $connection->token, $connection->tls_identity);
        $client->connectionId = $connection->id;

        return $client;
    }

    /**
     * Identify the registered worker this client was built for.
     *
     * @return int|null Worker connection ID; null for an unregistered client.
     */
    public function connectionId(): ?int
    {
        return $this->connectionId;
    }

    /**
     * Check whether a worker URL has an allowed transport and no embedded credentials.
     *
     * @param  string  $url
     * @return bool
     */
    public static function validUrl(string $url): bool
    {
        if (preg_match('/[\x00-\x20\x7f]/', $url) || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $parts = parse_url($url);
        $scheme = $parts['scheme'] ?? null;
        $host = $parts['host'] ?? null;

        return is_array($parts) && is_string($host)
            && ! isset($parts['user']) && ! isset($parts['pass'])
            && ! isset($parts['query']) && ! isset($parts['fragment'])
            && ($scheme === 'https' || (config('aeris.access_mode') === 'local' && $scheme === 'http' && in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)));
    }

    /**
     * Verify the configured worker identity.
     *
     * @return void
     */
    public function check(): void
    {
        $this->identity();
    }

    /**
     * Read running identity, tolerating older workers without update support.
     *
     * @return array{version: ?string, updates_supported: bool, updates_unavailable_reason: ?string, emergency_stop_supported: bool, emergency_release_supported: bool, runtime_upgrade_supported: bool, development_ssh_supported: bool, environment_ssh_supported: bool, resources: ?array}
     */
    public function identity(): array
    {
        $response = $this->request('GET', '/v1/worker', timeout: 5);
        if ($response->json('service') !== 'aeris-worker' || $response->json('api_version') !== '1') {
            throw new RuntimeException(Copy::text('messages.workers.transport.worker-authentication-failed-or-the-worker-returned'));
        }
        $version = $response->json('version');
        $supported = $response->json('updates_supported') === true;
        $reason = $response->json('updates_unavailable_reason');
        if (! is_string($reason) || trim($reason) === '') {
            $reason = Copy::text('messages.shared.runtime.update-unsupported');
        } elseif (mb_strlen($reason) > 300 || preg_match('/[\x00-\x1f\x7f]/', $reason)) {
            $reason = Copy::text('messages.shared.runtime.update-reason-invalid');
        }

        return ['version' => is_string($version) && WorkerVersion::valid($version) ? $version : null,
            'updates_supported' => $supported, 'updates_unavailable_reason' => $supported ? null : trim($reason),
            'emergency_stop_supported' => $response->json('emergency_stop_supported') === true,
            'emergency_release_supported' => $response->json('emergency_release_supported') === true,
            'runtime_upgrade_supported' => $response->json('runtime_upgrade_supported') === true,
            'development_ssh_supported' => $response->json('development_ssh_supported') === true,
            'environment_ssh_supported' => $response->json('environment_ssh_supported') === true,
            'resources' => $this->validResourceStatus($response->json('resources')) ? $response->json('resources') : null];
    }

    /**
     * Return verified host capacity or fail closed if the worker cannot report it.
     *
     * @return array<string, mixed>
     */
    public function resourceStatus(): array
    {
        $status = $this->identity()['resources'];
        if ($status === null) {
            throw new RuntimeException('The worker did not report a valid resource capacity.');
        }

        return $status;
    }

    /**
     * Reserve a set of exact environment allocations atomically on this worker.
     *
     * @param  string  $id  Random 32-character hexadecimal hold identifier.
     * @param  string  $rootSlug  Worker slug of the first environment.
     * @param  array<string, array{slug: string, resources: array<string, mixed>}>  $environments  Exact intended environments.
     * @param  int  $expiresInSeconds  Hold lifetime, at most one hour.
     * @return array<string, mixed> Verified worker hold.
     */
    public function createResourceHold(string $id, string $rootSlug, array $environments, int $expiresInSeconds = 3600): array
    {
        $this->validateHoldId($id);
        $plan = [];
        $slugs = [];
        foreach ($environments as $name => $environment) {
            if (! is_array($environment) || ! is_string($environment['slug'] ?? null)
                || ! preg_match('/\A[a-z0-9][a-z0-9_-]{0,40}\z/', $environment['slug'])
                || (array_key_exists('size_id', $environment) && (! is_string($environment['size_id'])
                    || ! preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $environment['size_id'])))
                || ! is_array($environment['resources'] ?? null) || isset($slugs[$environment['slug']])) {
                throw new RuntimeException('Invalid resource hold.');
            }
            $plan[$name] = $environment['resources'];
            $slugs[$environment['slug']] = true;
        }
        if (! ResourcePlans::valid($plan) || ! isset($slugs[$rootSlug])
            || $expiresInSeconds < 1 || $expiresInSeconds > 3600) {
            throw new RuntimeException('Invalid resource hold.');
        }
        $result = $this->request('POST', '/v1/resource-holds', [
            'id' => $id, 'root_slug' => $rootSlug, 'expires_in_seconds' => $expiresInSeconds,
            'environments' => $environments,
        ])->json();
        $hold = $this->validatedResourceHold($id, $result);
        if ($hold['root_slug'] !== $rootSlug || $hold['environments'] != $environments) {
            throw new RuntimeException('The worker returned a different resource hold.');
        }

        return $hold;
    }

    /**
     * Inspect an existing resource hold before attempting a retry.
     *
     * @param  string  $id  Previously issued hold identifier.
     * @return array<string, mixed> Verified worker hold.
     */
    public function resourceHold(string $id): array
    {
        $this->validateHoldId($id);

        return $this->validatedResourceHold($id, $this->request('GET', '/v1/resource-holds/'.$id)->json());
    }

    /**
     * Renew an exact worker hold using a retry-stable observed and requested expiry.
     *
     * @param  array<string, mixed>  $hold  Previously verified worker hold.
     * @param  string  $expiresAt  Requested whole-second UTC deadline.
     * @return array<string, mixed> Confirmed renewed hold.
     */
    public function renewResourceHold(array $hold, string $expiresAt): array
    {
        $id = $hold['id'] ?? null;
        if (! is_string($id)) {
            throw new RuntimeException('Invalid resource hold.');
        }
        $this->validateHoldId($id);
        $hold = $this->validatedResourceHold($id, $hold);
        $expiry = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $expiresAt, new \DateTimeZone('UTC'));
        if (! $expiry || $expiry->format('Y-m-d\TH:i:s\Z') !== $expiresAt
            || ! preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,9})?Z\z/', $hold['expires_at'])) {
            throw new RuntimeException('Invalid resource hold renewal deadline.');
        }
        $result = $this->request('POST', '/v1/resource-holds/'.$id.'/renew', [
            'expected_expires_at' => $hold['expires_at'], 'expires_at' => $expiresAt,
        ])->json();
        $renewed = $this->validatedResourceHold($id, $result);
        if ($renewed['root_slug'] !== $hold['root_slug'] || $renewed['environments'] != $hold['environments']
            || $renewed['expires_at'] !== $expiresAt) {
            throw new RuntimeException('The worker returned a different resource hold.');
        }

        return $renewed;
    }

    /**
     * Release any unused held capacity, including an already released hold.
     *
     * @param  string  $id  Previously issued hold identifier.
     * @return void
     */
    public function releaseResourceHold(string $id): void
    {
        $this->validateHoldId($id);
        if ($this->request('DELETE', '/v1/resource-holds/'.$id)->status() !== 204) {
            throw new RuntimeException('The worker did not confirm resource hold release.');
        }
    }

    /**
     * Reject unsafe hold identifiers before constructing a worker URL.
     *
     * @param  string  $id  Untrusted hold identifier.
     * @return void
     */
    private function validateHoldId(string $id): void
    {
        if (! preg_match('/\A[a-f0-9]{32}\z/', $id)) {
            throw new RuntimeException('Invalid resource hold identifier.');
        }
    }

    /**
     * Validate the identity and reservation fields of a worker hold.
     *
     * @param  string  $id  Expected identifier.
     * @param  mixed  $value  Untrusted worker response.
     * @return array<string, mixed>
     */
    private function validatedResourceHold(string $id, mixed $value): array
    {
        if (! is_array($value) || ($value['id'] ?? null) !== $id
            || ! is_string($value['root_slug'] ?? null) || ! preg_match('/\A[a-z0-9][a-z0-9_-]{0,40}\z/', $value['root_slug'])
            || ! is_string($value['expires_at'] ?? null) || strtotime($value['expires_at']) === false
            || ! is_array($value['environments'] ?? null) || $value['environments'] === []) {
            throw new RuntimeException('The worker returned an invalid resource hold.');
        }
        $plan = [];
        $slugs = [];
        foreach ($value['environments'] as $name => $environment) {
            if (! is_array($environment) || ! is_string($environment['slug'] ?? null)
                || ! preg_match('/\A[a-z0-9][a-z0-9_-]{0,40}\z/', $environment['slug'])
                || (array_key_exists('size_id', $environment) && (! is_string($environment['size_id'])
                    || ! preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $environment['size_id'])))
                || ! is_array($environment['resources'] ?? null) || isset($slugs[$environment['slug']])) {
                throw new RuntimeException('The worker returned an invalid resource hold.');
            }
            $plan[$name] = $environment['resources'];
            $slugs[$environment['slug']] = true;
        }
        if (! ResourcePlans::valid($plan) || ! isset($slugs[$value['root_slug']])) {
            throw new RuntimeException('The worker returned an invalid resource hold.');
        }

        return array_intersect_key($value, array_flip(['id', 'root_slug', 'expires_at', 'environments']));
    }

    /**
     * Read a validated snapshot of running container usage.
     *
     * @return array<int, array{slug: string, environment: string, containers: int, cpu_percent: float|int, memory_bytes: float|int, memory_limit_bytes: float|int}>
     */
    public function usage(): array
    {
        $rows = $this->request('GET', '/v1/worker/usage', timeout: 35)->json('environments');
        if (! is_array($rows) || ! array_is_list($rows)) {
            throw new RuntimeException(Copy::text('pages.workers.show.usage-invalid'));
        }
        $seen = [];
        foreach ($rows as $row) {
            if (! is_array($row) || ! is_string($row['slug'] ?? null) || ! preg_match('/\A[a-z0-9][a-z0-9_-]{0,40}\z/', $row['slug'])
                || isset($seen[$row['slug']]) || ! in_array($row['environment'] ?? null, ResourcePlans::ENVIRONMENTS, true)
                || ! is_int($row['containers'] ?? null) || $row['containers'] < 1) {
                throw new RuntimeException(Copy::text('pages.workers.show.usage-invalid'));
            }
            foreach (['cpu_percent', 'memory_bytes', 'memory_limit_bytes'] as $field) {
                if ((! is_int($row[$field] ?? null) && ! is_float($row[$field] ?? null))
                    || ! is_finite((float) $row[$field]) || $row[$field] < 0) {
                    throw new RuntimeException(Copy::text('pages.workers.show.usage-invalid'));
                }
            }
            $seen[$row['slug']] = true;
        }

        return array_map(fn ($row) => array_intersect_key($row, array_flip(['slug', 'environment', 'containers', 'cpu_percent', 'memory_bytes', 'memory_limit_bytes'])), $rows);
    }

    /**
     * Read the worker's verified default runtime for future environments.
     *
     * @param  int  $timeout  Request budget in seconds, bounded by the calling job.
     * @return array{reference: string, manifest: array<string, mixed>}|null
     */
    public function runtimeDefault(int $timeout = 10): ?array
    {
        $data = $this->request('GET', '/v1/worker/runtime-default', timeout: $timeout)->json();
        if (! is_array($data) || ! array_key_exists('release', $data)) {
            throw new RuntimeException(Copy::text('messages.workers.runtime.invalid-default'));
        }
        if ($data['release'] === null) {
            return null;
        }

        return $this->runtimeCandidate($data['release']);
    }

    /**
     * Resolve a published version to a verified immutable runtime release.
     *
     * @param  string  $version  Published worker release tag.
     * @return array{reference: string, manifest: array<string, mixed>}
     */
    public function resolveRuntimeRelease(string $version): array
    {
        if (! WorkerVersion::valid($version)) {
            throw new RuntimeException(Copy::text('messages.workers.runtime.invalid-version'));
        }
        $candidate = $this->runtimeCandidate($this->request('POST', '/v1/worker/runtime-releases/resolve', ['version' => $version], 185)->json());
        if ($candidate['manifest']['version'] !== $version) {
            throw new RuntimeException(Copy::text('messages.workers.runtime.different-release'));
        }

        return $candidate;
    }

    /**
     * Select a verified release for newly created environments only.
     *
     * @param  string  $version  Approved release version.
     * @param  string  $reference  Approved immutable release image reference.
     * @return array{reference: string, manifest: array<string, mixed>}
     */
    public function setRuntimeDefault(string $version, string $reference): array
    {
        if (! WorkerVersion::valid($version) || ! preg_match('#\Aghcr\.io/mirror-and-mountain/aeris-worker-release@sha256:[a-f0-9]{64}\z#', $reference)) {
            throw new RuntimeException(Copy::text('messages.workers.runtime.invalid-selection'));
        }
        $data = $this->request('PUT', '/v1/worker/runtime-default', ['version' => $version, 'reference' => $reference], 185)->json();
        $candidate = $this->runtimeCandidate(is_array($data) ? ($data['release'] ?? null) : null);
        if ($candidate['reference'] !== $reference || $candidate['manifest']['version'] !== $version) {
            throw new RuntimeException(Copy::text('messages.workers.runtime.different-default'));
        }

        return $candidate;
    }

    /**
     * Submit a confirmed upgrade of one environment to an immutable runtime.
     *
     * @param  string  $slug  Confirmed worker environment.
     * @param  string  $id  Durable operation UUID.
     * @param  string  $version  Reviewed release version.
     * @param  string  $reference  Reviewed immutable release.
     * @return array<string, mixed> Validated worker status.
     */
    public function startRuntimeUpgrade(string $slug, string $id, string $version, string $reference): array
    {
        $this->validateBackupIdentity($slug, $id);
        if (! WorkerVersion::valid($version) || ! preg_match('#\Aghcr\.io/mirror-and-mountain/aeris-worker-release@sha256:[a-f0-9]{64}\z#', $reference)) {
            throw new RuntimeException(Copy::text('messages.workers.runtime.invalid-selection'));
        }
        $data = $this->request('POST', '/v1/sites/'.$slug.'/runtime-upgrades', [
            'operation_id' => $id, 'version' => $version, 'reference' => $reference, 'confirmed' => true,
        ], 185)->json();

        return $this->runtimeUpgradeResult($slug, $id, $version, $reference, $data);
    }

    /**
     * Inspect an existing runtime migration without replaying it.
     *
     * @param  string  $slug  Confirmed worker environment.
     * @param  string  $id  Durable operation UUID.
     * @param  string  $version  Approved release version.
     * @param  string  $reference  Approved immutable release.
     * @return array<string, mixed> Validated worker status.
     */
    public function runtimeUpgradeStatus(string $slug, string $id, string $version, string $reference): array
    {
        $this->validateBackupIdentity($slug, $id);
        $data = $this->request('GET', '/v1/sites/'.$slug.'/runtime-upgrades/'.$id, timeout: 10)->json();

        return $this->runtimeUpgradeResult($slug, $id, $version, $reference, $data);
    }

    /**
     * Confirm restoration of the safety backup into another clean database.
     *
     * @param  string  $slug  Confirmed worker environment.
     * @param  string  $id  Original upgrade UUID.
     * @param  string  $recoveryId  Durable recovery UUID.
     * @param  string  $version  Approved release version.
     * @param  string  $reference  Approved immutable release.
     * @return array<string, mixed> Validated worker status.
     */
    public function recoverRuntimeUpgrade(string $slug, string $id, string $recoveryId, string $version, string $reference): array
    {
        $this->validateBackupIdentity($slug, $id);
        $this->validateBackupIdentity($slug, $recoveryId);
        $data = $this->request('POST', '/v1/sites/'.$slug.'/runtime-upgrades/'.$id.'/recovery', [
            'recovery_id' => $recoveryId, 'confirmed' => true,
        ], 15)->json();

        $status = $this->runtimeUpgradeResult($slug, $id, $version, $reference, $data);
        if (($status['recovery_id'] ?? null) !== $recoveryId) {
            throw new RuntimeException('The worker returned a different runtime recovery identity.');
        }

        return $status;
    }

    /**
     * Validate runtime status identity and reject malformed worker responses.
     *
     * @param  string  $slug  Expected worker environment.
     * @param  string  $id  Expected operation UUID.
     * @param  string  $version  Expected version.
     * @param  string  $reference  Expected immutable release.
     * @param  mixed  $data  Untrusted worker response.
     * @return array<string, mixed> Confirmed operation status.
     */
    private function runtimeUpgradeResult(string $slug, string $id, string $version, string $reference, mixed $data): array
    {
        if (! is_array($data) || ($data['site_slug'] ?? null) !== $slug || ($data['operation_id'] ?? null) !== $id
            || ($data['backup_id'] ?? null) !== $id || ($data['version'] ?? null) !== $version || ($data['reference'] ?? null) !== $reference
            || ! in_array($data['state'] ?? null, ['queued', 'running', 'succeeded', 'failed'], true)
            || ! is_string($data['phase'] ?? null) || strlen($data['phase']) > 200
            || ! array_key_exists('error', $data) || ($data['error'] !== null && ! is_string($data['error']))
            || (isset($data['recovery_id']) && (! is_string($data['recovery_id']) || ! Str::isUuid($data['recovery_id'])
                || strtolower($data['recovery_id']) !== $data['recovery_id'] || $data['recovery_id'] === $id))
            || (($data['outcome'] ?? null) === 'recovered' && ! isset($data['recovery_id']))
            || (($data['state'] ?? null) === 'succeeded' && ! in_array($data['outcome'] ?? null, ['upgraded', 'recovered'], true))) {
            throw new RuntimeException('The worker returned an invalid runtime upgrade status.');
        }

        return $data;
    }

    /**
     * Validate release metadata returned by the worker before presenting or using it.
     *
     * @param  mixed  $value  Untrusted worker response.
     * @return array{reference: string, manifest: array<string, mixed>}
     */
    private function runtimeCandidate(mixed $value): array
    {
        $manifest = is_array($value) ? ($value['manifest'] ?? null) : null;
        $reference = is_array($value) ? ($value['reference'] ?? null) : null;
        if (! is_string($reference) || ! preg_match('#\Aghcr\.io/mirror-and-mountain/aeris-worker-release@sha256:[a-f0-9]{64}\z#', $reference)
            || ! is_array($manifest) || ($manifest['schema_version'] ?? null) !== 2
            || ! is_string($manifest['version'] ?? null) || ! WorkerVersion::valid($manifest['version'])
            || ! is_string($manifest['source_commit'] ?? null) || ! preg_match('/\A[a-f0-9]{40}\z/', $manifest['source_commit'])
            || ($manifest['site_uid'] ?? null) !== 33 || ($manifest['site_gid'] ?? null) !== 33
            || ! is_string($manifest['mariadb_series'] ?? null) || ! preg_match('/\A[1-9][0-9]*\.(0|[1-9][0-9]*)\z/', $manifest['mariadb_series'])
            || ! is_array($manifest['images'] ?? null) || count($manifest['images']) !== count(self::SHARED_RUNTIME_IMAGES) + 1
            || ! is_array($manifest['applications'] ?? null) || $manifest['applications'] === [] || count($manifest['applications']) > 32) {
            throw new RuntimeException(Copy::text('messages.workers.runtime.invalid-metadata'));
        }
        foreach (self::SHARED_RUNTIME_IMAGES as $role) {
            if (! $this->publishedImage($manifest['images'][$role] ?? null, $role)) {
                throw new RuntimeException(Copy::text('messages.workers.runtime.invalid-images'));
            }
        }
        foreach ($manifest['applications'] as $application => $images) {
            if (! is_string($application) || ! ApplicationRegistry::validId($application)
                || ! is_array($images) || count($images) !== count(self::APPLICATION_RUNTIME_IMAGES)) {
                throw new RuntimeException(Copy::text('messages.workers.runtime.invalid-images'));
            }
            foreach (self::APPLICATION_RUNTIME_IMAGES as $role) {
                if (! $this->publishedImage($images[$role] ?? null, $application.'-'.$role)) {
                    throw new RuntimeException(Copy::text('messages.workers.runtime.invalid-images'));
                }
            }
        }
        foreach (app(ApplicationRegistry::class)->ids() as $application) {
            if (! isset($manifest['applications'][$application])) {
                throw new RuntimeException(Copy::text('messages.workers.runtime.missing-application', ['application' => $application]));
            }
        }
        if (! is_string($manifest['images']['mariadb'] ?? null)
            || ! preg_match('#\Adocker\.io/library/mariadb@sha256:[a-f0-9]{64}\z#', $manifest['images']['mariadb'])) {
            throw new RuntimeException(Copy::text('messages.workers.runtime.invalid-database-image'));
        }
        if (array_key_exists('versions', $manifest)) {
            $versions = $manifest['versions'];
            if (! is_array($versions) || count($versions) !== 2 || ! isset($versions['amd64'], $versions['arm64'])) {
                throw new RuntimeException(Copy::text('messages.workers.runtime.invalid-metadata'));
            }
            foreach (['amd64', 'arm64'] as $architecture) {
                $components = $versions[$architecture];
                if (! is_array($components) || count($components) !== 5) {
                    throw new RuntimeException(Copy::text('messages.workers.runtime.invalid-metadata'));
                }
                foreach (['php', 'wp_cli', 'composer', 'node', 'npm'] as $component) {
                    $version = $components[$component] ?? null;
                    if (! is_string($version) || strlen($version) > 64
                        || ! preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+(?:[.-][0-9A-Za-z.-]+)?\z/', $version)) {
                        throw new RuntimeException(Copy::text('messages.workers.runtime.invalid-metadata'));
                    }
                }
            }
        }

        return ['reference' => $reference, 'manifest' => $manifest];
    }

    /**
     * Check that a release image is the digest-pinned published repository for one role.
     *
     * @param  mixed  $image  Untrusted image reference.
     * @param  string  $name  Repository suffix after aeris-worker-, such as ssh or meros-runtime.
     * @return bool
     */
    private function publishedImage(mixed $image, string $name): bool
    {
        return is_string($image)
            && preg_match('#\Aghcr\.io/mirror-and-mountain/aeris-worker-'.preg_quote($name, '#').'@sha256:[a-f0-9]{64}\z#', $image) === 1;
    }

    /** Check current certificate maintenance state, including changes since client creation. */
    public function mutationsPaused(): bool
    {
        return $this->connectionId !== null
            && WorkerConnection::whereKey($this->connectionId)->whereNotNull('pending_tls_renewal')->exists();
    }

    /**
     * Validate worker-reported capacity, including optional environment-slot support.
     *
     * @param  mixed  $status  Untrusted worker response.
     * @return bool
     */
    private function validResourceStatus(mixed $status): bool
    {
        if (! is_array($status) || ! is_string($status['host_id'] ?? null)
            || ! preg_match('/\A[0-9a-f]{32}\z/', $status['host_id'])
            || ! is_bool($status['configured'] ?? null) || ! is_bool($status['disk_quota_supported'] ?? null)) {
            return false;
        }
        foreach (['budget', 'reserved', 'remaining'] as $field) {
            if (! is_array($status[$field] ?? null) || ! is_int($status[$field]['cpu_millis'] ?? null)
                || ! is_int($status[$field]['memory_mb'] ?? null)) {
                return false;
            }
        }
        foreach (['disk_budget_mb', 'disk_reserved_mb', 'disk_remaining_mb'] as $field) {
            if (! is_int($status[$field] ?? null)) {
                return false;
            }
        }
        if (array_key_exists('environment_reservations', $status) && ! is_bool($status['environment_reservations'])) {
            return false;
        }
        foreach (['capacity', 'overhead'] as $field) {
            if (isset($status[$field]) && (! is_array($status[$field])
                || ! is_int($status[$field]['cpu_millis'] ?? null) || $status[$field]['cpu_millis'] < 0
                || ! is_int($status[$field]['memory_mb'] ?? null) || $status[$field]['memory_mb'] < 0)) {
                return false;
            }
        }
        if (array_key_exists('new_environment_overhead', $status)
            && (! is_array($status['new_environment_overhead']) || count($status['new_environment_overhead']) !== 2
                || ! is_int($status['new_environment_overhead']['cpu_millis'] ?? null)
                || $status['new_environment_overhead']['cpu_millis'] < 0 || $status['new_environment_overhead']['cpu_millis'] > 1000000
                || ! is_int($status['new_environment_overhead']['memory_mb'] ?? null)
                || $status['new_environment_overhead']['memory_mb'] < 0 || $status['new_environment_overhead']['memory_mb'] > 1048576)) {
            return false;
        }
        if (array_key_exists('environments_registered', $status)
            && (! is_int($status['environments_registered']) || $status['environments_registered'] < 0)) {
            return false;
        }
        if (array_key_exists('environment_limit_supported', $status) && ! is_bool($status['environment_limit_supported'])) {
            return false;
        }
        if (($status['environment_limit_supported'] ?? false) === true
            && (! is_int($status['environments_registered'] ?? null) || $status['environments_registered'] < 0)) {
            return false;
        }
        foreach (['max_environments', 'environment_slots_used'] as $field) {
            if ((($status['environment_limit_supported'] ?? false) === true || array_key_exists($field, $status))
                && (! is_int($status[$field] ?? null) || $status[$field] < 0)) {
                return false;
            }
        }
        if (isset($status['environment_slots_used'], $status['environments_registered'])
            && $status['environment_slots_used'] < $status['environments_registered']) {
            return false;
        }
        if (array_key_exists('environment_type_limits_supported', $status) && ! is_bool($status['environment_type_limits_supported'])) {
            return false;
        }
        if (($status['environment_type_limits_supported'] ?? false) === true) {
            foreach (['environment_type_limits', 'environment_type_slots_used'] as $field) {
                if (! is_array($status[$field] ?? null) || count($status[$field]) !== 3) {
                    return false;
                }
                foreach (['development', 'staging', 'production'] as $environment) {
                    if (! is_int($status[$field][$environment] ?? null) || $status[$field][$environment] < 0
                        || ($field === 'environment_type_limits' && $status[$field][$environment] > 1000000)) {
                        return false;
                    }
                }
            }
            if (isset($status['environment_slots_used']) && array_sum($status['environment_type_slots_used']) !== $status['environment_slots_used']) {
                return false;
            }
        }
        if (array_key_exists('hosting_size_policy_supported', $status) && ! is_bool($status['hosting_size_policy_supported'])) {
            return false;
        }
        if (isset($status['hosting_size_policy']) || isset($status['hosting_size_slots_used'])) {
            if (($status['hosting_size_policy_supported'] ?? false) !== true
                || ! is_array($status['hosting_size_policy'] ?? null) || $status['hosting_size_policy'] === []
                || ! is_array($status['hosting_size_slots_used'] ?? null)
                || array_diff_key($status['hosting_size_policy'], $status['hosting_size_slots_used'])
                || array_diff_key($status['hosting_size_slots_used'], $status['hosting_size_policy'])) {
                return false;
            }
            $total = 0;
            foreach ($status['hosting_size_policy'] as $environment => $sizes) {
                $used = $status['hosting_size_slots_used'][$environment];
                if (! in_array($environment, ResourcePlans::ENVIRONMENTS, true) || ! is_array($sizes) || $sizes === []
                    || count($sizes) > 50 || ! is_array($used) || array_diff_key($sizes, $used) || array_diff_key($used, $sizes)) {
                    return false;
                }
                foreach ($sizes as $id => $rule) {
                    if ((! is_string($id) && ! is_int($id)) || ! preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', (string) $id)
                        || ! is_array($rule) || ! is_int($rule['max_environments'] ?? null)
                        || $rule['max_environments'] < 0 || $rule['max_environments'] > 1000000
                        || ! ResourceAllocations::valid($rule['resources'] ?? null, $environment)
                        || ! is_int($used[$id]) || $used[$id] < 0) {
                        return false;
                    }
                    $total += $used[$id];
                }
            }
            if (isset($status['environment_slots_used']) && $total !== $status['environment_slots_used']) {
                return false;
            }
        }
        if (array_key_exists('hostname', $status)
            && (! is_string($status['hostname']) || $status['hostname'] === '' || strlen($status['hostname']) > 255
                || trim($status['hostname']) !== $status['hostname'] || ! preg_match('//u', $status['hostname'])
                || preg_match('/\p{Cc}/u', $status['hostname']))) {
            return false;
        }

        return true;
    }

    /**
     * Read authenticated update state without trusting worker-provided error text.
     *
     * @return array{state: string, version: ?string, error: ?string}
     */
    public function updateStatus(): array
    {
        $data = $this->request('GET', '/v1/worker/updates', timeout: 5)->json();
        if (! is_array($data) || ! in_array($data['state'] ?? null, ['idle', 'accepted', 'running', 'succeeded', 'failed'], true)
            || ! array_key_exists('version', $data) || ! array_key_exists('error', $data)
            || ($data['version'] !== null && (! is_string($data['version']) || ! WorkerVersion::valid($data['version'])))
            || ($data['error'] !== null && ! is_string($data['error']))) {
            throw new RuntimeException(Copy::text('messages.workers.transport.the-worker-returned-an-invalid-update-status'));
        }

        return ['state' => $data['state'], 'version' => $data['version'],
            'error' => $data['error'] !== null ? Copy::text('messages.workers.transport.the-worker-reported-an-update-error-inspect') : null];
    }

    /**
     * Request an update, accepting only an explicit 202 for the exact tag.
     *
     * @param  string  $version  Validated fixed-repository release tag.
     * @return void
     */
    public function requestUpdate(string $version): void
    {
        if (! WorkerVersion::valid($version)) {
            throw new RuntimeException(Copy::text('messages.workers.transport.invalid-worker-update-version'));
        }
        $response = $this->request('POST', '/v1/worker/updates', ['version' => $version], 5);
        if ($response->status() !== 202 || $response->json('state') !== 'accepted' || $response->json('version') !== $version) {
            throw new RuntimeException(Copy::text('messages.workers.transport.the-worker-did-not-confirm-acceptance-of'));
        }
    }

    /**
     * List sites managed by the worker.
     *
     * @return array<int, array{slug: string, title: string, port: int, url: string, status: string, error: ?string}>
     */
    public function sites(): array
    {
        $data = $this->request('GET', '/v1/sites')->json();
        if (! is_array($data) || ! array_is_list($data)) {
            throw new RuntimeException(Copy::text('messages.workers.transport.the-worker-returned-an-invalid-site-list'));
        }

        return array_map(fn ($site) => $this->site($site), $data);
    }

    /**
     * Read a single worker site without changing it.
     *
     * @param  string  $slug
     * @return array{slug: string, title: string, port: int, url: string, status: string, error: ?string}
     */
    public function getSite(string $slug): array
    {
        if (! preg_match('/\A[a-z0-9][a-z0-9_-]{0,40}\z/', $slug)) {
            throw new RuntimeException(Copy::text('messages.workers.transport.invalid-site-identifier'));
        }
        $site = $this->site($this->request('GET', '/v1/sites/'.$slug)->json());
        if ($site['slug'] !== $slug) {
            throw new RuntimeException(Copy::text('messages.workers.transport.the-worker-returned-an-unexpected-site'));
        }

        return $site;
    }

    /**
     * Apply a worker-side down-detection preference only to the expected environment.
     *
     * @param  string  $slug  Confirmed worker environment identifier.
     * @param  bool  $enabled  Desired monitoring state.
     * @param  string  $token  Idempotent preference revision.
     * @param  string  $url  Expected canonical environment URL.
     * @return array<string, mixed> Validated monitoring status.
     */
    public function configureUptime(string $slug, bool $enabled, string $token, string $url): array
    {
        if (! preg_match('/\A[a-z0-9][a-z0-9_-]{0,40}\z/', $slug) || ! Str::isUuid($token)) {
            throw new RuntimeException('Invalid environment monitoring identity.');
        }
        $status = $this->uptime($this->request('PUT', '/v1/sites/'.$slug.'/uptime',
            ['enabled' => $enabled, 'token' => $token, 'expected_url' => $url], timeout: 5)->json());
        if ($status['enabled'] !== $enabled || ($status['token'] ?? null) !== $token) {
            throw new RuntimeException('The worker did not confirm the requested monitoring revision.');
        }

        return $status;
    }

    /**
     * Validate bounded worker observations before persisting or emailing their timestamps.
     *
     * @param  mixed  $value  Worker monitoring representation.
     * @return array<string, mixed>
     */
    private function uptime(mixed $value): array
    {
        if (! is_array($value) || ! is_bool($value['enabled'] ?? null)
            || ! in_array($value['state'] ?? null, ['disabled', 'waiting', 'paused', 'up', 'degraded', 'down'], true)
            || ! is_int($value['sequence'] ?? null) || $value['sequence'] < 0
            || ! is_int($value['consecutive_failures'] ?? null) || $value['consecutive_failures'] < 0 || $value['consecutive_failures'] > 3
            || ! is_array($value['transitions'] ?? null) || ! array_is_list($value['transitions']) || count($value['transitions']) > 100
            || ! array_key_exists('checked_at', $value)
            || ($value['enabled'] && ! is_string($value['token'] ?? null))
            || (isset($value['token']) && (! is_string($value['token']) || ! Str::isUuid($value['token'])))) {
            throw new RuntimeException('The worker returned invalid down-detection data.');
        }
        $times = $value['checked_at'] === null ? [] : [$value['checked_at']];
        $sequence = $value['sequence'] - count($value['transitions']);
        if ($sequence < 0 || ($value['sequence'] > 0 && $value['transitions'] === [])) {
            throw new RuntimeException('The worker returned invalid down-detection history.');
        }
        foreach ($value['transitions'] as $transition) {
            if (! is_array($transition) || ($transition['sequence'] ?? null) !== ++$sequence
                || ! in_array($transition['state'] ?? null, ['down', 'up'], true)) {
                throw new RuntimeException('The worker returned invalid down-detection history.');
            }
            $times[] = $transition['at'] ?? null;
        }
        foreach ($times as $time) {
            if (! is_string($time) || ! preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,9})?(?:Z|[+-]\d{2}:\d{2})\z/', $time)) {
                throw new RuntimeException('The worker returned an invalid down-detection timestamp.');
            }
            $parsed = date_parse($time);
            if ($parsed['warning_count'] > 0 || $parsed['error_count'] > 0) {
                throw new RuntimeException('The worker returned an invalid down-detection timestamp.');
            }
            try {
                $date = CarbonImmutable::parse($time);
            } catch (\InvalidArgumentException $exception) {
                throw new RuntimeException('The worker returned an invalid down-detection timestamp.', previous: $exception);
            }
            if ($date->gt(now()->addMinutes(5))) {
                throw new RuntimeException('The worker clock is ahead of the portal; check time synchronization.');
            }
        }

        return array_intersect_key($value, array_flip(['enabled', 'token', 'state', 'sequence', 'consecutive_failures', 'checked_at', 'transitions']));
    }

    public function emergencyStop(string $slug): void
    {
        if (! preg_match('/\A[a-z0-9][a-z0-9_-]{0,40}\z/', $slug)) {
            throw new RuntimeException('Invalid worker environment identifier.');
        }

        try {
            $response = $this->request('POST', '/v1/sites/'.$slug.'/abort', ['confirmation' => $slug], timeout: 8);
        } catch (RuntimeException $exception) {
            if (in_array($exception->getCode(), [404, 405, 501], true)) {
                throw new RuntimeException('The worker does not support emergency stop or this environment was not found.', previous: $exception);
            }
            throw new RuntimeException('The worker did not confirm stopping; inspect this placement.', previous: $exception);
        }
        if ($response->json('stopped') !== true || $response->json('inspection_required') !== true) {
            throw new RuntimeException('The worker returned an unconfirmed stop result.');
        }
    }

    public function inspectEmergency(string $slug): array
    {
        if (! preg_match('/\A[a-z0-9][a-z0-9_-]{0,40}\z/', $slug)) {
            throw new RuntimeException('Invalid worker environment identifier.');
        }
        try {
            $proof = $this->request('GET', '/v1/sites/'.$slug.'/abort', timeout: 8)->json();
        } catch (RuntimeException $exception) {
            throw new RuntimeException('Worker inspection is unconfirmed. Update and restart unsupported workers, retry the stop, and inspect this placement.', previous: $exception);
        }
        if (! is_array($proof) || ! is_string($proof['generation'] ?? null)
            || ! preg_match('/\A[0-9a-f]{32}\z/', $proof['generation'])
            || ! is_string($proof['metadata'] ?? null) || ! preg_match('/\A[0-9a-f]{64}\z/', $proof['metadata'])
            || ! is_bool($proof['present'] ?? null)
            || ! in_array($proof['status'] ?? null, ['missing', 'failed', 'stopped', 'removed'], true)
            || (($proof['status'] === 'missing') === $proof['present'])) {
            throw new RuntimeException('Worker inspection returned an invalid proof.');
        }

        return $proof;
    }

    /**
     * Release an inspected stop, durably cancelling any unaccepted runtime requests first.
     *
     * @param  string  $slug  Confirmed placement.
     * @param  array<string, mixed>  $proof  Worker inspection proof.
     * @param  array<int, string>  $cancelRuntimeUpgrades  Original UUIDs to prevent from starting later.
     * @return void
     */
    public function releaseEmergency(string $slug, array $proof, array $cancelRuntimeUpgrades = []): void
    {
        if (! preg_match('/\A[a-z0-9][a-z0-9_-]{0,40}\z/', $slug)) {
            throw new RuntimeException('Invalid worker environment identifier.');
        }
        foreach ($cancelRuntimeUpgrades as $id) {
            $this->validateBackupIdentity($slug, $id);
        }
        $payload = ['confirmation' => $slug, 'inspected' => true, 'proof' => $proof];
        if ($cancelRuntimeUpgrades !== []) {
            $payload['cancel_runtime_upgrades'] = $cancelRuntimeUpgrades;
        }
        try {
            $response = $this->request('POST', '/v1/sites/'.$slug.'/abort/release',
                $payload, timeout: 8);
        } catch (RuntimeException $exception) {
            throw new RuntimeException('Worker release was not confirmed. Inspect this placement and retry.', previous: $exception);
        }
        if ($response->json('released') !== true) {
            throw new RuntimeException('Worker release was not confirmed. Inspect this placement and retry.');
        }
    }

    /**
     * Refresh a running site's title and URL without changing its worker identifier.
     *
     * @param  string  $slug  The worker's immutable site identifier.
     * @return array{slug: string, title: string, port: int, url: string, status: string, error: ?string}
     */
    public function updateSiteInformation(string $slug): array
    {
        if (! preg_match('/\A[a-z0-9][a-z0-9_-]{0,40}\z/', $slug)) {
            throw new RuntimeException(Copy::text('messages.workers.transport.invalid-site-identifier'));
        }
        $site = $this->site($this->request('POST', '/v1/sites/'.$slug.'/refresh-wordpress', timeout: 15)->json());
        if ($site['slug'] !== $slug || $site['status'] !== 'ready'
            || trim($site['title']) === '' || strlen($site['title']) > 160 || strpbrk($site['title'], "\r\n") !== false) {
            throw new RuntimeException(Copy::text('messages.workers.transport.the-worker-returned-invalid-wordpress-site-details'));
        }

        return $site;
    }

    /**
     * Create a new administrator on a single WordPress environment.
     *
     * @param  string  $slug  The worker's immutable environment identifier.
     * @param  string  $username  The new WordPress username.
     * @param  string  $email  The new WordPress email address.
     * @param  string  $password  The initial password, never persisted by the portal.
     * @return void
     */
    public function createWordPressAdministrator(string $slug, string $username, string $email, #[\SensitiveParameter] string $password): void
    {
        $this->validSlug($slug);
        $response = $this->request('POST', '/v1/sites/'.$slug.'/wordpress-administrators', [
            'username' => $username, 'email' => $email, 'password' => $password,
        ], 45, true);
        if ($response->status() === 400) {
            throw new RuntimeException(Copy::text('messages.workers.transport.wordpress-did-not-accept-the-username-or'), 400);
        }
        if ($response->status() === 409) {
            throw new RuntimeException(Copy::text('messages.workers.transport.that-username-or-email-is-already-in'), 409);
        }
        if ($response->status() !== 201 || $response->json('status') !== 'created') {
            throw new RuntimeException(Copy::text('messages.workers.transport.the-administrator-could-not-be-confirmed-check'));
        }
    }

    /**
     * Request creation of an environment and verify its resource reservation.
     *
     * @param  array<string, mixed>  $data  Request data, which may contain private credentials.
     * @return array<string, mixed> Confirmed worker environment.
     */
    public function createSite(#[\SensitiveParameter] array $data): array
    {
        if (! app(ApplicationRegistry::class)->has($data['application'] ?? null)) {
            throw new RuntimeException(Copy::text('messages.plans.application-unavailable'));
        }
        $response = $this->request('POST', '/v1/sites', $data, timeout: ($data['source'] ?? null) === 'seed' ? 900 : 10);
        if ($response->status() !== 202) {
            throw new RuntimeException(Copy::text('messages.workers.transport.the-worker-returned-an-unexpected-creation-response'));
        }

        $site = $this->site($response->json());
        if (isset($data['resources']) && ($site['resources'] ?? null) !== $data['resources']) {
            throw new RuntimeException('The worker did not confirm the requested resource allocation.');
        }
        if (isset($data['size_id']) && ($site['size_id'] ?? null) !== $data['size_id']) {
            throw new RuntimeException('The worker did not confirm the requested hosting size.');
        }
        if ($site['slug'] !== $data['slug'] || ($site['application'] ?? null) !== $data['application']) {
            throw new RuntimeException(Copy::text('messages.workers.transport.the-worker-returned-an-unexpected-site'));
        }
        $expectedPort = empty($data['auto_port']) ? $data['port'] : $site['port'];
        $expectedUrl = $data['public_url'] ?? ('http://localhost:'.$expectedPort);
        if ($site['url'] !== $expectedUrl || (empty($data['auto_port']) && $site['port'] !== $data['port'])) {
            throw new RuntimeException(Copy::text('messages.workers.transport.the-worker-returned-an-unexpected-site-url'));
        }

        return $site;
    }

    /**
     * Update a stopped environment and require the worker to confirm its limits.
     *
     * @param  array<string, mixed>  $allocation
     * @return array<string, mixed>
     */
    public function updateResources(string $slug, array $allocation): array
    {
        if (! preg_match('/\A[a-z0-9][a-z0-9_-]{0,40}\z/', $slug)) {
            throw new RuntimeException('Invalid site identifier.');
        }
        $site = $this->site($this->request('PUT', '/v1/sites/'.$slug.'/resources', $allocation)->json());
        if ($site['slug'] !== $slug || ($site['resources'] ?? null) !== $allocation) {
            throw new RuntimeException('The worker did not confirm the requested resource allocation.');
        }

        return $site;
    }

    /**
     * Update a stopped environment to an explicitly identified hosting size.
     *
     * @param  string  $slug  Worker environment identifier.
     * @param  string  $sizeId  Selected hosting-size identity.
     * @param  array<string, mixed>  $allocation  Exact size allocation.
     * @return array<string, mixed> Verified worker environment.
     */
    public function updateHostingSize(string $slug, string $sizeId, array $allocation): array
    {
        if (! preg_match('/\A[a-z0-9][a-z0-9_-]{0,40}\z/', $slug) || ! preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $sizeId)) {
            throw new RuntimeException('Invalid environment or hosting size identifier.');
        }
        $site = $this->site($this->request('PUT', '/v1/sites/'.$slug.'/hosting-size', [
            'size_id' => $sizeId, 'resources' => $allocation,
        ])->json());
        if ($site['slug'] !== $slug || ($site['size_id'] ?? null) !== $sizeId || ($site['resources'] ?? null) != $allocation) {
            throw new RuntimeException('The worker did not confirm the requested hosting size and resource allocation.');
        }

        return $site;
    }

    /**
     * Set or clear the analytics tracker a production environment loads.
     *
     * @param  string  $slug  Worker environment identifier.
     * @param  string|null  $scriptUrl  Public tracker script URL, or null to disable.
     * @param  string|null  $websiteId  Analytics website identifier, or null to disable.
     * @return array<string, mixed> Verified worker environment.
     */
    public function updateAnalytics(string $slug, ?string $scriptUrl, ?string $websiteId): array
    {
        if (! preg_match('/\A[a-z0-9][a-z0-9_-]{0,40}\z/', $slug)) {
            throw new RuntimeException('Invalid site identifier.');
        }
        $requested = ['script_url' => (string) $scriptUrl, 'website_id' => (string) $websiteId];
        $site = $this->site($this->request('PUT', '/v1/sites/'.$slug.'/analytics', $requested, 150)->json());
        $confirmed = is_array($site['analytics'] ?? null) ? $site['analytics'] : ['script_url' => '', 'website_id' => ''];
        if ($site['slug'] !== $slug || ($confirmed['script_url'] ?? null) !== $requested['script_url'] || ($confirmed['website_id'] ?? null) !== $requested['website_id']) {
            throw new RuntimeException('The worker did not confirm the requested analytics configuration.');
        }

        return $site;
    }

    /**
     * Start, stop, or remove a site's containers without deleting its data.
     *
     * @param  string  $slug
     * @param  string  $action
     * @return array{slug: string, title: string, port: int, url: string, status: string, error: ?string}
     */
    public function operateSite(string $slug, string $action): array
    {
        if (! preg_match('/^[a-z0-9][a-z0-9_-]{0,40}$/D', $slug) || ! in_array($action, ['start', 'stop', 'remove'], true)) {
            throw new RuntimeException(Copy::text('messages.workers.transport.invalid-site-lifecycle-request'));
        }
        $site = $this->site($this->request('POST', '/v1/sites/'.$slug.'/'.$action, timeout: 150)->json());
        if ($site['slug'] !== $slug) {
            throw new RuntimeException(Copy::text('messages.workers.transport.the-worker-returned-an-unexpected-site'));
        }

        return $site;
    }

    /**
     * Permanently delete a site after explicit slug confirmation.
     *
     * @param  string  $slug
     * @param  string  $confirmation
     * @return void
     */
    public function deleteSite(string $slug, string $confirmation): void
    {
        if (! preg_match('/^[a-z0-9][a-z0-9_-]{0,40}$/D', $slug) || $confirmation !== $slug) {
            throw new RuntimeException(Copy::text('messages.workers.transport.site-deletion-confirmation-does-not-match'));
        }
        $response = $this->request('DELETE', '/v1/sites/'.$slug, ['confirmation' => $confirmation], 150);
        if ($response->json('status') !== 'deleted') {
            throw new RuntimeException(Copy::text('messages.workers.transport.the-worker-returned-an-unexpected-deletion-response'));
        }
    }

    /**
     * Read the worker's managed connector availability and state.
     *
     * @return array{available: bool, running: bool, enabled: bool|null, tunnel_id: string|null} The connector status.
     */
    public function connectorStatus(): array
    {
        $status = $this->request('GET', '/v1/cloudflare/connector')->json();
        if (! is_array($status) || ! is_bool($status['available'] ?? null) || ! is_bool($status['running'] ?? null)
            || (isset($status['tunnel_id']) && ! is_string($status['tunnel_id']))
            || (array_key_exists('enabled', $status) && ! is_bool($status['enabled']))
            || ($status['running'] && ($status['enabled'] ?? true) === false)) {
            throw new RuntimeException(Copy::text('messages.workers.transport.the-worker-returned-an-invalid-managed-connector'));
        }

        return ['available' => $status['available'], 'running' => $status['running'],
            'enabled' => $status['enabled'] ?? null, 'tunnel_id' => $status['tunnel_id'] ?? null];
    }

    /**
     * Start a worker-owned Cloudflare connector without retaining its token.
     *
     * @param  string  $tunnelId  The expected tunnel UUID.
     * @param  string  $token  The provider-issued private connector credential.
     * @return void
     */
    public function configureConnector(string $tunnelId, string $token): void
    {
        $status = $this->request('PUT', '/v1/cloudflare/connector', ['tunnel_id' => $tunnelId, 'token' => $token])->json();
        if (! is_array($status) || ($status['running'] ?? null) !== true || ($status['tunnel_id'] ?? null) !== $tunnelId) {
            throw new RuntimeException(Copy::text('messages.workers.transport.the-worker-did-not-confirm-the-expected-managed-connector-is-running'));
        }
    }

    /**
     * Read or replace human SSH enrollment without retrieving private keys.
     *
     * @param  string  $slug  The immutable worker identifier.
     * @param  array<int, string>|null  $publicKeys  Null reads status; otherwise replace human keys.
     * @param  int  $port  Zero requests a worker-selected free SSH port.
     * @return array<string, mixed> The validated public SSH connection details.
     */
    public function ssh(string $slug, ?array $publicKeys = null, int $port = 0): array
    {
        $this->validSlug($slug);
        $result = $this->request($publicKeys === null ? 'GET' : 'PUT', '/v1/sites/'.$slug.'/ssh', $publicKeys === null ? [] : ['public_keys' => $publicKeys, 'port' => $port], $publicKeys === null ? 10 : 150)->json();
        if (! is_array($result) || ! is_bool($result['enabled'] ?? null) || ! is_int($result['port'] ?? null)
            || ! is_string($result['username'] ?? null) || ! is_string($result['path'] ?? null)
            || ! is_string($result['host_key'] ?? null) || ! is_array($result['fingerprints'] ?? null)
            || array_filter($result['fingerprints'], fn ($value) => ! is_string($value))
            || ($result['enabled'] && ($result['port'] < 1024 || $result['port'] > 65535
                || ! preg_match('/\A[a-z_][a-z0-9_-]*\z/', $result['username']) || ! str_starts_with($result['path'], '/')
                || ! str_starts_with($result['host_key'], 'ssh-ed25519 ')))) {
            throw new RuntimeException(Copy::text('messages.workers.transport.the-worker-returned-invalid-ssh-connection-details'));
        }

        return $result;
    }

    /**
     * Manage native SSH independently of the browser editor.
     *
     * @param  string  $slug  Authorized worker environment identifier.
     * @param  HostedApplication  $application  Hosted application that defines the SSH workspace.
     * @param  string  $action  Status, enable or disable.
     * @param  array<int, string>  $publicKeys  Human public keys for enabling access.
     * @return array<string, mixed> Verified native SSH connection and idle status; `interrupted` marks access to disable before reuse.
     */
    public function developmentSSH(string $slug, HostedApplication $application, string $action = 'status', array $publicKeys = []): array
    {
        $this->validSlug($slug);
        $method = match ($action) {
            'status' => 'GET', 'enable' => 'PUT', 'disable' => 'DELETE',
            default => throw new RuntimeException('Invalid SSH operation.'),
        };
        $status = $this->request($method, '/v1/sites/'.$slug.'/development-ssh',
            $action === 'enable' ? ['public_keys' => $publicKeys] : [], $action === 'status' ? 10 : 150)->json();
        $hostKeyPattern = '/\Assh-ed25519 [A-Za-z0-9+\/]+={0,2}(?: [^\r\n]*)?\z/';
        // Older workers report interrupted access as enabled without connection details.
        $interrupted = is_array($status) && (($status['state'] ?? null) === 'interrupted'
            || (! array_key_exists('state', $status) && ($status['enabled'] ?? null) === true
                && (! is_int($status['port'] ?? null) || $status['port'] < 1024
                    || ! is_string($status['host_key'] ?? null) || ! preg_match($hostKeyPattern, $status['host_key']))));
        $usable = is_array($status) && ($status['enabled'] ?? null) === true && ! $interrupted;
        if (! is_array($status) || ! is_bool($status['enabled'] ?? null) || ! is_bool($status['available'] ?? null)
            || (array_key_exists('state', $status) && ! in_array($status['state'], ['enabled', 'disabled', 'interrupted'], true))
            || ($interrupted && ! $status['enabled'])
            || ! is_int($status['port'] ?? null) || $status['port'] < 0 || $status['port'] > 65535
            || ($usable && $status['port'] < 1024) || ($status['username'] ?? null) !== 'www-data'
            || ($status['path'] ?? null) !== $application->sshWorkspacePath() || ! is_string($status['host_key'] ?? null)
            || ($usable && ! preg_match($hostKeyPattern, $status['host_key']))
            || ! is_string($status['hostname'] ?? null)
            || (($status['available'] || $status['hostname'] !== '') && ! filter_var($status['hostname'], FILTER_VALIDATE_IP)
                && ! preg_match('/\A[a-zA-Z0-9](?:[a-zA-Z0-9.-]{0,251}[a-zA-Z0-9])?\z/', $status['hostname']))
            || ! array_key_exists('unavailable_reason', $status)
            || ($status['unavailable_reason'] !== null && ! is_string($status['unavailable_reason']))
            || ! is_array($status['fingerprints'] ?? null) || ! array_is_list($status['fingerprints'])
            || array_filter($status['fingerprints'], fn ($value) => ! is_string($value))
            || ! is_int($status['idle_timeout_seconds'] ?? null) || $status['idle_timeout_seconds'] <= 0
            || ! is_int($status['idle_warning_seconds'] ?? null) || $status['idle_warning_seconds'] <= 0
            || $status['idle_warning_seconds'] >= $status['idle_timeout_seconds']
            || ! is_bool($status['idle_warning'] ?? null)
            || ! array_key_exists('idle_expires_at', $status)
            || ($status['idle_expires_at'] !== null && (! is_string($status['idle_expires_at'])
                || ! preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,9})?(?:Z|[+-]\d{2}:\d{2})\z/', $status['idle_expires_at'])
                || strtotime($status['idle_expires_at']) === false))) {
            throw new RuntimeException('The worker returned invalid SSH connection details.');
        }

        return ['interrupted' => $interrupted] + array_intersect_key($status, array_flip(['enabled', 'available', 'unavailable_reason', 'hostname', 'port',
            'username', 'path', 'host_key', 'fingerprints', 'idle_timeout_seconds', 'idle_warning_seconds', 'idle_expires_at', 'idle_warning']));
    }

    /**
     * Configure the environment's HTTPS browser origin without exposing its gateway.
     *
     * @param  string  $slug  Authorized worker environment identifier.
     * @param  string  $origin  Exact managed browser HTTPS origin.
     * @return array{origin: string, port: int} Confirmed origin and worker-loopback gateway port.
     */
    public function themeEditorOrigin(string $slug, string $origin): array
    {
        $this->validSlug($slug);
        $status = $this->request('PUT', '/v1/sites/'.$slug.'/theme-editor/origin', ['origin' => $origin])->json();
        if (! is_array($status) || ($status['origin'] ?? null) !== $origin
            || ! is_int($status['port'] ?? null) || $status['port'] < 1024 || $status['port'] > 65535) {
            throw new RuntimeException('The worker did not confirm the browser editor origin.');
        }

        return ['origin' => $status['origin'], 'port' => $status['port']];
    }

    /**
     * Read or manage an isolated development theme workspace.
     *
     * @param  string  $slug  Confirmed worker environment identifier.
     * @param  string  $workspacePath  Code folder the site's application expects the editor to open.
     * @param  string  $action  Status, start, stop or desktop enrollment.
     * @param  string|null  $publicKey  A developer's public key, never a private key.
     * @return array<string, mixed> Validated workspace and public connection metadata.
     */
    public function themeEditor(string $slug, string $workspacePath, string $action = 'status', ?string $publicKey = null): array
    {
        $this->validSlug($slug);
        [$method, $suffix] = match ($action) {
            'status' => ['GET', ''], 'start' => ['POST', ''], 'stop' => ['DELETE', ''],
            'desktop' => ['POST', '/desktop'],
            default => throw new RuntimeException(Copy::text('messages.workers.transport.invalid-theme-editor-operation')),
        };
        $data = $this->request($method, '/v1/sites/'.$slug.'/theme-editor'.$suffix,
            $publicKey === null ? [] : ['public_key' => $publicKey], $action === 'status' ? 10 : 150)->json();
        if (! is_array($data) || ! in_array($data['state'] ?? null, ['stopped', 'starting', 'ready', 'failed'], true)
            || ($data['theme_path'] ?? null) !== $workspacePath
            || ! is_bool($data['browser_available'] ?? null) || ! is_bool($data['desktop_available'] ?? null)
            || ! is_string($data['ssh_host'] ?? null)
            || (! filter_var($data['ssh_host'], FILTER_VALIDATE_IP)
                && ! preg_match('/\A[a-zA-Z0-9](?:[a-zA-Z0-9.-]{0,251}[a-zA-Z0-9])?\z/', $data['ssh_host']))) {
            throw new RuntimeException(Copy::text('messages.workers.transport.the-worker-returned-invalid-theme-editor-details'));
        }
        foreach (['error', 'browser_unavailable_reason', 'desktop_unavailable_reason'] as $field) {
            if (! array_key_exists($field, $data) || ($data[$field] !== null && (! is_string($data[$field]) || strlen($data[$field]) > 2000))) {
                throw new RuntimeException(Copy::text('messages.workers.transport.the-worker-returned-invalid-theme-editor-status'));
            }
        }
        if (array_key_exists('idle_timeout_seconds', $data)
            && (! is_int($data['idle_timeout_seconds']) || $data['idle_timeout_seconds'] <= 0
                || ! is_int($data['idle_warning_seconds'] ?? null) || $data['idle_warning_seconds'] <= 0
                || $data['idle_warning_seconds'] >= $data['idle_timeout_seconds']
                || (isset($data['idle_expires_at']) && (! is_string($data['idle_expires_at'])
                    || ! preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,9})?(?:Z|[+-]\d{2}:\d{2})\z/', $data['idle_expires_at'])
                    || strtotime($data['idle_expires_at']) === false)))) {
            throw new RuntimeException(Copy::text('messages.workers.transport.the-worker-returned-invalid-theme-editor-idle'));
        }
        $ssh = $data['ssh'] ?? null;
        if ($ssh !== null && (! is_array($ssh) || ! is_bool($ssh['enabled'] ?? null)
            || ! is_int($ssh['port'] ?? null) || ! is_string($ssh['username'] ?? null)
            || ! is_string($ssh['host_key'] ?? null)
            || ($ssh['enabled'] && ($ssh['port'] < 1024 || $ssh['port'] > 65535
                || ! preg_match('/\A[a-z_][a-z0-9_-]*\z/', $ssh['username'])
                || ! preg_match('/\Assh-ed25519 [A-Za-z0-9+\/]+={0,2}\z/', trim($ssh['host_key'])))))) {
            throw new RuntimeException(Copy::text('messages.workers.transport.the-worker-returned-invalid-theme-editor-connection'));
        }

        return $data;
    }

    /**
     * Reject queued data operations while a supported workspace or SSH access is open.
     *
     * @param  string  $slug  Confirmed environment identifier.
     * @param  HostedApplication  $application  Hosted application that defines the SSH and editor workspaces.
     * @param  string  $themeSlug  The site's theme slug, used for the editor workspace.
     * @param  bool  $development  Whether the environment can also host the theme editor.
     * @return void
     */
    public function assertThemeEditingClosed(string $slug, HostedApplication $application, string $themeSlug, bool $development = true): void
    {
        $this->validSlug($slug);
        $data = $this->request('GET', '/v1/worker', timeout: 5)->json();
        if (! is_array($data) || ($data['service'] ?? null) !== 'aeris-worker' || ($data['api_version'] ?? null) !== '1') {
            throw new RuntimeException(Copy::text('messages.workers.transport.the-worker-returned-an-unexpected-response-while'));
        }
        if ($development && ($data['theme_editor_supported'] ?? false) === true
            && $this->themeEditor($slug, $application->editorWorkspacePath($themeSlug))['state'] !== 'stopped') {
            throw new ThemeEditingOpen(Copy::text('messages.workers.transport.close-theme-editing-in-the-development-environment'));
        }
        $ssh = $development ? 'development_ssh_supported' : 'environment_ssh_supported';
        if (($data[$ssh] ?? false) === true && $this->developmentSSH($slug, $application)['enabled']) {
            throw new ThemeEditingOpen(Copy::text('messages.workers.transport.turn-off-ssh-before-operations'));
        }
    }

    /**
     * Mint a short-lived browser handoff without exposing worker credentials.
     *
     * @param  string  $slug  Confirmed development environment identifier.
     * @return array{url: string, ticket: string} Single-use form target and opaque ticket.
     */
    public function themeEditorBrowser(string $slug): array
    {
        $this->validSlug($slug);
        $data = $this->request('POST', '/v1/sites/'.$slug.'/theme-editor/browser')->json();
        $url = is_array($data) ? ($data['url'] ?? null) : null;
        $parts = is_string($url) ? parse_url($url) : false;
        if (! is_array($data) || ! is_string($data['ticket'] ?? null)
            || ! preg_match('/\A[A-Za-z0-9_-]{32,256}\z/', $data['ticket'])
            || ! is_array($parts) || ! is_string($parts['host'] ?? null)
            || filter_var($url, FILTER_VALIDATE_URL) === false
            || preg_match('/[\x00-\x20\x7f]/', $url)
            || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])
            || (($parts['scheme'] ?? null) !== 'https'
                && ! (($parts['scheme'] ?? null) === 'http' && in_array($parts['host'], ['localhost', '127.0.0.1', '[::1]'], true)))) {
            throw new RuntimeException(Copy::text('messages.workers.transport.the-worker-returned-an-invalid-browser-editor'));
        }

        return ['url' => $url, 'ticket' => $data['ticket']];
    }

    /**
     * Disable SSH and confirm the worker has terminated its sidecar.
     *
     * @param  string  $slug  The immutable worker identifier.
     * @return void
     */
    public function disableSsh(string $slug): void
    {
        $this->validSlug($slug);
        $result = $this->request('DELETE', '/v1/sites/'.$slug.'/ssh', timeout: 45)->json();
        if (! is_array($result) || ($result['enabled'] ?? null) !== false) {
            throw new RuntimeException(Copy::text('messages.workers.transport.the-worker-did-not-confirm-ssh-is'));
        }
    }

    /**
     * Start a worker-owned sync without enabling SSH or loading theme commands.
     *
     * @param  string  $slug  Collection anchor on this worker.
     * @param  string  $id  Durable approved operation UUID.
     * @param  string  $source  Source environment name.
     * @param  string  $destination  Destination environment name.
     * @param  array<string, mixed>  $selection  Explicit content selection.
     * @return array<string, mixed> Validated worker progress.
     */
    public function startSelectiveEnvironmentSync(string $slug, string $id, string $source, string $destination, array $selection): array
    {
        $this->validSlug($slug);

        return $this->syncStatus($id, $this->request('POST', '/v1/sites/'.$slug.'/environment-sync', [
            'operation_id' => $id, 'source' => $source, 'destination' => $destination, 'selection' => $selection,
        ], 45)->json());
    }

    /**
     * Reject legacy workers before reserving backups or changing destination data.
     *
     * @return void
     */
    public function checkSelectiveSyncSupport(): void
    {
        $data = $this->request('GET', '/v1/worker', timeout: 5)->json();
        if (! is_array($data) || ($data['service'] ?? null) !== 'aeris-worker' || ($data['api_version'] ?? null) !== '1'
            || ($data['selective_sync_supported'] ?? null) !== true) {
            throw new RuntimeException(Copy::text('messages.workers.transport.update-the-worker-before-synchronizing-environments'));
        }
    }

    /**
     * Require the fenced distributed synchronization protocol.
     *
     * @return void
     */
    public function checkDistributedSyncSupport(): void
    {
        $data = $this->request('GET', '/v1/worker', timeout: 5)->json();
        if (! is_array($data) || ($data['service'] ?? null) !== 'aeris-worker' || ($data['api_version'] ?? null) !== '1'
            || ($data['distributed_sync_supported'] ?? null) !== true) {
            throw new RuntimeException(Copy::text('messages.workers.transport.update-the-worker-before-synchronizing-environments'));
        }
    }

    /**
     * Require the worker protocol for safely transferring fresh-install themes.
     *
     * @param  bool  $group  Require support for adding a seed to a worker-local group.
     * @return void
     */
    public function checkThemeSeedSupport(bool $group = false): void
    {
        $data = $this->request('GET', '/v1/worker', timeout: 5)->json();
        if (! is_array($data) || ($data['service'] ?? null) !== 'aeris-worker' || ($data['api_version'] ?? null) !== '1'
            || ($data['distributed_sync_supported'] ?? null) !== true || ($data['theme_seed_supported'] ?? null) !== true
            || ($group && ($data['theme_seed_group_supported'] ?? null) !== true)) {
            throw new RuntimeException(Copy::text('messages.workers.transport.update-the-worker-before-provisioning-from-a-remote-theme'));
        }
    }

    /**
     * Acquire, cancel, or release one worker's distributed synchronization fence.
     *
     * @param  string  $slug  Local endpoint identifier.
     * @param  array<string, mixed>  $fence  Immutable approved operation identity and selection.
     * @param  string  $action  Fence, cancel, or release.
     * @param  bool  $inspected  Explicit inspection confirmation for a failed release.
     * @return array<string, mixed> Confirmed worker fence status.
     */
    public function distributedSyncFence(string $slug, array $fence, string $action, bool $inspected = false): array
    {
        $id = $this->validateDistributedSyncFence($slug, $fence);
        if (! in_array($action, ['fence', 'cancel', 'release'], true)) {
            throw new RuntimeException(Copy::text('messages.workers.transport.invalid-sync-operation-identifier'));
        }
        $payload = $action === 'release' ? ['fence' => $fence, 'inspected' => $inspected] : $fence;
        $result = $this->request('POST', '/v1/sites/'.$slug.'/distributed-sync/'.$action, $payload, 45)->json();
        if (! is_array($result) || ($result['operation_id'] ?? null) !== $id
            || ! in_array($result['state'] ?? null, ['held', 'released', 'inspection_required'], true)
            || ! is_string($result['safety_backup_id'] ?? null)
            || ! is_bool($result['safety_backup_missing'] ?? null)
            || ($result['safety_backup_id'] !== '' && (! Str::isUuid($result['safety_backup_id'])
                || strtolower($result['safety_backup_id']) !== $result['safety_backup_id']))
            || ($fence['role'] === 'source' && ($result['safety_backup_id'] !== '' || $result['safety_backup_missing']))
            || ($fence['role'] === 'destination' && $result['safety_backup_id'] === '' && ! $result['safety_backup_missing'])
            || ($action === 'release' && $result['state'] !== 'released')) {
            throw new RuntimeException(Copy::text('messages.workers.transport.the-worker-returned-an-invalid-sync-operation'));
        }

        return $result;
    }

    /**
     * Inspect or start the original worker-side selective transfer without replaying it.
     *
     * @param  string  $slug  Local endpoint identifier.
     * @param  array<string, mixed>  $fence  Immutable approved operation identity and selection.
     * @param  string  $action  Status, export, seed-export, or import.
     * @return array<string, mixed> Validated worker progress and bundle receipt.
     */
    public function distributedSyncProgress(string $slug, array $fence, string $action): array
    {
        $id = $this->validateDistributedSyncFence($slug, $fence);
        if (! in_array($action, ['status', 'export', 'seed-export', 'import'], true)) {
            throw new RuntimeException(Copy::text('messages.workers.transport.invalid-sync-operation-identifier'));
        }
        $result = $this->request('POST', '/v1/sites/'.$slug.'/distributed-sync/'.$action, $fence, 45)->json();
        if (! is_array($result) || ($result['operation_id'] ?? null) !== $id
            || ! in_array($result['state'] ?? null, ['running', 'succeeded', 'failed'], true)
            || ! is_string($result['phase'] ?? null) || $result['phase'] === ''
            || ! is_int($result['size'] ?? null) || $result['size'] < 0 || $result['size'] > 10 * 1024 * 1024 * 1024
            || ! is_bool($result['cancel_requested'] ?? null) || ! is_bool($result['resolved'] ?? null)
            || ! array_key_exists('error', $result) || ($result['error'] !== null && (! is_string($result['error']) || strlen($result['error']) > 4096))
            || ($result['state'] === 'failed' && ! $result['resolved'] && blank($result['error']))
            || (in_array($result['phase'], ['exported', 'received', 'complete'], true)
                && ($result['size'] < 1 || ! is_string($result['sha256'] ?? null)
                    || ! preg_match('/\A[a-f0-9]{64}\z/', $result['sha256'])))) {
            throw new RuntimeException(Copy::text('messages.workers.transport.the-worker-returned-an-invalid-sync-operation'));
        }

        return $result;
    }

    /**
     * Start a destination safety backup under the held distributed fence.
     *
     * @param  string  $slug  Destination worker identifier.
     * @param  string  $backupId  Durable backup operation UUID.
     * @param  array<string, mixed>  $fence  Immutable approved operation identity and selection.
     * @return array<string, mixed> Validated backup operation status.
     */
    public function startDistributedSyncSafetyBackup(string $slug, string $backupId, array $fence): array
    {
        $this->validateDistributedSyncFence($slug, $fence);
        $this->validateBackupIdentity($slug, $backupId);
        $result = $this->request('POST', '/v1/sites/'.$slug.'/distributed-sync/safety-backup', [
            'fence' => $fence, 'backup_id' => $backupId,
        ], 45)->json();

        return $this->backupResult($slug, $backupId, $result);
    }

    /**
     * Download a fenced source bundle to private seekable staging.
     *
     * @param  string  $slug  Source worker identifier.
     * @param  string  $id  Approved synchronization UUID.
     * @param  resource  $destination  Writable private stream.
     * @param  callable|null  $check  Recheck operation authorization during transfer.
     * @return void
     */
    public function downloadDistributedSyncBundle(string $slug, string $id, $destination, ?callable $check = null): void
    {
        $this->validateBackupIdentity($slug, $id);
        if (! is_resource($destination)) {
            throw new RuntimeException(Copy::text('messages.workers.transport.a-writable-backup-destination-is-required'));
        }
        $options = ['sink' => $destination];
        if ($check !== null) {
            $options['progress'] = static function () use ($check): void {
                $check();
            };
        }
        $this->request('GET', '/v1/sites/'.$slug.'/distributed-sync/'.$id.'/bundle', timeout: 900, requestOptions: $options);
    }

    /**
     * Upload a verified selective bundle to the fenced destination.
     *
     * @param  string  $slug  Destination worker identifier.
     * @param  string  $id  Approved synchronization UUID.
     * @param  resource  $source  Verified private archive stream.
     * @param  int  $size  Verified byte count.
     * @param  string  $sha256  Verified archive digest.
     * @param  callable|null  $check  Recheck operation authorization during transfer.
     * @return array<string, mixed> Confirmed destination receipt.
     */
    public function uploadDistributedSyncBundle(string $slug, string $id, $source, int $size, string $sha256, ?callable $check = null): array
    {
        $this->validateBackupIdentity($slug, $id);
        if (! is_resource($source) || $size < 1 || $size > 10 * 1024 * 1024 * 1024 || ! preg_match('/\A[a-f0-9]{64}\z/', $sha256)) {
            throw new RuntimeException(Copy::text('messages.workers.transport.invalid-restore-archive'));
        }
        $options = [
            'body' => $source, 'headers' => ['Content-Type' => 'application/gzip', 'Content-Length' => (string) $size,
                'X-Backup-Size' => (string) $size, 'X-Backup-SHA256' => $sha256],
        ];
        if ($check !== null) {
            $options['progress'] = static function () use ($check): void {
                $check();
            };
        }
        $result = $this->request('PUT', '/v1/sites/'.$slug.'/distributed-sync/'.$id.'/bundle', timeout: 900, requestOptions: $options)->json();
        if (! is_array($result) || ($result['operation_id'] ?? null) !== $id || ($result['phase'] ?? null) !== 'received'
            || ($result['size'] ?? null) !== $size || ($result['sha256'] ?? null) !== $sha256
            || ($result['state'] ?? null) !== 'running' || ($result['resolved'] ?? null) !== false
            || ($result['cancel_requested'] ?? null) !== false) {
            throw new RuntimeException(Copy::text('messages.workers.transport.the-worker-did-not-confirm-the-uploaded'));
        }

        return $result;
    }

    /**
     * Validate the durable identity used by all distributed synchronization requests.
     *
     * @param  string  $slug  Local worker identifier.
     * @param  array<string, mixed>  $fence  Approved endpoint and selection data.
     * @return string The validated operation UUID.
     */
    private function validateDistributedSyncFence(string $slug, array $fence): string
    {
        $id = $fence['operation_id'] ?? null;
        if (! is_string($id)) {
            throw new RuntimeException(Copy::text('messages.workers.transport.invalid-sync-operation-identifier'));
        }
        $this->validateBackupIdentity($slug, $id);
        if (! in_array($fence['role'] ?? null, ['source', 'destination'], true)
            || ! is_array($fence['selection'] ?? null)
            || ! is_string($fence['source_slug'] ?? null) || ! is_string($fence['destination_slug'] ?? null)) {
            throw new RuntimeException(Copy::text('messages.workers.transport.invalid-sync-operation-identifier'));
        }
        $this->validSlug($fence['source_slug']);
        $this->validSlug($fence['destination_slug']);
        if (($fence[$fence['role'].'_slug'] ?? null) !== $slug
            || ! in_array($fence['source'] ?? null, ['development', 'staging', 'production'], true)
            || ! in_array($fence['destination'] ?? null, ['development', 'staging', 'production'], true)
            || $fence['source'] === $fence['destination']) {
            throw new RuntimeException(Copy::text('messages.workers.transport.invalid-sync-operation-identifier'));
        }

        return $id;
    }

    /**
     * Read exact source table identifiers for the selective-sync chooser.
     *
     * @param  string  $slug  Confirmed source worker placement.
     * @return array<int, string> Available WordPress database table names.
     */
    public function databaseTables(string $slug): array
    {
        $this->validSlug($slug);
        $data = $this->request('GET', '/v1/sites/'.$slug.'/tables', timeout: 30)->json();
        if (! is_array($data) || ! is_array($data['tables'] ?? null) || ! array_is_list($data['tables']) || count($data['tables']) > 500) {
            throw new RuntimeException(Copy::text('messages.workers.transport.the-worker-returned-an-invalid-database-table-list'));
        }
        foreach ($data['tables'] as $table) {
            if (! is_string($table) || ! preg_match('/\A[A-Za-z0-9_]{1,64}\z/', $table)) {
                throw new RuntimeException(Copy::text('messages.workers.transport.the-worker-returned-an-invalid-database-table-name'));
            }
        }
        if (count(array_unique($data['tables'])) !== count($data['tables'])) {
            throw new RuntimeException(Copy::text('messages.workers.transport.the-worker-returned-duplicate-database-table-names'));
        }

        return $data['tables'];
    }

    /**
     * Inspect an existing operation or acknowledge an inspected failure.
     *
     * @param  string  $slug  The development root identifier.
     * @param  string  $id  The durable operation UUID.
     * @param  bool  $restore  Whether to acknowledge recovery without rerunning sync.
     * @return array<string, mixed> The public operation status.
     */
    public function environmentSyncStatus(string $slug, string $id, bool $restore = false): array
    {
        $this->validSlug($slug);
        if (! Str::isUuid($id)) {
            throw new RuntimeException(Copy::text('messages.workers.transport.invalid-sync-operation-identifier'));
        }
        $result = $this->request($restore ? 'POST' : 'GET', '/v1/sites/'.$slug.'/environment-sync/'.$id.($restore ? '/restore' : ''), timeout: $restore ? 90 : 15)->json();

        return $this->syncStatus($id, $result);
    }

    /**
     * Durably cancel an operation UUID, including a request not yet accepted.
     *
     * @param  string  $slug  The development root identifier.
     * @param  string  $id  The approved operation UUID.
     * @param  string  $source  The approved source environment.
     * @param  string  $destination  The approved destination environment.
     * @param  bool  $retainFence  Keep a failed native operation reserved for inspection.
     * @return array<string, mixed> The cancellation status.
     */
    public function cancelEnvironmentSync(string $slug, string $id, string $source, string $destination, bool $retainFence = false): array
    {
        $this->validSlug($slug);
        if (! Str::isUuid($id)) {
            throw new RuntimeException(Copy::text('messages.workers.transport.invalid-sync-operation-identifier'));
        }

        $data = ['source' => $source, 'destination' => $destination];
        if ($retainFence) {
            $capabilities = $this->request('GET', '/v1/worker', timeout: 5)->json();
            if (! is_array($capabilities) || ($capabilities['service'] ?? null) !== 'aeris-worker'
                || ($capabilities['api_version'] ?? null) !== '1'
                || ($capabilities['retained_sync_cancellation_supported'] ?? null) !== true) {
                throw new RuntimeException(Copy::text('messages.workers.transport.update-the-worker-before-synchronizing-environments'));
            }
            $data['retain_fence'] = true;
        }

        return $this->syncStatus($id, $this->request('POST', '/v1/sites/'.$slug.'/environment-sync/'.$id.'/cancel', $data, 90)->json());
    }

    /**
     * Reject success-shaped or mismatched asynchronous operation responses.
     *
     * @param  string  $id  The expected operation UUID.
     * @param  mixed  $result  The decoded response.
     * @return array<string, mixed> The validated public status.
     */
    private function syncStatus(string $id, mixed $result): array
    {
        if (! is_array($result) || ($result['operation_id'] ?? null) !== $id
            || ! in_array($result['state'] ?? null, ['queued', 'running', 'succeeded', 'failed'], true)
            || ! array_key_exists('error', $result)
            || ($result['error'] !== null && (! is_string($result['error']) || strlen($result['error']) > 4096))
            || ($result['state'] === 'failed' && blank($result['error']))) {
            throw new RuntimeException(Copy::text('messages.workers.transport.the-worker-returned-an-invalid-sync-operation'));
        }

        return array_intersect_key($result, array_flip(['operation_id', 'state', 'error']));
    }

    /**
     * Change WordPress URLs with optimistic concurrency and worker-side SQL backup.
     *
     * @param  string  $slug  The worker identifier.
     * @param  string  $expectedUrl  The current reserved URL.
     * @param  string  $newUrl  The confirmed new HTTPS origin.
     * @return array<string, mixed> The updated public site metadata.
     */
    public function changeAddress(string $slug, string $expectedUrl, string $newUrl): array
    {
        $this->validSlug($slug);
        $result = $this->site($this->request('POST', '/v1/sites/'.$slug.'/address', ['expected_url' => $expectedUrl, 'public_url' => $newUrl], 150)->json());
        if ($result['slug'] !== $slug || $result['url'] !== $newUrl || $result['status'] !== 'ready') {
            throw new RuntimeException(Copy::text('messages.workers.transport.the-worker-did-not-confirm-the-requested'));
        }

        return $result;
    }

    /**
     * Reject unsafe worker path identifiers before sending new management requests.
     *
     * @param  string  $slug  The worker identifier.
     * @return void
     */
    private function validSlug(string $slug): void
    {
        if (! preg_match('/\A[a-z0-9][a-z0-9_-]{0,40}\z/', $slug)) {
            throw new RuntimeException(Copy::text('messages.workers.transport.invalid-site-identifier'));
        }
    }

    /**
     * Stop only the connector associated with the expected deployment.
     *
     * @param  string|null  $tunnelId  The owned tunnel UUID.
     * @return void
     */
    public function stopConnector(?string $tunnelId): void
    {
        if ($tunnelId === null) {
            throw new RuntimeException(Copy::text('messages.workers.transport.resolve-the-tunnel-reservation-before-stopping-its'));
        }

        $status = $this->request('DELETE', '/v1/cloudflare/connector', ['tunnel_id' => $tunnelId])->json();
        if (! is_array($status) || ($status['running'] ?? null) !== false || ($status['tunnel_id'] ?? null) !== $tunnelId) {
            throw new RuntimeException(Copy::text('messages.workers.transport.the-worker-did-not-confirm-the-expected-managed-connector-has-stopped'));
        }
    }

    /**
     * Forget a disabled connector after its provider tunnel has been removed.
     *
     * @param  string  $tunnelId  The deleted owned tunnel UUID.
     * @return void
     */
    public function forgetConnector(string $tunnelId): void
    {
        $status = $this->request('POST', '/v1/cloudflare/connector', ['tunnel_id' => $tunnelId])->json();
        if (! is_array($status) || ($status['running'] ?? null) !== false || ($status['enabled'] ?? null) !== false
            || isset($status['tunnel_id'])) {
            throw new RuntimeException(Copy::text('messages.workers.transport.the-worker-did-not-confirm-removal-of'));
        }
    }

    /**
     * Release a site's port-reuse guard only after managed DNS and ingress removal.
     *
     * @param  string  $slug  The immutable worker identifier.
     * @param  string  $hostname  The exact removed public hostname.
     * @return void
     */
    public function releaseManagedIngress(string $slug, string $hostname): void
    {
        if (! preg_match('/\A[a-z0-9][a-z0-9_-]{0,40}\z/', $slug)) {
            throw new RuntimeException(Copy::text('messages.workers.transport.invalid-site-identifier'));
        }
        $result = $this->request('DELETE', '/v1/sites/'.$slug.'/ingress', ['hostname' => $hostname, 'confirmed_removed' => true])->json();
        if (! is_array($result) || ($result['status'] ?? null) !== 'released') {
            throw new RuntimeException(Copy::text('messages.workers.transport.the-worker-did-not-confirm-release-of'));
        }
    }

    /**
     * Start or inspect an idempotent worker backup.
     *
     * @param  string  $slug  Confirmed worker site identifier.
     * @param  string  $id  Backup operation UUID.
     * @param  bool  $start  Whether to submit the operation.
     * @param  bool  $keepStopped  Keep migration sources paused after their snapshot.
     * @return array<string, mixed> Validated worker status.
     */
    public function backupStatus(string $slug, string $id, bool $start = false, bool $keepStopped = false): array
    {
        $this->validateBackupIdentity($slug, $id);
        $data = $this->request($start ? 'POST' : 'GET', '/v1/sites/'.$slug.'/backups'.($start ? '' : '/'.$id),
            $start ? ['operation_id' => $id, 'keep_stopped' => $keepStopped] : [], 15)->json();

        return $this->backupResult($slug, $id, $data);
    }

    /**
     * Validate one worker backup response against its immutable identity.
     *
     * @param  string  $slug  Expected worker site identifier.
     * @param  string  $id  Expected backup operation UUID.
     * @param  mixed  $data  Decoded worker response.
     * @return array<string, mixed> Validated backup operation status.
     */
    private function backupResult(string $slug, string $id, mixed $data): array
    {
        if (! is_array($data) || ($data['operation_id'] ?? null) !== $id || ($data['site_slug'] ?? null) !== $slug
            || ! in_array($data['state'] ?? null, ['queued', 'running', 'succeeded', 'failed', 'deleted'], true)
            || ! is_string($data['phase'] ?? null) || ! is_int($data['size'] ?? null)
            || $data['size'] < 0 || ! array_key_exists('error', $data)
            || ($data['error'] !== null && ! is_string($data['error']))
            || ($data['state'] === 'succeeded' && ($data['size'] < 1 || ! is_string($data['sha256'] ?? null)
                || ! preg_match('/\A[a-f0-9]{64}\z/', $data['sha256'])))) {
            throw new RuntimeException(Copy::text('messages.workers.transport.the-worker-returned-invalid-backup-status'));
        }

        return $data;
    }

    /**
     * Upload verified archive bytes to private worker staging.
     *
     * @param  string  $id  Restore operation UUID.
     * @param  resource  $source  Private archive stream.
     * @param  int  $size  Verified byte count.
     * @param  string  $sha256  Verified digest.
     * @param  callable|null  $check  Recheck operation authorization during upload.
     * @return void
     */
    public function uploadRestore(string $id, $source, int $size, string $sha256, ?callable $check = null): void
    {
        $this->validateBackupIdentity('restore', $id);
        if (! is_resource($source) || $size < 1 || ! preg_match('/\A[a-f0-9]{64}\z/', $sha256)) {
            throw new RuntimeException(Copy::text('messages.workers.transport.invalid-restore-archive'));
        }
        $options = [
            'body' => $source, 'headers' => ['Content-Type' => 'application/gzip', 'Content-Length' => (string) $size,
                'X-Backup-Size' => (string) $size, 'X-Backup-SHA256' => $sha256],
        ];
        if ($check !== null) {
            $options['progress'] = static function () use ($check): void {
                $check();
            };
        }
        $data = $this->request('PUT', '/v1/restores/'.$id.'/bundle', timeout: 900, requestOptions: $options)->json();
        if (! is_array($data) || ($data['operation_id'] ?? null) !== $id
            || ($data['size'] ?? null) !== $size || ($data['sha256'] ?? null) !== $sha256) {
            throw new RuntimeException(Copy::text('messages.workers.transport.the-worker-did-not-confirm-the-uploaded'));
        }
    }

    /**
     * Fence a seed upload and observe whether an earlier request is still draining.
     *
     * @param  string  $id  Approved seed operation UUID.
     * @param  int  $size  Approved archive size.
     * @param  string  $sha256  Approved archive digest.
     * @return bool Whether a previously started upload is still active.
     */
    public function cancelThemeSeedUpload(string $id, int $size, string $sha256): bool
    {
        $this->validateBackupIdentity('restore', $id);
        if ($size < 1 || $size > 10 * 1024 * 1024 * 1024 || ! preg_match('/\A[a-f0-9]{64}\z/', $sha256)) {
            throw new RuntimeException(Copy::text('messages.workers.transport.invalid-restore-archive'));
        }
        $data = $this->request('POST', '/v1/restores/'.$id.'/seed-cancel', [
            'operation_id' => $id, 'size' => $size, 'sha256' => $sha256,
        ], 45)->json();
        if (! is_array($data) || ($data['operation_id'] ?? null) !== $id || ! is_bool($data['active'] ?? null)) {
            throw new RuntimeException(Copy::text('messages.workers.transport.the-worker-returned-an-invalid-sync-operation'));
        }

        return $data['active'];
    }

    /**
     * Start or poll one idempotent restoration without replaying a completed import.
     *
     * @param  string  $slug  Destination worker identity.
     * @param  string  $id  Restore operation UUID.
     * @param  int  $size  Verified archive size.
     * @param  string  $sha256  Verified archive digest.
     * @param  array<string, mixed>|null  $create  New destination infrastructure, never source credentials.
     * @param  array{site_slug: string, environment: string}|null  $externalSource  Approved source identity.
     * @return array<string, mixed> Validated worker progress.
     */
    public function restoreStatus(string $slug, string $id, int $size, string $sha256, ?array $create = null, ?array $externalSource = null): array
    {
        $this->validateBackupIdentity($slug, $id);
        $payload = ['operation_id' => $id, 'size' => $size, 'sha256' => $sha256];
        if ($create !== null) {
            $payload['create'] = $create;
        }
        if ($externalSource !== null) {
            $payload['external_source'] = $externalSource;
        }
        $data = $this->request('POST', '/v1/sites/'.$slug.'/restores', $payload, 15)->json();

        return $this->restoreResult($slug, $id, $data);
    }

    /**
     * Submit a demo restore once; reconcile ambiguous outcomes with inspectRestore.
     *
     * @param  string  $slug  Destination worker identity.
     * @param  string  $id  Restore operation UUID.
     * @param  int  $size  Verified archive size.
     * @param  string  $sha256  Verified archive digest.
     * @param  array<string, mixed>  $create  Standalone development destination.
     * @param  array{site_slug: string, environment: string}  $externalSource  Approved source identity.
     * @param  array{lifetime_seconds: int, reset_tables: array<string>}  $options  Demo lifetime and tables.
     * @param  array{username: string, email: string, password: string}  $administrator  Private administrator credentials.
     * @return array<string, mixed> Validated worker progress.
     */
    public function startDemoRestore(string $slug, string $id, int $size, string $sha256, array $create, array $externalSource, array $options, #[\SensitiveParameter] array $administrator): array
    {
        $this->validateBackupIdentity($slug, $id);
        if ($size < 1 || $size > 10 * 1024 * 1024 * 1024 || ! preg_match('/\A[a-f0-9]{64}\z/', $sha256)) {
            throw new RuntimeException(Copy::text('messages.workers.transport.invalid-restore-archive'));
        }
        $this->checkDemoRestoreSupport();
        $data = $this->request('POST', '/v1/sites/'.$slug.'/demo-restores', [
            'restore' => ['operation_id' => $id, 'size' => $size, 'sha256' => $sha256, 'create' => $create, 'external_source' => $externalSource],
            'options' => $options, 'administrator' => $administrator,
        ], 15)->json();
        $status = $this->restoreResult($slug, $id, $data);

        return array_intersect_key($status, array_flip(['operation_id', 'site_slug', 'state', 'phase', 'error']));
    }

    /**
     * Require worker support for standalone temporary demo restores.
     *
     * @return void
     */
    public function checkDemoRestoreSupport(): void
    {
        $data = $this->request('GET', '/v1/worker', timeout: 5)->json();
        if (! is_array($data) || ($data['service'] ?? null) !== 'aeris-worker' || ($data['api_version'] ?? null) !== '1'
            || ($data['demo_restore_supported'] ?? null) !== true) {
            throw new RuntimeException(Copy::text('messages.workers.transport.update-the-worker-before-restoring-or-moving'));
        }
    }

    /**
     * Inspect an operation without starting or repeating a restore.
     *
     * @param  string  $slug  Destination worker identity.
     * @param  string  $id  Original operation UUID.
     * @return array<string, mixed>|null Settled or active status, or confirmed absence.
     */
    public function inspectRestore(string $slug, string $id): ?array
    {
        $this->validateBackupIdentity($slug, $id);
        try {
            $data = $this->request('GET', '/v1/sites/'.$slug.'/restores/'.$id, timeout: 15)->json();
        } catch (RuntimeException $exception) {
            if ($exception->getCode() !== 404) {
                throw $exception;
            }

            return null;
        }

        return $this->restoreResult($slug, $id, $data);
    }

    /**
     * Validate restore progress consistently for mutation and inspection responses.
     *
     * @param  string  $slug  Expected destination identity.
     * @param  string  $id  Expected operation UUID.
     * @param  mixed  $data  Worker response.
     * @return array<string, mixed> Validated progress.
     */
    private function restoreResult(string $slug, string $id, mixed $data): array
    {
        if (! is_array($data) || ($data['operation_id'] ?? null) !== $id || ($data['site_slug'] ?? null) !== $slug
            || ! in_array($data['state'] ?? null, ['queued', 'running', 'succeeded', 'failed'], true)
            || ! is_string($data['phase'] ?? null) || ! array_key_exists('error', $data)
            || ($data['error'] !== null && ! is_string($data['error']))) {
            throw new RuntimeException(Copy::text('messages.workers.transport.the-worker-returned-invalid-restoration-status'));
        }

        return $data;
    }

    /**
     * Remove only a settled worker-side restore upload.
     *
     * @param  string  $id  Restore operation UUID.
     * @return void
     */
    public function deleteRestoreUpload(string $id): void
    {
        $this->validateBackupIdentity('restore', $id);
        $this->request('DELETE', '/v1/restores/'.$id.'/bundle');
    }

    /**
     * Reject older destinations before taking safety backups or pausing migration sources.
     *
     * @param  bool  $pausedBackups  Require support for migration snapshots that stay paused.
     * @param  bool  $externalSource  Require explicit external source validation.
     * @return void
     */
    public function checkRecoverySupport(bool $pausedBackups = false, bool $externalSource = false): void
    {
        $data = $this->request('GET', '/v1/worker', timeout: 5)->json();
        if (! is_array($data) || ($data['service'] ?? null) !== 'aeris-worker' || ($data['api_version'] ?? null) !== '1'
            || ($data[$pausedBackups ? 'backup_keep_stopped_supported' : 'restores_supported'] ?? null) !== true
            || ($externalSource && ($data['external_restore_supported'] ?? null) !== true)) {
            throw new RuntimeException(Copy::text('messages.workers.transport.update-the-worker-before-restoring-or-moving'));
        }
    }

    /**
     * Discover whether the worker can renew and consume capacity holds during restores.
     *
     * @return bool Whether both required capabilities are advertised.
     */
    public function supportsRestoreResourceHolds(): bool
    {
        $data = $this->request('GET', '/v1/worker', timeout: 5)->json();
        if (! is_array($data) || ($data['service'] ?? null) !== 'aeris-worker' || ($data['api_version'] ?? null) !== '1') {
            throw new RuntimeException('The worker returned invalid recovery capabilities.');
        }
        foreach (['restore_resource_holds_supported', 'resource_hold_renewal_supported'] as $field) {
            if (array_key_exists($field, $data) && ! is_bool($data[$field])) {
                throw new RuntimeException('The worker returned invalid recovery capabilities.');
            }
        }

        return ($data['restore_resource_holds_supported'] ?? false) && ($data['resource_hold_renewal_supported'] ?? false);
    }

    /**
     * Stream a completed bundle to a private file without loading it into memory.
     *
     * @param  string  $slug  Confirmed worker site identifier.
     * @param  string  $id  Backup operation UUID.
     * @param  resource  $destination  Writable private stream.
     * @return void
     */
    public function downloadBackup(string $slug, string $id, $destination, ?callable $check = null): void
    {
        $this->validateBackupIdentity($slug, $id);
        if (! is_resource($destination)) {
            throw new RuntimeException(Copy::text('messages.workers.transport.a-writable-backup-destination-is-required'));
        }
        $options = ['sink' => $destination];
        if ($check !== null) {
            $options['progress'] = static function () use ($check): void {
                $check();
            };
        }
        $this->request('GET', '/v1/sites/'.$slug.'/backups/'.$id.'/bundle', timeout: 900, requestOptions: $options);
    }

    /**
     * Delete a transferred worker-side temporary backup.
     *
     * @param  string  $slug  Confirmed worker site identifier.
     * @param  string  $id  Backup operation UUID.
     * @return void
     */
    public function deleteWorkerBackup(string $slug, string $id): void
    {
        $this->validateBackupIdentity($slug, $id);
        $this->request('DELETE', '/v1/sites/'.$slug.'/backups/'.$id);
    }

    /**
     * Validate worker path components before sending backup requests.
     *
     * @param  string  $slug  Worker site identifier.
     * @param  string  $id  Backup operation UUID.
     * @return void
     */
    private function validateBackupIdentity(string $slug, string $id): void
    {
        if (! preg_match('/\A[a-z0-9][a-z0-9_-]{0,40}\z/', $slug) || ! Str::isUuid($id) || strtolower($id) !== $id) {
            throw new RuntimeException(Copy::text('messages.workers.transport.invalid-backup-identity'));
        }
    }

    /**
     * Send an authenticated request to the configured worker.
     *
     * @param  array<string, mixed>  $data
     * @param  string  $method
     * @param  string  $path
     * @param  int  $timeout
     * @param  bool  $allowWordPressUserErrors  Return administrator validation and duplicate-account responses.
     * @param  array<string, mixed>  $requestOptions  Additional HTTP client options.
     * @return Response
     */
    private function request(string $method, string $path, #[\SensitiveParameter] array $data = [], int $timeout = 10, bool $allowWordPressUserErrors = false, array $requestOptions = []): Response
    {
        if ($method !== 'GET' && $this->mutationsPaused()) {
            throw OperationFailure::because(Problem::WorkerConfiguration, Copy::text('pages.workers.show.identity.paused'));
        }
        $url = $this->url;
        $token = $this->token;
        if (! self::validUrl($url)) {
            throw OperationFailure::because(Problem::WorkerConfiguration, Copy::text('messages.workers.transport.set-an-https-worker-url-without-credentials'));
        }
        if (strlen($token) < 32 || preg_match('/\s/', $token)) {
            throw OperationFailure::because(Problem::WorkerConfiguration, Copy::text('messages.workers.transport.set-the-worker-token-to-at-least'));
        }
        $files = null;
        $started = hrtime(true);
        $status = null;
        try {
            $options = ['verify' => true];
            if ($this->tlsIdentity !== null) {
                $files = new WorkerPrivateFiles;
                foreach (['ca_cert' => 'verify', 'client_cert' => 'cert', 'client_key' => 'ssl_key'] as $setting => $option) {
                    if (! is_string($this->tlsIdentity[$setting] ?? null) || $this->tlsIdentity[$setting] === '') {
                        throw OperationFailure::because(Problem::WorkerConfiguration, Copy::text('messages.workers.transport.the-worker-tls-identity-is-incomplete'));
                    }
                    $options[$option] = $files->write($setting.'.pem', $this->tlsIdentity[$setting]);
                }
            }
            $request = Http::acceptJson()->withToken($token)->withOptions(array_merge($options, $requestOptions))->timeout($timeout)->withoutRedirecting();
            if (isset($requestOptions['body'])) {
                $request->withBody($requestOptions['body'], 'application/gzip');
            }
            $response = match ($method) {
                'GET' => $request->get(rtrim($url, '/').$path),
                'POST' => $request->post(rtrim($url, '/').$path, $data),
                'PUT' => $request->put(rtrim($url, '/').$path, $data),
                'DELETE' => $request->delete(rtrim($url, '/').$path, $data),
                default => throw new RuntimeException(Copy::text('messages.workers.transport.unsupported-worker-request-method')),
            };
            $status = $response->status();
        } catch (ConnectionException) {
            throw OperationFailure::because(Problem::WorkerUnreachable, Copy::text('messages.workers.transport.could-not-connect-to-the-worker-or'),
                $method.' '.$path);
        } finally {
            $files?->clean();
            try {
                OperationTelemetry::rpc($method, $path, $this->connectionId, $status, (int) ((hrtime(true) - $started) / 1_000_000));
            } catch (\Throwable) {
                error_log('Aeris worker telemetry could not be recorded.');
            }
        }
        if (! $response->successful()) {
            if ($method === 'GET' && $path === '/v1/worker/usage') {
                $message = match ($response->status()) {
                    501 => 'usage-unsupported',
                    429 => 'usage-busy',
                    default => 'usage-failed',
                };
                throw new RuntimeException(Copy::text('pages.workers.show.'.$message));
            }
            if ($method === 'POST' && $path === '/v1/worker/updates'
                && in_array($response->status(), [400, 401, 403, 404, 409, 422, 429], true)
                && ! in_array($response->json('state'), ['accepted', 'running', 'succeeded'], true)) {
                throw new WorkerUpdateRejected('Worker rejected this update request (HTTP '.$response->status().'). Refresh status and check the version, permissions and worker prerequisites before retrying.');
            }
            if ($response->status() === 409) {
                if ($response->json('error') === 'insufficient_resources'
                    && (($method === 'POST' && preg_match('#\A/v1/sites/[a-z0-9][a-z0-9_-]{0,40}/start\z#', $path))
                        || ($method === 'PUT' && preg_match('#\A/v1/sites/[a-z0-9][a-z0-9_-]{0,40}/resources\z#', $path)))) {
                    throw new WorkerCapacityRejected(Copy::text('forms.sites.resource-plan.resize-capacity'), 409,
                        Copy::text('forms.sites.resource-plan.resize-capacity'));
                }
                if ($allowWordPressUserErrors && $response->json('error') === 'wordpress_user_exists') {
                    return $response;
                }
                throw new WorkerRejected(Copy::text('messages.workers.transport.the-worker-cannot-perform-this-operation-because'), 409,
                    WorkerRejected::reasonFrom($response->body()));
            }
            if ($response->status() === 400) {
                if ($allowWordPressUserErrors) {
                    return $response;
                }
                throw new WorkerRejected(Copy::text('messages.workers.transport.the-worker-rejected-the-site-details'), 400,
                    WorkerRejected::reasonFrom($response->body()));
            }
            if ($response->status() === 404) {
                throw new WorkerRejected(Copy::text('messages.workers.transport.the-worker-could-not-find-this-site'), 404,
                    Copy::text('messages.workers.transport.the-worker-could-not-find-this-site'));
            }
            if ($response->serverError()) {
                throw OperationFailure::because(Problem::WorkerFailed, Copy::text('messages.workers.transport.the-worker-operation-failed-inspect-the-worker'),
                    $method.' '.$path.': HTTP '.$response->status().' '.(WorkerRejected::reasonFrom($response->body()) ?? ''));
            }
            throw OperationFailure::because(Problem::WorkerConfiguration, Copy::text('messages.workers.transport.worker-authentication-failed-or-the-worker-returned'),
                $method.' '.$path.': HTTP '.$response->status());
        }

        return $response;
    }

    /**
     * Validate the public site representation returned by a worker.
     *
     * @param  mixed  $value
     * @return array{slug: string, title: string, port: int, url: string, status: string, error: ?string}
     */
    private function site(mixed $value): array
    {
        if (! is_array($value) ||
            ! is_string($value['slug'] ?? null) || ! preg_match('/^[a-z0-9][a-z0-9_-]{0,40}$/D', $value['slug']) ||
            ! is_string($value['title'] ?? null) || ! is_int($value['port'] ?? null) ||
            $value['port'] < 1024 || $value['port'] > 65535 ||
            ! SiteUrl::valid($value['url'] ?? null, $value['port']) ||
            ! in_array($value['status'] ?? null, ['provisioning', 'operating', 'ready', 'failed', 'stopped', 'removed', 'purging', 'purge_failed'], true) ||
            (isset($value['error']) && ! is_string($value['error']))) {
            throw new RuntimeException(Copy::text('messages.workers.transport.the-worker-returned-invalid-site-data'));
        }
        foreach (['theme_slug', 'source_site_slug'] as $field) {
            if (array_key_exists($field, $value) && (! is_string($value[$field]) || ! preg_match('/\A[a-z0-9][a-z0-9_-]{0,40}\z/', $value[$field]))) {
                throw new RuntimeException(Copy::text('messages.workers.transport.the-worker-returned-invalid-environment-identity'));
            }
        }
        if (array_key_exists('application', $value) && ! app(ApplicationRegistry::class)->has($value['application'])) {
            throw new RuntimeException(Copy::text('messages.workers.transport.the-worker-returned-invalid-site-data'));
        }
        if (array_key_exists('environment', $value) && ! in_array($value['environment'], ['development', 'staging', 'production'], true)) {
            throw new RuntimeException(Copy::text('messages.workers.transport.the-worker-returned-an-invalid-environment-name'));
        }
        if (array_key_exists('size_id', $value) && (! is_string($value['size_id'])
            || ! preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $value['size_id']))) {
            throw new RuntimeException('The worker returned an invalid hosting size identity.');
        }
        if (array_key_exists('resources', $value) && ! ResourceAllocations::valid($value['resources'], $value['environment'] ?? 'development')) {
            throw new RuntimeException('The worker returned invalid resource limits.');
        }
        if (array_key_exists('reserved_resources', $value)) {
            if (! is_array($value['reserved_resources'])) {
                throw new RuntimeException('The worker returned an invalid environment reservation.');
            }
            foreach (['cpu_millis', 'memory_mb', 'disk_mb'] as $unit) {
                if (! is_int($value['reserved_resources'][$unit] ?? null) || $value['reserved_resources'][$unit] < 0) {
                    throw new RuntimeException('The worker returned an invalid environment reservation.');
                }
            }
            if (array_key_exists('resource_overhead', $value)) {
                if (! is_array($value['resource_overhead']) || count($value['resource_overhead']) !== 2) {
                    throw new RuntimeException('The worker returned invalid environment resource overhead.');
                }
                foreach (['cpu_millis' => 1000000, 'memory_mb' => 1048576] as $unit => $maximum) {
                    if (! is_int($value['resource_overhead'][$unit] ?? null)
                        || $value['resource_overhead'][$unit] < 0 || $value['resource_overhead'][$unit] > $maximum) {
                        throw new RuntimeException('The worker returned invalid environment resource overhead.');
                    }
                }
            }
        }
        if (array_key_exists('uptime', $value)) {
            $value['uptime'] = $this->uptime($value['uptime']);
        }
        if (array_key_exists('runtime_reference', $value) || array_key_exists('runtime_version', $value) || array_key_exists('mariadb_series', $value)) {
            if (! is_string($value['runtime_reference'] ?? null)
                || ! preg_match('#\Aghcr\.io/mirror-and-mountain/aeris-worker-release@sha256:[a-f0-9]{64}\z#', $value['runtime_reference'])
                || ! is_string($value['runtime_version'] ?? null) || ! WorkerVersion::valid($value['runtime_version'])
                || ! is_string($value['mariadb_series'] ?? null) || ! preg_match('/\A[1-9][0-9]*\.(0|[1-9][0-9]*)\z/', $value['mariadb_series'])) {
                throw new RuntimeException(Copy::text('messages.workers.runtime.invalid-metadata'));
            }
        }
        if (array_key_exists('is_demo', $value) || array_key_exists('demo_provision_by', $value) || array_key_exists('demo_expires_at', $value)) {
            if (($value['is_demo'] ?? null) !== true || ! isset($value['demo_provision_by'])) {
                throw new RuntimeException(Copy::text('messages.workers.transport.the-worker-returned-invalid-site-data'));
            }
            foreach (['demo_provision_by', 'demo_expires_at'] as $field) {
                if (! array_key_exists($field, $value)) {
                    continue;
                }
                if (! is_string($value[$field]) || ! preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,9})?(?:Z|[+-]\d{2}:\d{2})\z/', $value[$field])) {
                    throw new RuntimeException(Copy::text('messages.workers.transport.the-worker-returned-invalid-site-data'));
                }
                try {
                    new \DateTimeImmutable($value[$field]);
                    $errors = \DateTimeImmutable::getLastErrors();
                } catch (\Exception) {
                    throw new RuntimeException(Copy::text('messages.workers.transport.the-worker-returned-invalid-site-data'));
                }
                if ($errors !== false && ($errors['warning_count'] !== 0 || $errors['error_count'] !== 0)) {
                    throw new RuntimeException(Copy::text('messages.workers.transport.the-worker-returned-invalid-site-data'));
                }
            }
        }

        if (array_key_exists('analytics', $value) && (! is_array($value['analytics'])
            || ! is_string($value['analytics']['script_url'] ?? null) || strlen($value['analytics']['script_url']) > 512
            || ! is_string($value['analytics']['website_id'] ?? null) || strlen($value['analytics']['website_id']) > 64)) {
            throw new RuntimeException(Copy::text('messages.workers.transport.the-worker-returned-invalid-site-data'));
        }

        return [
            'slug' => $value['slug'],
            'title' => $value['title'],
            'port' => $value['port'],
            'url' => $value['url'],
            'status' => $value['status'],
            'error' => $value['error'] ?? null,
        ] + array_intersect_key($value, array_flip(['application', 'theme_slug', 'source_site_slug', 'environment', 'size_id', 'resources',
            'reserved_resources', 'resource_overhead', 'uptime', 'is_demo', 'demo_provision_by', 'demo_expires_at',
            'runtime_reference', 'runtime_version', 'mariadb_series', 'analytics']));
    }
}
