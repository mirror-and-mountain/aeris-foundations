<?php

namespace MM\Aeris\Integrations\Cloudflare\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use MM\Aeris\Integrations\Cloudflare\Exceptions\CloudflareHostnameConflict;
use MM\Aeris\Integrations\Cloudflare\Exceptions\CloudflareOperationException;
use MM\Aeris\Integrations\Models\Integration;
use MM\Aeris\Sites\Services\EnvironmentHostnames;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Models\WorkerConnection;

class CloudflareApi
{
    /**
     * Resolve saved integration settings, retaining environment-only installations.
     *
     * @param  string  $key  The provider setting or credential name.
     * @return mixed The configured value.
     */
    public function setting(string $key): mixed
    {
        $integration = Integration::where('provider', 'cloudflare')->first();
        if ($integration !== null) {
            if (! $integration->connected() || (! ($integration->settings['cleanup_pending'] ?? false)
                && (! $integration->enabled || ! ($integration->settings['domains_enabled'] ?? $integration->enabled)))) {
                throw new CloudflareOperationException(Copy::text('messages.cloudflare.api.the-cloudflare-integration-is-disabled'));
            }

            return in_array($key, ['token', 'write_token'], true)
                ? ($integration->credentials[$key] ?? null)
                : ($integration->settings[$key] ?? null);
        }

        return config('services.cloudflare.'.$key);
    }

    /**
     * Determine whether optional automatic site routing is selected.
     *
     * @return bool Whether new sites should receive a vanity hostname.
     */
    public function automaticDomains(): bool
    {
        $integration = Integration::where('provider', 'cloudflare')->first();

        return $integration?->connected() === true && $integration->enabled === true
            && ! ($integration->settings['cleanup_pending'] ?? false) && ($integration->settings['domains_enabled'] ?? true) === true;
    }

    /**
     * Require an explicit worker assignment as well as an enabled domain service.
     *
     * @param  int  $workerId  Registered worker selected for provisioning.
     * @return bool Whether new environments on this worker use vanity addresses.
     */
    public function workerDomains(int $workerId): bool
    {
        return $this->automaticDomains() && WorkerConnection::findOrFail($workerId)->cloudflare_enabled === true;
    }

    /**
     * Resolve the explicit write-operation gate.
     *
     * @return bool Whether provider mutations are enabled.
     */
    public function provisioningEnabled(): bool
    {
        $integration = Integration::where('provider', 'cloudflare')->first();

        return $integration === null ? (bool) config('aeris.cloudflare_provisioning_enabled')
            : $integration->connected() && (($integration->settings['cleanup_pending'] ?? false)
                || $integration->enabled && (bool) ($integration->settings['domains_enabled'] ?? true));
    }

    /**
     * Validate an identifier before using it in a fixed API path.
     *
     * @param  mixed  $value
     * @param  string  $pattern
     * @return string
     */
    public function identifier(mixed $value, string $pattern): string
    {
        if (! is_string($value) || ! preg_match($pattern, $value)) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare.api.configure-valid-cloudflare-account-and-zone-identifiers'));
        }

        return strtolower($value);
    }

    /**
     * Verify the configured token for a read or explicitly enabled write.
     *
     * @param  bool  $write
     * @return string
     */
    public function token(bool $write = false): string
    {
        if ($write && ! $this->provisioningEnabled()) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare.api.enable-the-cloudflare-integration-before-performing-provider'));
        }
        $token = $this->setting($write ? 'write_token' : 'token');
        if (! is_string($token) || $token === '' || preg_match('/[\x00-\x20\x7f]/', $token)) {
            throw new CloudflareOperationException($write
                ? Copy::text('messages.cloudflare.api.configure-a-cloudflare-api-token-with-the')
                : Copy::text('messages.cloudflare.api.configure-a-cloudflare-api-token-with-read'));
        }

        return $token;
    }

    /**
     * Send an authenticated request to a fixed Cloudflare API endpoint.
     *
     * @param  array<string, mixed>  $data
     * @param  string  $method
     * @param  string  $path
     * @param  bool  $write
     * @param  string|null  $readToken  Unsaved read credential for a zone check.
     * @return array<string, mixed>
     */
    public function request(string $method, string $path, array $data = [], bool $write = false, ?string $readToken = null): array
    {
        return $this->result($this->send($method, $path, $data, $write, $readToken), $method, $path, $write);
    }

    private function result(Response $response, string $method, string $path, bool $write): array
    {
        $body = $response->json();
        if ($method === 'DELETE' && $response->successful() && is_array($body)
            && ! array_key_exists('success', $body) && is_string($body['id'] ?? null)) {
            return $body;
        }
        if (! $response->successful() || $response->json('success') !== true || ! is_array($response->json('result'))) {
            if ($method === 'POST' && preg_match('#\A/zones/[a-f0-9]{32}/dns_records\z#i', $path)
                && is_array($body['errors'] ?? null)
                && collect($body['errors'])->contains(fn ($error): bool => is_array($error) && in_array($error['code'] ?? null, [81053, 81057], true))) {
                throw new CloudflareHostnameConflict(Copy::text('messages.cloudflare.routing.service.existing-dns-records-are-not-owned-by'));
            }
            $diagnostic = $this->failureDiagnostic($response);
            throw new CloudflareOperationException(($write
                ? Copy::text('messages.shared.runtime.cloudflare-write-unconfirmed')
                : Copy::text('messages.shared.runtime.cloudflare-read-failed')).$diagnostic);
        }

        return $response->json('result');
    }

    public function probeDnsWrite(string $zone, string $hostname, #[\SensitiveParameter] string $token): void
    {
        $zone = $this->identifier($zone, '/\A[a-f0-9]{32}\z/i');
        $path = "/zones/$zone/dns_records";
        $record = $this->result($this->send('POST', $path, [
            'name' => $hostname, 'type' => 'TXT', 'content' => 'aeris-zone-check', 'ttl' => 60,
        ], true, probeToken: $token), 'POST', $path, true);

        if (($record['name'] ?? null) !== $hostname || ($record['type'] ?? null) !== 'TXT'
            || ! is_string($record['content'] ?? null) || trim($record['content'], '"') !== 'aeris-zone-check') {
            throw new CloudflareOperationException(Copy::text('pages.integrations.cloudflare.hosting-zones.probe-cleanup', ['hostname' => $hostname]));
        }
        try {
            $id = $this->identifier($record['id'] ?? null, '/\A[a-f0-9]{32}\z/i');
            $deleted = $this->result($this->send('DELETE', "$path/$id", [], true, probeToken: $token), 'DELETE', "$path/$id", true);
            if (($deleted['id'] ?? null) === $id) {
                return;
            }
        } catch (CloudflareOperationException $exception) {
            throw new CloudflareOperationException(Copy::text('pages.integrations.cloudflare.hosting-zones.probe-cleanup', ['hostname' => $hostname]), previous: $exception);
        }

        throw new CloudflareOperationException(Copy::text('pages.integrations.cloudflare.hosting-zones.probe-cleanup', ['hostname' => $hostname]));
    }

    /**
     * Report whether an account tunnel is active, deleted or absent without treating absence as a failure.
     *
     * @param  string  $account  The Cloudflare account ID.
     * @param  string  $tunnelId  The recorded tunnel ID.
     * @return string One of active, deleted or absent.
     */
    public function tunnelPresence(string $account, string $tunnelId): string
    {
        $response = $this->send('GET', "/accounts/$account/cfd_tunnel/$tunnelId", [], false);
        if ($response->status() === 404) {
            return 'absent';
        }
        if (! $response->successful() || $response->json('success') !== true || ! is_array($response->json('result'))) {
            throw new CloudflareOperationException(Copy::text('messages.shared.runtime.cloudflare-read-failed').$this->failureDiagnostic($response));
        }

        return empty($response->json('result.deleted_at')) ? 'active' : 'deleted';
    }

    /**
     * Check both account services without creating or changing provider resources.
     *
     * @param  string  $account  Account being connected.
     * @param  string  $token  Unsaved management credential.
     * @return array<string, array{ok: bool, message: string}> Independent access results.
     */
    public function checkAccount(string $account, #[\SensitiveParameter] string $token): array
    {
        $account = $this->identifier($account, '/\A[a-f0-9]{32}\z/i');
        $checks = [];
        foreach (['domains' => "/accounts/$account/cfd_tunnel?is_deleted=false&per_page=1",
            'storage' => "/accounts/$account/r2/buckets"] as $service => $path) {
            try {
                $result = $this->request('GET', $path, readToken: $token);
                if (($service === 'domains' && ! array_is_list($result))
                    || ($service === 'storage' && ! is_array($result['buckets'] ?? null))) {
                    throw new CloudflareOperationException(Copy::text('messages.cloudflare.api.cloudflare-returned-unexpected-account-service-details'));
                }
                $checks[$service] = ['ok' => true, 'message' => $service === 'domains'
                    ? Copy::text('messages.cloudflare.api.domains-and-tunnels-account-access-verified')
                    : Copy::text('messages.cloudflare.api.r2-storage-account-access-verified')];
            } catch (CloudflareOperationException $exception) {
                report($exception);
                $checks[$service] = ['ok' => false, 'message' => Copy::text(
                    $service === 'domains' ? 'messages.shared.runtime.domains-check-failed' : 'messages.shared.runtime.storage-check-failed',
                    ['reason' => $exception->getMessage()],
                )];
            }
        }

        return $checks;
    }

    /**
     * Read a zone and verify that it belongs to the selected account.
     *
     * @param  string  $account  The selected account identifier.
     * @param  string  $zone  The selected zone identifier.
     * @param  string|null  $readToken  An unsaved read credential, if supplied.
     * @return string The validated zone hostname.
     */
    public function zoneName(string $account, string $zone, #[\SensitiveParameter] ?string $readToken = null, bool $requireActive = false): string
    {
        $account = $this->identifier($account, '/\A[a-f0-9]{32}\z/i');
        $zone = $this->identifier($zone, '/\A[a-f0-9]{32}\z/i');
        $result = $this->request('GET', "/zones/$zone", readToken: $readToken);
        $name = $result['name'] ?? null;
        if (($result['id'] ?? null) !== $zone || ($result['account']['id'] ?? null) !== $account
            || ! is_string($name) || ! app(EnvironmentHostnames::class)->validBaseDomain($name)) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare.api.the-zone-and-account-do-not-match'));
        }
        if ($requireActive && ($result['status'] ?? null) !== 'active') {
            throw new CloudflareOperationException(Copy::text('pages.integrations.cloudflare.hosting-zones.provider-inactive'));
        }

        return $name;
    }

    /**
     * Check the named bucket, distinguishing a confirmed absence from access failures.
     *
     * @param  Integration  $integration  Connected account credentials.
     * @param  string  $bucket  Requested bucket name.
     * @return bool Whether Cloudflare confirms this bucket exists.
     */
    public function r2BucketExists(Integration $integration, string $bucket): bool
    {
        $account = $this->identifier($integration->settings['account_id'] ?? null, '/\A[a-f0-9]{32}\z/i');
        $bucket = $this->r2BucketName($bucket);
        try {
            $result = $this->r2Request($integration, 'GET', "/accounts/$account/r2/buckets/$bucket");
        } catch (CloudflareOperationException $exception) {
            if ($exception->getCode() !== 10006) {
                throw $exception;
            }

            return false;
        }
        if (($result['name'] ?? null) !== $bucket) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare.api.cloudflare-did-not-confirm-the-requested-bucket-no-bucket-was-created'));
        }

        return true;
    }

    /**
     * Create exactly the requested R2 bucket using the connected account credentials.
     *
     * @param  Integration  $integration  Current or unsaved Cloudflare integration.
     * @param  string  $bucket  Validated bucket name.
     * @return array<string, mixed> Confirmed bucket metadata.
     */
    public function createR2Bucket(Integration $integration, string $bucket): array
    {
        $account = $this->identifier($integration->settings['account_id'] ?? null, '/\A[a-f0-9]{32}\z/i');
        $bucket = $this->r2BucketName($bucket);
        $result = $this->r2Request($integration, 'POST', "/accounts/$account/r2/buckets", ['name' => $bucket]);
        if (($result['name'] ?? null) !== $bucket) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare.api.cloudflare-did-not-confirm-the-requested-bucket-do-not-retry-until-its-outcome-is-known'));
        }

        return $result;
    }

    /**
     * Confirm that neither managed nor custom R2 public domains are enabled.
     *
     * @param  Integration  $integration  Credentials for the specified account.
     * @param  string  $account  Bucket account identifier.
     * @param  string  $bucket  Bucket name.
     * @return void
     */
    public function assertR2BucketPrivate(Integration $integration, string $account, string $bucket): void
    {
        $account = $this->identifier($account, '/\A[a-f0-9]{32}\z/i');
        $bucket = $this->r2BucketName($bucket);
        $base = "/accounts/$account/r2/buckets/$bucket/domains";
        $managed = $this->r2Request($integration, 'GET', $base.'/managed');
        $custom = $this->r2Request($integration, 'GET', $base.'/custom');
        if (($managed['enabled'] ?? null) !== false || ! is_array($custom['domains'] ?? null)
            || ! array_is_list($custom['domains'])) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare.api.cloudflare-did-not-confirm-the-r2-bucket'));
        }
        foreach ($custom['domains'] as $domain) {
            if (! is_array($domain) || ($domain['enabled'] ?? null) !== false) {
                throw new CloudflareOperationException(Copy::text('messages.cloudflare.api.the-r2-bucket-has-a-public-or'));
            }
        }
    }

    /**
     * Validate an R2 bucket name before inserting it in a fixed API path.
     *
     * @param  mixed  $value  Candidate bucket name.
     * @return string Validated bucket name.
     */
    public function r2BucketName(mixed $value): string
    {
        if (! is_string($value) || ! preg_match('/\A[a-z0-9][a-z0-9-]{1,61}[a-z0-9]\z/', $value)) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare.api.enter-an-r2-bucket-name-of-3'));
        }

        return $value;
    }

    /**
     * Select the appropriate R2 management credential without exposing its value.
     *
     * @param  Integration  $integration  Current or unsaved integration.
     * @param  bool  $write  Whether this operation creates a resource.
     * @return string The validated management token.
     */
    public function r2ManagementToken(Integration $integration, bool $write = false): string
    {
        $credentials = $integration->credentials ?? [];
        $primary = $write ? 'write_token' : 'token';
        $fallback = $write ? 'token' : 'write_token';
        $token = $credentials[$primary] ?? null;
        if ($token === null || $token === '') {
            $token = $credentials[$fallback] ?? null;
        }
        if (! is_string($token) || $token === '' || preg_match('/[\x00-\x20\x7f]/', $token)) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare.api.configure-a-cloudflare-api-token-with-r2'));
        }

        return $token;
    }

    /**
     * Call an internally constructed R2 management endpoint without domain gating.
     *
     * @param  Integration  $integration  Unsaved or saved integration credentials.
     * @param  string  $method  GET or POST.
     * @param  string  $path  Validated fixed provider path.
     * @param  array<string, mixed>  $data  Request body.
     * @return array<string, mixed> Cloudflare result.
     */
    private function r2Request(Integration $integration, string $method, string $path, array $data = []): array
    {
        $token = $this->r2ManagementToken($integration, $method === 'POST');
        try {
            $request = Http::acceptJson()->withToken($token)->timeout(10)->withoutRedirecting();
            $url = 'https://api.cloudflare.com/client/v4'.$path;
            $response = $method === 'POST' ? $request->post($url, $data) : $request->get($url, $data);
        } catch (ConnectionException) {
            throw new CloudflareOperationException($method === 'POST'
                ? Copy::text('messages.cloudflare.api.cloudflare-timed-out-or-could-not-be')
                : Copy::text('messages.cloudflare.api.could-not-verify-r2-bucket-privacy-check'));
        }
        if (! $response->successful() || $response->json('success') !== true || ! is_array($response->json('result'))) {
            $missingBucket = $response->status() === 404 && $response->json('success') === false
                && collect($response->json('errors', []))->contains(fn ($error): bool => is_array($error) && ($error['code'] ?? null) === 10006);
            throw new CloudflareOperationException(($method === 'POST'
                ? Copy::text('messages.shared.runtime.cloudflare-bucket-unconfirmed')
                : Copy::text('messages.shared.runtime.cloudflare-bucket-read-failed')).$this->failureDiagnostic($response), $missingBucket ? 10006 : 0);
        }

        return $response->json('result');
    }

    /**
     * Retrieve a connector credential without displaying or persisting it in public metadata.
     *
     * @param  string  $account  The validated account identifier.
     * @param  string  $id  The validated tunnel identifier.
     * @return string The remotely managed tunnel token.
     */
    public function tunnelToken(string $account, string $id): string
    {
        $account = $this->identifier($account, '/\A[a-f0-9]{32}\z/i');
        $id = $this->identifier($id, '/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/i');
        $response = $this->send('GET', "/accounts/$account/cfd_tunnel/$id/token", [], true);
        $token = $response->json('result');
        if (! $response->successful() || $response->json('success') !== true || ! is_string($token)
            || strlen($token) < 20 || strlen($token) > 16384 || preg_match('/[\x00-\x20\x7f]/', $token)) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare.api.cloudflare-did-not-return-a-valid-connector'));
        }

        return $token;
    }

    /**
     * Describe provider failures using only status and numeric codes, never raw messages.
     *
     * @param  Response  $response  Failed provider response.
     * @return string Safe operator diagnostics.
     */
    private function failureDiagnostic(Response $response): string
    {
        $codes = collect($response->json('errors', []))
            ->filter(fn ($error) => is_array($error) && is_int($error['code'] ?? null))
            ->pluck('code')->unique()->take(5)->implode(', ');

        return ' HTTP '.$response->status().($codes !== '' ? '; Cloudflare error codes: '.$codes : '').'.';
    }

    /**
     * Send a provider request without following redirects or exposing API credentials in errors.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The fixed provider API path.
     * @param  array<string, mixed>  $data  Request data.
     * @param  bool  $write  Whether write credentials are required.
     * @param  string|null  $readToken  Unsaved credential for a read-only request.
     * @return Response The provider response.
     */
    private function send(string $method, string $path, array $data, bool $write, #[\SensitiveParameter] ?string $readToken = null, #[\SensitiveParameter] ?string $probeToken = null): Response
    {
        $integration = Integration::where('provider', 'cloudflare')->first();
        if (($integration?->settings['cleanup_pending'] ?? false)
            && ! in_array($method, ['GET', 'DELETE'], true)
            && ! ($method === 'PUT' && preg_match('~\A/accounts/[a-f0-9]{32}/cfd_tunnel/[a-f0-9-]{36}/configurations\z~', $path))) {
            throw new CloudflareOperationException(Copy::text('pages.integrations.cloudflare.cleanup-pending'));
        }
        if ($readToken !== null && ($method !== 'GET' || $write || $readToken === '' || preg_match('/[\x00-\x20\x7f]/', $readToken))) {
            throw new CloudflareOperationException(Copy::text('messages.cloudflare.api.a-valid-read-credential-is-required-for'));
        }
        $zoneToken = null;
        if ($probeToken === null && $readToken === null && preg_match('#\A/zones/([a-f0-9]{32})(?:/dns_records(?:/[a-f0-9]{32})?)?\z#i', $path, $match)) {
            $id = strtolower($match[1]);
            $zoneToken = $integration?->credentials['zone_tokens'][$id]
                ?? (($integration?->settings['hosting_zones'][$id]['dns_verified'] ?? false) ? ($integration->credentials['token'] ?? null) : null);
            if ($zoneToken !== null) {
                $this->setting('account_id');
                if ($write && ! $this->provisioningEnabled()) {
                    throw new CloudflareOperationException(Copy::text('messages.cloudflare.api.enable-the-cloudflare-integration-before-performing-provider'));
                }
            }
        }
        $token = $probeToken ?? $readToken ?? $zoneToken ?? $this->token($write);
        try {
            $request = Http::acceptJson()->withToken($token)->timeout(10)->withoutRedirecting();
            $url = 'https://api.cloudflare.com/client/v4'.$path;
            $response = match ($method) {
                'GET' => $request->get($url, $data),
                'POST' => $request->post($url, $data),
                'PUT' => $request->put($url, $data),
                'PATCH' => $request->patch($url, $data),
                'DELETE' => $request->delete($url),
                default => throw new CloudflareOperationException(Copy::text('messages.cloudflare.api.unsupported-cloudflare-request-method')),
            };
        } catch (ConnectionException $exception) {
            throw new CloudflareOperationException($write
                ? Copy::text('messages.cloudflare.api.cloudflare-could-not-be-reached-or-timed')
                : Copy::text('messages.cloudflare.api.could-not-connect-to-cloudflare-check-connectivity'), previous: $exception);
        }

        return $response;
    }
}
