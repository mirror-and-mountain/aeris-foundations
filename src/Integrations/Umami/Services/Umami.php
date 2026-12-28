<?php

namespace MM\Aeris\Integrations\Umami\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use MM\Aeris\Integrations\Models\Integration;
use RuntimeException;
use Throwable;

class Umami
{
    private const HEARTBEAT_CACHE = 'aeris.analytics.heartbeat';

    /**
     * Resolve the saved Umami connection, falling back to environment settings.
     *
     * @return array{source: string, url: string, public_url: string, username: string, password: string}|null
     */
    public function credentials(): ?array
    {
        $record = Schema::hasTable('integrations') ? Integration::where('provider', 'umami')->first() : null;
        if ($record?->enabled) {
            $settings = $record->settings ?? [];
            $credentials = [
                'source' => 'integration',
                'url' => (string) ($settings['url'] ?? ''),
                'public_url' => (string) ($settings['public_url'] ?? ''),
                'username' => (string) ($settings['username'] ?? ''),
                'password' => (string) ($record->credentials['password'] ?? ''),
            ];
        } else {
            $config = config('aeris.analytics');
            $credentials = [
                'source' => 'environment',
                'url' => (string) ($config['url'] ?? ''),
                'public_url' => (string) ($config['public_url'] ?? ''),
                'username' => (string) ($config['username'] ?? ''),
                'password' => (string) ($config['password'] ?? ''),
            ];
        }
        $credentials['url'] = rtrim($credentials['url'], '/');
        $credentials['public_url'] = rtrim($credentials['public_url'], '/');

        return self::validInternalUrl($credentials['url']) && self::validPublicUrl($credentials['public_url'])
            && self::validUsername($credentials['username']) && self::validPassword($credentials['password']) ? $credentials : null;
    }

    /**
     * Report whether a complete Umami connection is configured.
     *
     * @return bool
     */
    public function configured(): bool
    {
        return $this->credentials() !== null;
    }

    /**
     * Report whether Umami is configured and answered its heartbeat recently.
     *
     * @return bool
     */
    public function available(): bool
    {
        $credentials = $this->credentials();
        if ($credentials === null) {
            return false;
        }

        return (bool) Cache::remember(self::HEARTBEAT_CACHE.':'.hash('sha256', $credentials['url']), 60,
            fn (): bool => $this->heartbeat($credentials['url']));
    }

    /**
     * Get the public HTTPS origin browsers use for the dashboard and tracker.
     *
     * @return string|null Null when Umami is not configured.
     */
    public function publicUrl(): ?string
    {
        return $this->credentials()['public_url'] ?? null;
    }

    /**
     * Get the public tracker script URL production sites load.
     *
     * @return string|null Null when Umami is not configured.
     */
    public function scriptUrl(): ?string
    {
        $public = $this->publicUrl();

        return $public === null ? null : $public.'/script.js';
    }

    /**
     * Confirm Umami answers and accepts the administrator credentials.
     *
     * @return array{status: string} One of ready, configuration, unreachable or credentials.
     */
    public function check(): array
    {
        $credentials = $this->credentials();
        if ($credentials === null) {
            return ['status' => 'configuration'];
        }
        Cache::forget(self::HEARTBEAT_CACHE.':'.hash('sha256', $credentials['url']));
        if (! $this->available()) {
            return ['status' => 'unreachable'];
        }
        try {
            app(UmamiClient::class)->adminToken(true);
        } catch (Throwable) {
            return ['status' => 'credentials'];
        }

        return ['status' => 'ready'];
    }

    /**
     * Accept an HTTP(S) origin the portal can reach directly, without credentials, path or query.
     *
     * @param  string  $url  Candidate internal URL.
     * @return bool
     */
    public static function validInternalUrl(string $url): bool
    {
        $parts = parse_url($url);

        return strlen($url) <= 255 && is_array($parts) && in_array($parts['scheme'] ?? null, ['http', 'https'], true)
            && filled($parts['host'] ?? null) && ! isset($parts['user']) && ! isset($parts['pass'])
            && ! isset($parts['query']) && ! isset($parts['fragment']) && in_array($parts['path'] ?? '', ['', '/'], true);
    }

    /**
     * Accept the public HTTPS origin, matching the worker's tracker URL rules.
     *
     * @param  string  $url  Candidate public origin.
     * @return bool
     */
    public static function validPublicUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (strlen($url) > 255 || ! is_array($parts) || ($parts['scheme'] ?? null) !== 'https' || ! filled($parts['host'] ?? null)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port']) || isset($parts['query']) || isset($parts['fragment'])
            || ! in_array($parts['path'] ?? '', ['', '/'], true)) {
            return false;
        }
        $host = trim($parts['host'], '[]');

        return filter_var($host, FILTER_VALIDATE_IP) === false
            && preg_match('/\A(?=.{1,253}\z)[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+\z/i', $host) === 1;
    }

    /**
     * Accept an Umami username.
     *
     * @param  string  $username  Candidate username.
     * @return bool
     */
    public static function validUsername(string $username): bool
    {
        return preg_match('/\A[A-Za-z0-9._@-]{1,255}\z/', $username) === 1;
    }

    /**
     * Accept a password Umami will store.
     *
     * @param  string  $password  Candidate password.
     * @return bool
     */
    public static function validPassword(#[\SensitiveParameter] string $password): bool
    {
        return strlen($password) >= 8 && strlen($password) <= 255;
    }

    /**
     * Call the unauthenticated heartbeat endpoint.
     *
     * @param  string  $url  Internal Umami URL.
     * @return bool
     */
    private function heartbeat(string $url): bool
    {
        try {
            return Http::timeout(2)->connectTimeout(2)->acceptJson()->withoutRedirecting()->get($url.'/api/heartbeat')->successful();
        } catch (ConnectionException|RuntimeException) {
            return false;
        }
    }
}
