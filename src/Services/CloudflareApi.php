<?php

namespace MM\Aeris\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use MM\Aeris\Models\Integration;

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
            if (! $integration->enabled) {
                throw new CloudflareOperationException('The Cloudflare integration is disabled.');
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

        return $integration?->enabled === true && ($integration->settings['automatic_domains'] ?? false) === true;
    }

    /**
     * Resolve the explicit write-operation gate.
     *
     * @return bool Whether provider mutations are enabled.
     */
    public function provisioningEnabled(): bool
    {
        $integration = Integration::where('provider', 'cloudflare')->first();

        return $integration === null ? (bool) config('aeris.cloudflare_provisioning_enabled') : $integration->enabled;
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
            throw new CloudflareOperationException('Configure valid Cloudflare account and zone identifiers and enter a valid resource ID.');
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
            throw new CloudflareOperationException('Enable the Cloudflare integration before performing provider mutations.');
        }
        $token = $this->setting($write ? 'write_token' : 'token');
        if (! is_string($token) || $token === '' || preg_match('/[\x00-\x20\x7f]/', $token)) {
            throw new CloudflareOperationException($write
                ? 'Configure a Cloudflare API token with the required write permissions.'
                : 'Configure a Cloudflare API token with read permissions.');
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
     * @return array<string, mixed>
     */
    public function request(string $method, string $path, array $data = [], bool $write = false): array
    {
        $response = $this->send($method, $path, $data, $write);
        $body = $response->json();
        if ($method === 'DELETE' && $response->successful() && is_array($body)
            && ! array_key_exists('success', $body) && is_string($body['id'] ?? null)) {
            return $body;
        }
        if (! $response->successful() || $response->json('success') !== true || ! is_array($response->json('result'))) {
            $codes = collect($response->json('errors', []))
                ->filter(fn ($error) => is_array($error) && is_int($error['code'] ?? null))
                ->pluck('code')->unique()->take(5)->implode(', ');
            $diagnostic = ' HTTP '.$response->status().($codes !== '' ? '; Cloudflare error codes: '.$codes : '').'.';
            throw new CloudflareOperationException(($write
                ? 'Cloudflare did not confirm the operation. Inspect Cloudflare before retrying.'
                : 'Cloudflare could not return the resource. Check the ID, token permissions, and Cloudflare dashboard.').$diagnostic);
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
            throw new CloudflareOperationException('Cloudflare did not return a valid connector credential.');
        }

        return $token;
    }

    /**
     * Send a provider request without following redirects or exposing API credentials in errors.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The fixed provider API path.
     * @param  array<string, mixed>  $data  Request data.
     * @param  bool  $write  Whether write credentials are required.
     * @return Response The provider response.
     */
    private function send(string $method, string $path, array $data, bool $write): Response
    {
        $token = $this->token($write);
        try {
            $request = Http::acceptJson()->withToken($token)->timeout(10)->withoutRedirecting();
            $url = 'https://api.cloudflare.com/client/v4'.$path;
            $response = match ($method) {
                'GET' => $request->get($url, $data),
                'POST' => $request->post($url, $data),
                'PUT' => $request->put($url, $data),
                'DELETE' => $request->delete($url),
                default => throw new CloudflareOperationException('Unsupported Cloudflare request method.'),
            };
        } catch (ConnectionException $exception) {
            throw new CloudflareOperationException($write
                ? 'Cloudflare could not be reached or timed out; the operation may have completed. Inspect Cloudflare before retrying.'
                : 'Could not connect to Cloudflare; check connectivity and retry.', previous: $exception);
        }

        return $response;
    }
}
