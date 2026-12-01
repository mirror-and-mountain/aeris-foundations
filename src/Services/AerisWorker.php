<?php

namespace MM\Aeris\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use MM\Aeris\Support\SiteUrl;
use RuntimeException;

class AerisWorker
{
    /**
     * Use a stored connection or the configured local worker.
     *
     * @param  string|null  $url
     * @param  string|null  $token
     * @return void
     */
    public function __construct(private ?string $url = null, private ?string $token = null) {}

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
        $response = $this->request('GET', '/v1/worker');
        if ($response->json('service') !== 'aeris-worker' || $response->json('api_version') !== '1') {
            throw new RuntimeException('Worker authentication failed or the worker returned an unexpected response.');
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
     * Send an authenticated request to the configured worker.
     *
     * @param  array<string, mixed>  $data
     * @param  string  $method
     * @param  string  $path
     * @param  int  $timeout
     * @return Response
     */
    private function request(string $method, string $path, #[\SensitiveParameter] array $data = [], int $timeout = 10): Response
    {
        $url = $this->url ?? config('services.aeris_worker.url');
        $token = $this->token ?? config('services.aeris_worker.token');
        if ($this->token === null && filled(config('services.aeris_worker.token_file'))) {
            if (filled($token)) {
                throw new RuntimeException('Set only one of AERIS_WORKER_TOKEN or AERIS_WORKER_TOKEN_FILE.');
            }
            $file = config('services.aeris_worker.token_file');
            if (! is_string($file) || ! is_file($file) || ! is_readable($file)) {
                throw new RuntimeException('The worker token file is not readable.');
            }
            $contents = file_get_contents($file);
            if ($contents === false) {
                throw new RuntimeException('Could not read the worker token file.');
            }
            $token = rtrim($contents, "\r\n");
        }
        if (! is_string($url) || ! self::validUrl($url)) {
            throw new RuntimeException('Set an HTTPS worker URL without credentials, query, or fragment. Loopback HTTP is allowed only in local mode.');
        }
        if (! is_string($token) || strlen($token) < 32 || preg_match('/\s/', $token)) {
            throw new RuntimeException('Set the worker token to at least 32 characters without whitespace.');
        }
        $options = $this->tlsOptions();
        try {
            $request = Http::acceptJson()->withToken($token)->withOptions($options)->timeout($timeout)->withoutRedirecting();
            $response = match ($method) {
                'GET' => $request->get(rtrim($url, '/').$path),
                'POST' => $request->post(rtrim($url, '/').$path, $data),
                'PUT' => $request->put(rtrim($url, '/').$path, $data),
                'DELETE' => $request->delete(rtrim($url, '/').$path, $data),
                default => throw new RuntimeException('Unsupported worker request method.'),
            };
        } catch (ConnectionException $exception) {
            throw new RuntimeException('Could not connect to the worker or the request timed out. Check the worker before retrying; the operation may have completed.', previous: $exception);
        }
        if (! $response->successful()) {
            if ($response->status() === 409) {
                throw new RuntimeException('The worker cannot perform this operation because the site or port is in use, or the site is busy.');
            }
            if ($response->status() === 400) {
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
     * Verify worker certificates using system trust or a mounted private CA.
     *
     * @return array<string, bool|string>
     */
    private function tlsOptions(): array
    {
        $options = ['verify' => true];
        foreach (['ca_cert' => 'verify', 'client_cert' => 'cert', 'client_key' => 'ssl_key'] as $setting => $option) {
            $file = config('services.aeris_worker.'.$setting);
            if (filled($file)) {
                if (! is_string($file) || ! is_file($file) || ! is_readable($file)) {
                    throw new RuntimeException('The worker TLS '.$setting.' file is not readable.');
                }
                $options[$option] = $file;
            }
        }
        if (isset($options['cert']) !== isset($options['ssl_key'])) {
            throw new RuntimeException('Configure both the worker client certificate and private key.');
        }

        return $options;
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
