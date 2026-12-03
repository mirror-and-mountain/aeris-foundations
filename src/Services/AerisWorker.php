<?php

namespace MM\Aeris\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use MM\Aeris\Exceptions\WorkerUpdateRejected;
use MM\Aeris\Models\WorkerConnection;
use MM\Aeris\Support\SiteUrl;
use RuntimeException;

class AerisWorker
{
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
     * @return self
     */
    public static function forConnection(WorkerConnection $connection): self
    {
        return new self($connection->url, $connection->token, $connection->tls_identity);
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
     * @return array{version: ?string, updates_supported: bool, updates_unavailable_reason: ?string}
     */
    public function identity(): array
    {
        $response = $this->request('GET', '/v1/worker', timeout: 5);
        if ($response->json('service') !== 'aeris-worker' || $response->json('api_version') !== '1') {
            throw new RuntimeException('Worker authentication failed or the worker returned an unexpected response.');
        }
        $version = $response->json('version');
        $supported = $response->json('updates_supported') === true;
        $reason = $response->json('updates_unavailable_reason');
        if (! is_string($reason) || trim($reason) === '') {
            $reason = 'This worker does not advertise remote update support. Check its installed version and service prerequisites.';
        } elseif (mb_strlen($reason) > 300 || preg_match('/[\x00-\x1f\x7f]/', $reason)) {
            $reason = 'The worker supplied an invalid update-support explanation. Inspect its service configuration and logs.';
        }

        return ['version' => is_string($version) && WorkerVersion::valid($version) ? $version : null,
            'updates_supported' => $supported, 'updates_unavailable_reason' => $supported ? null : trim($reason)];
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
            throw new RuntimeException('The worker returned an invalid update status.');
        }

        return ['state' => $data['state'], 'version' => $data['version'],
            'error' => $data['error'] !== null ? 'The worker reported an update error. Inspect its local logs.' : null];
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
            throw new RuntimeException('Invalid worker update version.');
        }
        $response = $this->request('POST', '/v1/worker/updates', ['version' => $version], 5);
        if ($response->status() !== 202 || $response->json('state') !== 'accepted' || $response->json('version') !== $version) {
            throw new RuntimeException('The worker did not confirm acceptance of the requested version.');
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
            throw new RuntimeException('The worker returned an invalid site list.');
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
            throw new RuntimeException('Invalid site identifier.');
        }
        $site = $this->site($this->request('GET', '/v1/sites/'.$slug)->json());
        if ($site['slug'] !== $slug) {
            throw new RuntimeException('The worker returned an unexpected site.');
        }

        return $site;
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
            throw new RuntimeException('Invalid site identifier.');
        }
        $site = $this->site($this->request('POST', '/v1/sites/'.$slug.'/refresh-wordpress', timeout: 15)->json());
        if ($site['slug'] !== $slug || $site['status'] !== 'ready'
            || trim($site['title']) === '' || strlen($site['title']) > 160 || strpbrk($site['title'], "\r\n") !== false) {
            throw new RuntimeException('The worker returned invalid WordPress site details.');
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
            throw new RuntimeException('WordPress did not accept the username or email address. Check the details and try again.', 400);
        }
        if ($response->status() === 409) {
            throw new RuntimeException('That username or email is already in use in this environment. Existing accounts were not changed.', 409);
        }
        if ($response->status() !== 201 || $response->json('status') !== 'created') {
            throw new RuntimeException('The administrator could not be confirmed. Check WordPress before trying again.');
        }
    }

    /**
     * Request creation of a development site.
     *
     * @param  string  $method  The HTTP operation.
     * @param  string  $path  The worker API path.
     * @param  array<string, mixed>  $data  Request data, which may contain private credentials.
     * @param  int  $timeout  The request deadline in seconds.
     * @return Response The successful worker response.
     * @return array{slug: string, title: string, port: int, url: string, status: string, error: ?string}
     */
    public function createSite(array $data): array
    {
        $response = $this->request('POST', '/v1/sites', $data);
        if ($response->status() !== 202) {
            throw new RuntimeException('The worker returned an unexpected creation response.');
        }

        $site = $this->site($response->json());
        if ($site['slug'] !== $data['slug']) {
            throw new RuntimeException('The worker returned an unexpected site.');
        }
        $expectedPort = empty($data['auto_port']) ? $data['port'] : $site['port'];
        $expectedUrl = $data['public_url'] ?? ('http://localhost:'.$expectedPort);
        if ($site['url'] !== $expectedUrl || (empty($data['auto_port']) && $site['port'] !== $data['port'])) {
            throw new RuntimeException('The worker returned an unexpected site URL.');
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
            throw new RuntimeException('Invalid site lifecycle request.');
        }
        $site = $this->site($this->request('POST', '/v1/sites/'.$slug.'/'.$action, timeout: 150)->json());
        if ($site['slug'] !== $slug) {
            throw new RuntimeException('The worker returned an unexpected site.');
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
            throw new RuntimeException('Site deletion confirmation does not match.');
        }
        $response = $this->request('DELETE', '/v1/sites/'.$slug, ['confirmation' => $confirmation], 150);
        if ($response->json('status') !== 'deleted') {
            throw new RuntimeException('The worker returned an unexpected deletion response; check the worker before retrying.');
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
            throw new RuntimeException('The worker returned an invalid managed connector status.');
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
            throw new RuntimeException('The worker did not confirm the expected managed connector is running.');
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
            throw new RuntimeException('The worker returned invalid SSH connection details.');
        }

        return $result;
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
            throw new RuntimeException('The worker did not confirm SSH is disabled.');
        }
    }

    /**
     * Install a dedicated portal public key without replacing human or group keys.
     *
     * @param  string  $slug  The immutable worker identifier.
     * @param  string  $publicKey  The portal's public Ed25519 key.
     * @param  bool  $enable  Explicitly enable SSH, or preserve its current state.
     * @return array<string, mixed> The confirmed public identity and SSH status.
     */
    public function configureSshAutomation(string $slug, string $publicKey, bool $enable): array
    {
        $this->validSlug($slug);
        $result = $this->request('PUT', '/v1/sites/'.$slug.'/ssh/automation', ['public_key' => $publicKey, 'enable' => $enable], $enable ? 150 : 45)->json();
        if (! is_array($result) || ! is_bool($result['enabled'] ?? null)
            || ! is_string($result['automation_fingerprint'] ?? null)
            || ! preg_match('/\ASHA256:[A-Za-z0-9+\/]{43}\z/', $result['automation_fingerprint'])) {
            throw new RuntimeException('The worker returned invalid portal SSH identity confirmation.');
        }

        return $result;
    }

    /**
     * Start an idempotent background sync using an ephemeral first-hop private key.
     *
     * @param  string  $slug  The development root identifier.
     * @param  string  $id  The durable portal operation UUID.
     * @param  string  $source  The source environment name.
     * @param  string  $destination  The destination environment name.
     * @param  string  $privateKey  The decrypted first-hop key, never persisted by the worker.
     * @param  bool  $temporarySsh  Explicit permission to restore temporarily enabled SSH afterward.
     * @return array<string, mixed> The public operation status.
     */
    public function startEnvironmentSync(string $slug, string $id, string $source, string $destination, #[\SensitiveParameter] string $privateKey, bool $temporarySsh): array
    {
        $this->validSlug($slug);
        $result = $this->request('POST', '/v1/sites/'.$slug.'/environment-sync', [
            'operation_id' => $id, 'source' => $source, 'destination' => $destination,
            'private_key' => $privateKey, 'temporary_ssh' => $temporarySsh,
        ], 45)->json();

        return $this->syncStatus($id, $result);
    }

    /**
     * Inspect an existing operation, optionally retrying only SSH-state restoration.
     *
     * @param  string  $slug  The development root identifier.
     * @param  string  $id  The durable operation UUID.
     * @param  bool  $restore  Whether explicitly restoring SSH state, never rerunning sync.
     * @return array<string, mixed> The public operation status.
     */
    public function environmentSyncStatus(string $slug, string $id, bool $restore = false): array
    {
        $this->validSlug($slug);
        if (! Str::isUuid($id)) {
            throw new RuntimeException('Invalid sync operation identifier.');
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
     * @return array<string, mixed> The cancellation and restoration status.
     */
    public function cancelEnvironmentSync(string $slug, string $id, string $source, string $destination): array
    {
        $this->validSlug($slug);
        if (! Str::isUuid($id)) {
            throw new RuntimeException('Invalid sync operation identifier.');
        }

        return $this->syncStatus($id, $this->request('POST', '/v1/sites/'.$slug.'/environment-sync/'.$id.'/cancel', [
            'source' => $source, 'destination' => $destination,
        ], 90)->json());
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
            || ! is_bool($result['ssh_restored'] ?? null) || ! array_key_exists('error', $result)
            || ($result['error'] !== null && (! is_string($result['error']) || strlen($result['error']) > 4096))
            || ($result['state'] === 'failed' && blank($result['error']))) {
            throw new RuntimeException('The worker returned an invalid sync operation status.');
        }

        return array_intersect_key($result, array_flip(['operation_id', 'state', 'ssh_restored', 'error']));
    }

    /**
     * Reconcile private same-worker sync identities and the theme configuration file.
     *
     * @param  string  $slug  The development environment's worker identifier.
     * @param  array<string, mixed>  $templates  Explicit synchronization policies.
     * @return array{configured: bool, environments: array<int, string>, pending: array<int, string>} The reconciliation result.
     */
    public function configureEnvironments(string $slug, array $templates): array
    {
        $this->validSlug($slug);
        $result = $this->request('PUT', '/v1/sites/'.$slug.'/environment-config', ['sync_templates' => $templates], 150)->json();
        if (! is_array($result) || ! is_bool($result['configured'] ?? null)
            || ! is_array($result['environments'] ?? null) || ! array_is_list($result['environments'])
            || ! is_array($result['pending'] ?? null) || ! array_is_list($result['pending'])
            || array_filter([...$result['environments'], ...$result['pending']], fn ($name) => ! is_string($name))
            || (! $result['configured'] && $result['pending'] === [])
            || array_diff([...$result['environments'], ...$result['pending']], ['development', 'staging', 'production'])) {
            throw new RuntimeException('The worker returned an invalid managed environment result.');
        }

        return $result;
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
            throw new RuntimeException('The worker did not confirm the requested site address. Inspect WordPress before retrying.');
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
            throw new RuntimeException('Invalid site identifier.');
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
            throw new RuntimeException('Resolve the tunnel reservation before stopping its connector.');
        }

        $status = $this->request('DELETE', '/v1/cloudflare/connector', ['tunnel_id' => $tunnelId])->json();
        if (! is_array($status) || ($status['running'] ?? null) !== false || ($status['tunnel_id'] ?? null) !== $tunnelId) {
            throw new RuntimeException('The worker did not confirm the expected managed connector has stopped.');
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
            throw new RuntimeException('The worker did not confirm removal of the disabled connector configuration.');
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
            throw new RuntimeException('Invalid site identifier.');
        }
        $result = $this->request('DELETE', '/v1/sites/'.$slug.'/ingress', ['hostname' => $hostname, 'confirmed_removed' => true])->json();
        if (! is_array($result) || ($result['status'] ?? null) !== 'released') {
            throw new RuntimeException('The worker did not confirm release of the managed ingress reservation.');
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
        if (! is_array($data) || ($data['operation_id'] ?? null) !== $id || ($data['site_slug'] ?? null) !== $slug
            || ! in_array($data['state'] ?? null, ['queued', 'running', 'succeeded', 'failed', 'deleted'], true)
            || ! is_string($data['phase'] ?? null) || ! is_int($data['size'] ?? null)
            || $data['size'] < 0 || ! array_key_exists('error', $data)
            || ($data['error'] !== null && ! is_string($data['error']))
            || ($data['state'] === 'succeeded' && ($data['size'] < 1 || ! is_string($data['sha256'] ?? null)
                || ! preg_match('/\A[a-f0-9]{64}\z/', $data['sha256'])))) {
            throw new RuntimeException('The worker returned invalid backup status.');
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
     * @return void
     */
    public function uploadRestore(string $id, $source, int $size, string $sha256): void
    {
        $this->validateBackupIdentity('restore', $id);
        if (! is_resource($source) || $size < 1 || ! preg_match('/\A[a-f0-9]{64}\z/', $sha256)) {
            throw new RuntimeException('Invalid restore archive.');
        }
        $data = $this->request('PUT', '/v1/restores/'.$id.'/bundle', timeout: 900, requestOptions: [
            'body' => $source, 'headers' => ['Content-Type' => 'application/gzip', 'Content-Length' => (string) $size,
                'X-Backup-Size' => (string) $size, 'X-Backup-SHA256' => $sha256],
        ])->json();
        if (! is_array($data) || ($data['operation_id'] ?? null) !== $id
            || ($data['size'] ?? null) !== $size || ($data['sha256'] ?? null) !== $sha256) {
            throw new RuntimeException('The worker did not confirm the uploaded backup.');
        }
    }

    /**
     * Start or poll one idempotent restoration without replaying a completed import.
     *
     * @param  string  $slug  Destination worker identity.
     * @param  string  $id  Restore operation UUID.
     * @param  int  $size  Verified archive size.
     * @param  string  $sha256  Verified archive digest.
     * @param  array<string, mixed>|null  $create  New destination infrastructure, never source credentials.
     * @return array<string, mixed> Validated worker progress.
     */
    public function restoreStatus(string $slug, string $id, int $size, string $sha256, ?array $create = null): array
    {
        $this->validateBackupIdentity($slug, $id);
        $payload = ['operation_id' => $id, 'size' => $size, 'sha256' => $sha256];
        if ($create !== null) {
            $payload['create'] = $create;
        }
        $data = $this->request('POST', '/v1/sites/'.$slug.'/restores', $payload, 15)->json();

        return $this->restoreResult($slug, $id, $data);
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
            throw new RuntimeException('The worker returned invalid restoration status.');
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
     * @return void
     */
    public function checkRecoverySupport(bool $pausedBackups = false): void
    {
        $data = $this->request('GET', '/v1/worker', timeout: 5)->json();
        if (! is_array($data) || ($data['service'] ?? null) !== 'aeris-worker' || ($data['api_version'] ?? null) !== '1'
            || ($data[$pausedBackups ? 'backup_keep_stopped_supported' : 'restores_supported'] ?? null) !== true) {
            throw new RuntimeException('Update the worker before restoring or moving this site.');
        }
    }

    /**
     * Stream a completed bundle to a private file without loading it into memory.
     *
     * @param  string  $slug  Confirmed worker site identifier.
     * @param  string  $id  Backup operation UUID.
     * @param  resource  $destination  Writable private stream.
     * @return void
     */
    public function downloadBackup(string $slug, string $id, $destination): void
    {
        $this->validateBackupIdentity($slug, $id);
        if (! is_resource($destination)) {
            throw new RuntimeException('A writable backup destination is required.');
        }
        $this->request('GET', '/v1/sites/'.$slug.'/backups/'.$id.'/bundle', timeout: 900, requestOptions: ['sink' => $destination]);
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
            throw new RuntimeException('Invalid backup identity.');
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
        $url = $this->url;
        $token = $this->token;
        if (! self::validUrl($url)) {
            throw new RuntimeException('Set an HTTPS worker URL without credentials, query, or fragment. Loopback HTTP is allowed only in local mode.');
        }
        if (strlen($token) < 32 || preg_match('/\s/', $token)) {
            throw new RuntimeException('Set the worker token to at least 32 characters without whitespace.');
        }
        $files = null;
        try {
            $options = ['verify' => true];
            if ($this->tlsIdentity !== null) {
                $files = new WorkerPrivateFiles;
                foreach (['ca_cert' => 'verify', 'client_cert' => 'cert', 'client_key' => 'ssl_key'] as $setting => $option) {
                    if (! is_string($this->tlsIdentity[$setting] ?? null) || $this->tlsIdentity[$setting] === '') {
                        throw new RuntimeException('The worker TLS identity is incomplete.');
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
                default => throw new RuntimeException('Unsupported worker request method.'),
            };
        } catch (ConnectionException) {
            throw new RuntimeException('Could not connect to the worker or the request timed out. Check the worker before retrying; the operation may have completed.');
        } finally {
            $files?->clean();
        }
        if (! $response->successful()) {
            if ($method === 'POST' && $path === '/v1/worker/updates'
                && in_array($response->status(), [400, 401, 403, 404, 409, 422, 429], true)
                && ! in_array($response->json('state'), ['accepted', 'running', 'succeeded'], true)) {
                throw new WorkerUpdateRejected('Worker rejected this update request (HTTP '.$response->status().'). Refresh status and check the version, permissions and worker prerequisites before retrying.');
            }
            if ($response->status() === 409) {
                if ($allowWordPressUserErrors && $response->json('error') === 'wordpress_user_exists') {
                    return $response;
                }
                throw new RuntimeException('The worker cannot perform this operation because the site or port is in use, or the site is busy.');
            }
            if ($response->status() === 400) {
                if ($allowWordPressUserErrors) {
                    return $response;
                }
                throw new RuntimeException('The worker rejected the site details.');
            }
            if ($response->status() === 404) {
                throw new RuntimeException('The worker could not find this site.', 404);
            }
            if ($response->serverError()) {
                throw new RuntimeException('The worker operation failed. Inspect the worker logs and site state before retrying.');
            }
            throw new RuntimeException('Worker authentication failed or the worker returned an unexpected response.');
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
            throw new RuntimeException('The worker returned invalid site data.');
        }
        foreach (['theme_slug', 'source_site_slug'] as $field) {
            if (array_key_exists($field, $value) && (! is_string($value[$field]) || ! preg_match('/\A[a-z0-9][a-z0-9_-]{0,40}\z/', $value[$field]))) {
                throw new RuntimeException('The worker returned invalid environment identity.');
            }
        }
        if (array_key_exists('environment', $value) && ! in_array($value['environment'], ['development', 'staging', 'production'], true)) {
            throw new RuntimeException('The worker returned an invalid environment name.');
        }

        return [
            'slug' => $value['slug'],
            'title' => $value['title'],
            'port' => $value['port'],
            'url' => $value['url'],
            'status' => $value['status'],
            'error' => $value['error'] ?? null,
        ] + array_intersect_key($value, array_flip(['theme_slug', 'source_site_slug', 'environment']));
    }
}
