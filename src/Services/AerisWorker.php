<?php

namespace MM\Aeris\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use MM\Aeris\Exceptions\WorkerUpdateRejected;
use MM\Aeris\Models\WorkerConnection;
use MM\Aeris\Support\Copy;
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
            throw new RuntimeException(Copy::text('messages.aeris-worker.worker-authentication-failed-or-the-worker-returned-8e90f51'));
        }
        $version = $response->json('version');
        $supported = $response->json('updates_supported') === true;
        $reason = $response->json('updates_unavailable_reason');
        if (! is_string($reason) || trim($reason) === '') {
            $reason = Copy::text('messages.runtime.update-unsupported');
        } elseif (mb_strlen($reason) > 300 || preg_match('/[\x00-\x1f\x7f]/', $reason)) {
            $reason = Copy::text('messages.runtime.update-reason-invalid');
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
            throw new RuntimeException(Copy::text('messages.aeris-worker.the-worker-returned-an-invalid-update-status-4abd7f9'));
        }

        return ['state' => $data['state'], 'version' => $data['version'],
            'error' => $data['error'] !== null ? Copy::text('messages.aeris-worker.the-worker-reported-an-update-error-inspect-498d43a') : null];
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
            throw new RuntimeException(Copy::text('messages.aeris-worker.invalid-worker-update-version-db2d145'));
        }
        $response = $this->request('POST', '/v1/worker/updates', ['version' => $version], 5);
        if ($response->status() !== 202 || $response->json('state') !== 'accepted' || $response->json('version') !== $version) {
            throw new RuntimeException(Copy::text('messages.aeris-worker.the-worker-did-not-confirm-acceptance-of-9f4f53e'));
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
            throw new RuntimeException(Copy::text('messages.aeris-worker.the-worker-returned-an-invalid-site-list-2b5e573'));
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
            throw new RuntimeException(Copy::text('messages.aeris-worker.invalid-site-identifier-c0cc2a3'));
        }
        $site = $this->site($this->request('GET', '/v1/sites/'.$slug)->json());
        if ($site['slug'] !== $slug) {
            throw new RuntimeException(Copy::text('messages.aeris-worker.the-worker-returned-an-unexpected-site-0493e65'));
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
            throw new RuntimeException(Copy::text('messages.aeris-worker.invalid-site-identifier-c0cc2a3'));
        }
        $site = $this->site($this->request('POST', '/v1/sites/'.$slug.'/refresh-wordpress', timeout: 15)->json());
        if ($site['slug'] !== $slug || $site['status'] !== 'ready'
            || trim($site['title']) === '' || strlen($site['title']) > 160 || strpbrk($site['title'], "\r\n") !== false) {
            throw new RuntimeException(Copy::text('messages.aeris-worker.the-worker-returned-invalid-wordpress-site-details-83890c1'));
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
            throw new RuntimeException(Copy::text('messages.aeris-worker.wordpress-did-not-accept-the-username-or-c12c79f'), 400);
        }
        if ($response->status() === 409) {
            throw new RuntimeException(Copy::text('messages.aeris-worker.that-username-or-email-is-already-in-22a33d6'), 409);
        }
        if ($response->status() !== 201 || $response->json('status') !== 'created') {
            throw new RuntimeException(Copy::text('messages.aeris-worker.the-administrator-could-not-be-confirmed-check-7331c98'));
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
            throw new RuntimeException(Copy::text('messages.aeris-worker.the-worker-returned-an-unexpected-creation-response-b612562'));
        }

        $site = $this->site($response->json());
        if ($site['slug'] !== $data['slug']) {
            throw new RuntimeException(Copy::text('messages.aeris-worker.the-worker-returned-an-unexpected-site-0493e65'));
        }
        $expectedPort = empty($data['auto_port']) ? $data['port'] : $site['port'];
        $expectedUrl = $data['public_url'] ?? ('http://localhost:'.$expectedPort);
        if ($site['url'] !== $expectedUrl || (empty($data['auto_port']) && $site['port'] !== $data['port'])) {
            throw new RuntimeException(Copy::text('messages.aeris-worker.the-worker-returned-an-unexpected-site-url-15b1a19'));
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
            throw new RuntimeException(Copy::text('messages.aeris-worker.invalid-site-lifecycle-request-d710633'));
        }
        $site = $this->site($this->request('POST', '/v1/sites/'.$slug.'/'.$action, timeout: 150)->json());
        if ($site['slug'] !== $slug) {
            throw new RuntimeException(Copy::text('messages.aeris-worker.the-worker-returned-an-unexpected-site-0493e65'));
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
            throw new RuntimeException(Copy::text('messages.aeris-worker.site-deletion-confirmation-does-not-match-acd71b0'));
        }
        $response = $this->request('DELETE', '/v1/sites/'.$slug, ['confirmation' => $confirmation], 150);
        if ($response->json('status') !== 'deleted') {
            throw new RuntimeException(Copy::text('messages.aeris-worker.the-worker-returned-an-unexpected-deletion-response-baa89e0'));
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
            throw new RuntimeException(Copy::text('messages.aeris-worker.the-worker-returned-an-invalid-managed-connector-a71c87a'));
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
            throw new RuntimeException(Copy::text('messages.aeris-worker.the-worker-did-not-confirm-the-expected-eb2f75b'));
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
            throw new RuntimeException(Copy::text('messages.aeris-worker.the-worker-returned-invalid-ssh-connection-details-a4c56b7'));
        }

        return $result;
    }

    /**
     * Read or manage an isolated development theme workspace.
     *
     * @param  string  $slug  Confirmed worker environment identifier.
     * @param  string  $action  Status, start, stop or desktop enrollment.
     * @param  string|null  $publicKey  A developer's public key, never a private key.
     * @return array<string, mixed> Validated workspace and public connection metadata.
     */
    public function themeEditor(string $slug, string $action = 'status', ?string $publicKey = null): array
    {
        $this->validSlug($slug);
        [$method, $suffix] = match ($action) {
            'status' => ['GET', ''], 'start' => ['POST', ''], 'stop' => ['DELETE', ''],
            'desktop' => ['POST', '/desktop'],
            default => throw new RuntimeException(Copy::text('messages.aeris-worker.invalid-theme-editor-operation-4342e11')),
        };
        $data = $this->request($method, '/v1/sites/'.$slug.'/theme-editor'.$suffix,
            $publicKey === null ? [] : ['public_key' => $publicKey], $action === 'status' ? 10 : 150)->json();
        if (! is_array($data) || ! in_array($data['state'] ?? null, ['stopped', 'starting', 'ready', 'failed'], true)
            || ! is_string($data['theme_path'] ?? null)
            || ! preg_match('#\A/var/www/html/public/wp-content/themes/[a-z0-9][a-z0-9_-]{0,40}\z#', $data['theme_path'])
            || ! is_bool($data['browser_available'] ?? null) || ! is_bool($data['desktop_available'] ?? null)
            || ! is_string($data['ssh_host'] ?? null)
            || (! filter_var($data['ssh_host'], FILTER_VALIDATE_IP)
                && ! preg_match('/\A[a-zA-Z0-9](?:[a-zA-Z0-9.-]{0,251}[a-zA-Z0-9])?\z/', $data['ssh_host']))) {
            throw new RuntimeException(Copy::text('messages.aeris-worker.the-worker-returned-invalid-theme-editor-details-a48ea41'));
        }
        foreach (['error', 'browser_unavailable_reason', 'desktop_unavailable_reason'] as $field) {
            if (! array_key_exists($field, $data) || ($data[$field] !== null && (! is_string($data[$field]) || strlen($data[$field]) > 2000))) {
                throw new RuntimeException(Copy::text('messages.aeris-worker.the-worker-returned-invalid-theme-editor-status-a86a224'));
            }
        }
        if (array_key_exists('idle_timeout_seconds', $data)
            && (! is_int($data['idle_timeout_seconds']) || $data['idle_timeout_seconds'] <= 0
                || ! is_int($data['idle_warning_seconds'] ?? null) || $data['idle_warning_seconds'] <= 0
                || $data['idle_warning_seconds'] >= $data['idle_timeout_seconds']
                || (isset($data['idle_expires_at']) && (! is_string($data['idle_expires_at'])
                    || ! preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,9})?(?:Z|[+-]\d{2}:\d{2})\z/', $data['idle_expires_at'])
                    || strtotime($data['idle_expires_at']) === false)))) {
            throw new RuntimeException(Copy::text('messages.aeris-worker.the-worker-returned-invalid-theme-editor-idle-868d5d4'));
        }
        $ssh = $data['ssh'] ?? null;
        if ($ssh !== null && (! is_array($ssh) || ! is_bool($ssh['enabled'] ?? null)
            || ! is_int($ssh['port'] ?? null) || ! is_string($ssh['username'] ?? null)
            || ! is_string($ssh['host_key'] ?? null)
            || ($ssh['enabled'] && ($ssh['port'] < 1024 || $ssh['port'] > 65535
                || ! preg_match('/\A[a-z_][a-z0-9_-]*\z/', $ssh['username'])
                || ! preg_match('/\Assh-ed25519 [A-Za-z0-9+\/]+={0,2}\z/', trim($ssh['host_key'])))))) {
            throw new RuntimeException(Copy::text('messages.aeris-worker.the-worker-returned-invalid-theme-editor-connection-7cd3937'));
        }

        return $data;
    }

    /**
     * Reject queued data operations while a supported development workspace is open.
     *
     * @param  string  $slug  Confirmed development environment identifier.
     * @return void
     */
    public function assertThemeEditingClosed(string $slug): void
    {
        $this->validSlug($slug);
        $data = $this->request('GET', '/v1/worker', timeout: 5)->json();
        if (! is_array($data) || ($data['service'] ?? null) !== 'aeris-worker' || ($data['api_version'] ?? null) !== '1') {
            throw new RuntimeException(Copy::text('messages.aeris-worker.the-worker-returned-an-unexpected-response-while-c510b1d'));
        }
        if (($data['theme_editor_supported'] ?? false) === true && $this->themeEditor($slug)['state'] !== 'stopped') {
            throw new RuntimeException(Copy::text('messages.aeris-worker.close-theme-editing-in-the-development-environment-8a7f2f8'));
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
            throw new RuntimeException(Copy::text('messages.aeris-worker.the-worker-returned-an-invalid-browser-editor-b331c3c'));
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
            throw new RuntimeException(Copy::text('messages.aeris-worker.the-worker-did-not-confirm-ssh-is-619d042'));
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
            throw new RuntimeException(Copy::text('messages.aeris-worker.the-worker-returned-invalid-portal-ssh-identity-9af7a03'));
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
            throw new RuntimeException(Copy::text('messages.aeris-worker.update-the-worker-before-synchronizing-environments-1eb05fb'));
        }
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
            throw new RuntimeException(Copy::text('messages.aeris-worker.the-worker-returned-an-invalid-database-table-377b2f4'));
        }
        foreach ($data['tables'] as $table) {
            if (! is_string($table) || ! preg_match('/\A[A-Za-z0-9_]{1,64}\z/', $table)) {
                throw new RuntimeException(Copy::text('messages.aeris-worker.the-worker-returned-an-invalid-database-table-973c6e0'));
            }
        }
        if (count(array_unique($data['tables'])) !== count($data['tables'])) {
            throw new RuntimeException(Copy::text('messages.aeris-worker.the-worker-returned-duplicate-database-table-names-63c88b3'));
        }

        return $data['tables'];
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
            throw new RuntimeException(Copy::text('messages.aeris-worker.invalid-sync-operation-identifier-4aed30c'));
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
            throw new RuntimeException(Copy::text('messages.aeris-worker.invalid-sync-operation-identifier-4aed30c'));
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
            throw new RuntimeException(Copy::text('messages.aeris-worker.the-worker-returned-an-invalid-sync-operation-0ba298e'));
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
            throw new RuntimeException(Copy::text('messages.aeris-worker.the-worker-returned-an-invalid-managed-environment-dbb6cd1'));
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
            throw new RuntimeException(Copy::text('messages.aeris-worker.the-worker-did-not-confirm-the-requested-7e0c70a'));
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
            throw new RuntimeException(Copy::text('messages.aeris-worker.invalid-site-identifier-c0cc2a3'));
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
            throw new RuntimeException(Copy::text('messages.aeris-worker.resolve-the-tunnel-reservation-before-stopping-its-272bc78'));
        }

        $status = $this->request('DELETE', '/v1/cloudflare/connector', ['tunnel_id' => $tunnelId])->json();
        if (! is_array($status) || ($status['running'] ?? null) !== false || ($status['tunnel_id'] ?? null) !== $tunnelId) {
            throw new RuntimeException(Copy::text('messages.aeris-worker.the-worker-did-not-confirm-the-expected-71bc32b'));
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
            throw new RuntimeException(Copy::text('messages.aeris-worker.the-worker-did-not-confirm-removal-of-4f28d25'));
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
            throw new RuntimeException(Copy::text('messages.aeris-worker.invalid-site-identifier-c0cc2a3'));
        }
        $result = $this->request('DELETE', '/v1/sites/'.$slug.'/ingress', ['hostname' => $hostname, 'confirmed_removed' => true])->json();
        if (! is_array($result) || ($result['status'] ?? null) !== 'released') {
            throw new RuntimeException(Copy::text('messages.aeris-worker.the-worker-did-not-confirm-release-of-7389676'));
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
            throw new RuntimeException(Copy::text('messages.aeris-worker.the-worker-returned-invalid-backup-status-a474703'));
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
            throw new RuntimeException(Copy::text('messages.aeris-worker.invalid-restore-archive-e9aba4f'));
        }
        $data = $this->request('PUT', '/v1/restores/'.$id.'/bundle', timeout: 900, requestOptions: [
            'body' => $source, 'headers' => ['Content-Type' => 'application/gzip', 'Content-Length' => (string) $size,
                'X-Backup-Size' => (string) $size, 'X-Backup-SHA256' => $sha256],
        ])->json();
        if (! is_array($data) || ($data['operation_id'] ?? null) !== $id
            || ($data['size'] ?? null) !== $size || ($data['sha256'] ?? null) !== $sha256) {
            throw new RuntimeException(Copy::text('messages.aeris-worker.the-worker-did-not-confirm-the-uploaded-1f8ea94'));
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
            throw new RuntimeException(Copy::text('messages.aeris-worker.the-worker-returned-invalid-restoration-status-f17bdbc'));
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
            throw new RuntimeException(Copy::text('messages.aeris-worker.update-the-worker-before-restoring-or-moving-d40b87f'));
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
            throw new RuntimeException(Copy::text('messages.aeris-worker.a-writable-backup-destination-is-required-5cde2af'));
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
            throw new RuntimeException(Copy::text('messages.aeris-worker.invalid-backup-identity-94fae74'));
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
            throw new RuntimeException(Copy::text('messages.aeris-worker.set-an-https-worker-url-without-credentials-32d3e31'));
        }
        if (strlen($token) < 32 || preg_match('/\s/', $token)) {
            throw new RuntimeException(Copy::text('messages.aeris-worker.set-the-worker-token-to-at-least-5ab044d'));
        }
        $files = null;
        try {
            $options = ['verify' => true];
            if ($this->tlsIdentity !== null) {
                $files = new WorkerPrivateFiles;
                foreach (['ca_cert' => 'verify', 'client_cert' => 'cert', 'client_key' => 'ssl_key'] as $setting => $option) {
                    if (! is_string($this->tlsIdentity[$setting] ?? null) || $this->tlsIdentity[$setting] === '') {
                        throw new RuntimeException(Copy::text('messages.aeris-worker.the-worker-tls-identity-is-incomplete-a379ceb'));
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
                default => throw new RuntimeException(Copy::text('messages.aeris-worker.unsupported-worker-request-method-890a633')),
            };
        } catch (ConnectionException) {
            throw new RuntimeException(Copy::text('messages.aeris-worker.could-not-connect-to-the-worker-or-56c9416'));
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
                throw new RuntimeException(Copy::text('messages.aeris-worker.the-worker-cannot-perform-this-operation-because-09038ad'));
            }
            if ($response->status() === 400) {
                if ($allowWordPressUserErrors) {
                    return $response;
                }
                throw new RuntimeException(Copy::text('messages.aeris-worker.the-worker-rejected-the-site-details-c65f6c8'));
            }
            if ($response->status() === 404) {
                throw new RuntimeException(Copy::text('messages.aeris-worker.the-worker-could-not-find-this-site-1cbf7d9'), 404);
            }
            if ($response->serverError()) {
                throw new RuntimeException(Copy::text('messages.aeris-worker.the-worker-operation-failed-inspect-the-worker-f9a1c5e'));
            }
            throw new RuntimeException(Copy::text('messages.aeris-worker.worker-authentication-failed-or-the-worker-returned-8e90f51'));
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
            throw new RuntimeException(Copy::text('messages.aeris-worker.the-worker-returned-invalid-site-data-ede3eef'));
        }
        foreach (['theme_slug', 'source_site_slug'] as $field) {
            if (array_key_exists($field, $value) && (! is_string($value[$field]) || ! preg_match('/\A[a-z0-9][a-z0-9_-]{0,40}\z/', $value[$field]))) {
                throw new RuntimeException(Copy::text('messages.aeris-worker.the-worker-returned-invalid-environment-identity-fb9ba4e'));
            }
        }
        if (array_key_exists('environment', $value) && ! in_array($value['environment'], ['development', 'staging', 'production'], true)) {
            throw new RuntimeException(Copy::text('messages.aeris-worker.the-worker-returned-an-invalid-environment-name-91db839'));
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
