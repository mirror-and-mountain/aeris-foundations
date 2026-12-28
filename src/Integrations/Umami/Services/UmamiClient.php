<?php

namespace MM\Aeris\Integrations\Umami\Services;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class UmamiClient
{
    public const DEFAULT_USERNAME = 'admin';

    public const DEFAULT_PASSWORD = 'umami';

    private const TOKEN_CACHE = 'aeris.analytics.admin-token';

    /**
     * Create the Umami administration client.
     *
     * @param  Umami  $umami  Resolved Umami connection.
     * @return void
     */
    public function __construct(private Umami $umami) {}

    /**
     * Sign in as the configured administrator, rotating Umami's first-boot password when needed.
     *
     * @param  bool  $fresh  Ignore the cached token.
     * @return string The administrator's bearer token.
     *
     * @throws RuntimeException When Umami is unconfigured or rejects the credentials.
     */
    public function adminToken(bool $fresh = false): string
    {
        $credentials = $this->credentials();
        $key = self::TOKEN_CACHE.':'.hash('sha256', implode("\0", [$credentials['url'], $credentials['username'], $credentials['password']]));
        $cached = $fresh ? null : Cache::get($key);
        if (is_string($cached)) {
            try {
                return Crypt::decryptString($cached);
            } catch (DecryptException) {
                Cache::forget($key);
            }
        }
        $login = $this->attempt($credentials['username'], $credentials['password']);
        if ($login === null && $credentials['username'] === self::DEFAULT_USERNAME && $credentials['password'] !== self::DEFAULT_PASSWORD) {
            $initial = $this->attempt(self::DEFAULT_USERNAME, self::DEFAULT_PASSWORD);
            if ($initial !== null && $initial['admin']) {
                $this->send($initial['token'], 'POST', '/api/users/'.$initial['user_id'], ['password' => $credentials['password']])->throw();
                $login = $this->attempt($credentials['username'], $credentials['password']);
            }
        }
        if ($login === null || ! $login['admin']) {
            throw new RuntimeException('Umami did not accept the administrator credentials.');
        }
        Cache::put($key, Crypt::encryptString($login['token']), now()->addHours(12));

        return $login['token'];
    }

    /**
     * Sign in as a provisioned user.
     *
     * @param  string  $username  Umami username.
     * @param  string  $password  Umami password.
     * @return string The user's bearer token.
     *
     * @throws RuntimeException When Umami rejects the credentials.
     */
    public function login(string $username, #[\SensitiveParameter] string $password): string
    {
        $login = $this->attempt($username, $password);
        if ($login === null) {
            throw new RuntimeException('Umami did not accept the analytics account credentials.');
        }

        return $login['token'];
    }

    /**
     * Call the Umami API as the administrator, signing in again once if the token was rejected.
     *
     * @param  string  $method  HTTP method.
     * @param  string  $path  API path beginning with /api/.
     * @param  array<string, mixed>  $data  JSON body or query parameters.
     * @return Response The raw response for status-specific handling.
     *
     * @throws RuntimeException When Umami cannot be reached.
     */
    public function request(string $method, string $path, array $data = []): Response
    {
        $response = $this->send($this->adminToken(), $method, $path, $data);
        if ($response->status() === 401) {
            $response = $this->send($this->adminToken(true), $method, $path, $data);
        }

        return $response;
    }

    /**
     * Call the Umami API as the administrator and require a JSON success response.
     *
     * @param  string  $method  HTTP method.
     * @param  string  $path  API path beginning with /api/.
     * @param  array<string, mixed>  $data  JSON body or query parameters.
     * @return array<mixed> Decoded response body.
     *
     * @throws RuntimeException When Umami rejects the request.
     */
    public function json(string $method, string $path, array $data = []): array
    {
        $response = $this->request($method, $path, $data);
        if (! $response->successful()) {
            throw new RuntimeException('Umami rejected '.$method.' '.preg_replace('/[0-9a-f-]{36}/', ':id', $path).' with HTTP '.$response->status().'.');
        }
        $body = $response->json();

        return is_array($body) ? $body : [];
    }

    /**
     * Read every page of a paged Umami list.
     *
     * @param  string  $path  API path beginning with /api/.
     * @return array<int, array<string, mixed>> All rows.
     */
    public function all(string $path): array
    {
        $rows = [];
        for ($page = 1; $page <= 100; $page++) {
            $body = $this->json('GET', $path, ['page' => $page, 'pageSize' => 200]);
            $data = is_array($body['data'] ?? null) ? $body['data'] : [];
            array_push($rows, ...array_values(array_filter($data, 'is_array')));
            if (count($data) < 200 || count($rows) >= (int) ($body['count'] ?? 0)) {
                break;
            }
        }

        return $rows;
    }

    /**
     * Resolve the configured connection or fail clearly.
     *
     * @return array{source: string, url: string, public_url: string, username: string, password: string}
     *
     * @throws RuntimeException When Umami is not configured.
     */
    private function credentials(): array
    {
        return $this->umami->credentials() ?? throw new RuntimeException('Umami is not configured.');
    }

    /**
     * Try one username and password.
     *
     * @param  string  $username  Umami username.
     * @param  string  $password  Umami password.
     * @return array{token: string, user_id: string, admin: bool}|null Null when Umami rejects the credentials.
     *
     * @throws RuntimeException When Umami cannot be reached or answers unexpectedly.
     */
    private function attempt(string $username, #[\SensitiveParameter] string $password): ?array
    {
        try {
            $response = $this->http()->post($this->credentials()['url'].'/api/auth/login', ['username' => $username, 'password' => $password]);
        } catch (ConnectionException $exception) {
            throw new RuntimeException('Umami could not be reached.', 0, $exception);
        }
        if (in_array($response->status(), [400, 401, 403], true)) {
            return null;
        }
        $body = $response->json();
        if (! $response->successful() || ! is_array($body)) {
            throw new RuntimeException('Umami sign-in failed with HTTP '.$response->status().'.');
        }
        $token = $body['token'] ?? null;
        $userId = $body['user']['id'] ?? null;
        if (! is_string($token) || $token === '' || strlen($token) > 8192 || ! is_string($userId) || ! self::validId($userId)) {
            return null;
        }

        return ['token' => $token, 'user_id' => $userId, 'admin' => ($body['user']['isAdmin'] ?? false) === true];
    }

    /**
     * Send an authenticated request.
     *
     * @param  string  $token  Bearer token.
     * @param  string  $method  HTTP method.
     * @param  string  $path  API path beginning with /api/.
     * @param  array<string, mixed>  $data  JSON body or query parameters.
     * @return Response
     *
     * @throws RuntimeException When Umami cannot be reached.
     */
    private function send(#[\SensitiveParameter] string $token, string $method, string $path, array $data = []): Response
    {
        if (! str_starts_with($path, '/api/')) {
            throw new RuntimeException('Invalid Umami API path.');
        }
        $url = $this->credentials()['url'].$path;
        $request = $this->http()->withToken($token);

        try {
            return match ($method) {
                'GET' => $request->get($url, $data),
                'DELETE' => $request->delete($url),
                default => $request->send($method, $url, ['json' => $data]),
            };
        } catch (ConnectionException $exception) {
            throw new RuntimeException('Umami could not be reached.', 0, $exception);
        }
    }

    /**
     * Build a bounded JSON request that never follows redirects.
     *
     * @return PendingRequest
     */
    private function http(): PendingRequest
    {
        return Http::timeout(10)->connectTimeout(3)->acceptJson()->asJson()->withoutRedirecting();
    }

    /**
     * Accept a UUID as Umami issues it.
     *
     * @param  mixed  $id  Candidate identifier.
     * @return bool
     */
    public static function validId(mixed $id): bool
    {
        return is_string($id) && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $id) === 1;
    }
}
