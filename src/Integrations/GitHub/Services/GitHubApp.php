<?php

namespace MM\Aeris\Integrations\GitHub\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use MM\Aeris\Integrations\Models\Integration;

class GitHubApp
{
    /**
     * Resolve the saved GitHub integration, falling back to environment settings for existing installs.
     *
     * @return array{source: string, app_id: string, installation_id: string, private_key: string}|null
     */
    public function credentials(): ?array
    {
        $record = Schema::hasTable('integrations') ? Integration::where('provider', 'github')->first() : null;
        if ($record?->enabled) {
            $settings = $record->settings ?? [];
            $credentials = [
                'source' => 'integration',
                'app_id' => (string) ($settings['app_id'] ?? ''),
                'installation_id' => (string) ($settings['installation_id'] ?? ''),
                'private_key' => (string) ($record->credentials['private_key'] ?? ''),
            ];
        } else {
            $config = config('aeris.github_infrastructure');
            $path = (string) ($config['key_path'] ?? '');
            $credentials = [
                'source' => 'environment',
                'app_id' => (string) ($config['app_id'] ?? ''),
                'installation_id' => (string) ($config['installation_id'] ?? ''),
                'private_key' => $path !== '' && is_file($path) && is_readable($path) ? (string) file_get_contents($path) : '',
            ];
        }

        return self::validId($credentials['app_id']) && self::validKey($credentials['private_key']) ? $credentials : null;
    }

    /**
     * Return the connector used when a profile or legacy preparation does not select one.
     *
     * @return object|null Stored provisioning connector row.
     */
    public function defaultConnector(): ?object
    {
        if (! Schema::hasTable('integrations') || ! Schema::hasTable('provisioning_connectors')) {
            return null;
        }
        $record = Integration::where('provider', 'github')->first();
        $id = $record?->enabled ? ($record->settings['default_connector_id'] ?? null) : null;

        return is_int($id) ? DB::table('provisioning_connectors')->where('id', $id)->first() : null;
    }

    /**
     * Check a numeric GitHub identifier.
     *
     * @param  string  $value  Candidate App or installation ID.
     * @return bool
     */
    public static function validId(string $value): bool
    {
        return preg_match('/\A[1-9][0-9]{0,19}\z/', $value) === 1;
    }

    /**
     * Accept only an RSA private key, as issued for GitHub Apps.
     *
     * @param  string  $pem  Candidate PEM text.
     * @return bool
     */
    public static function validKey(#[\SensitiveParameter] string $pem): bool
    {
        if ($pem === '' || strlen($pem) > 16384) {
            return false;
        }
        $key = openssl_pkey_get_private($pem);

        return $key !== false && openssl_pkey_get_details($key)['type'] === OPENSSL_KEYTYPE_RSA;
    }

    /**
     * Sign a short-lived RS256 App assertion.
     *
     * @param  array{app_id: string, private_key: string}  $credentials  Resolved App credentials.
     * @return string|null Null when the key cannot sign.
     */
    public function assertion(#[\SensitiveParameter] array $credentials): ?string
    {
        $key = openssl_pkey_get_private($credentials['private_key']);
        if ($key === false) {
            return null;
        }
        $encode = static fn (string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
        $now = time();
        $payload = $encode('{"alg":"RS256","typ":"JWT"}').'.'.$encode(json_encode([
            'iat' => $now - 60, 'exp' => $now + 480, 'iss' => $credentials['app_id'],
        ], JSON_THROW_ON_ERROR));

        return openssl_sign($payload, $signature, $key, OPENSSL_ALGO_SHA256) ? $payload.'.'.$encode($signature) : null;
    }

    /**
     * Build a GitHub REST client that never follows redirects.
     *
     * @return PendingRequest
     */
    public function http(): PendingRequest
    {
        return Http::baseUrl('https://api.github.com')->accept('application/vnd.github+json')
            ->withHeaders(['X-GitHub-Api-Version' => '2026-03-10'])->withoutRedirecting()->connectTimeout(5)->timeout(12);
    }

    /**
     * Confirm the App ID, signing key and default installation without issuing a repository token.
     *
     * @return array{status: string, app: string|null, account: string|null}
     */
    public function check(): array
    {
        $credentials = $this->credentials();
        $assertion = $credentials === null ? null : $this->assertion($credentials);
        if ($assertion === null) {
            return ['status' => 'configuration', 'app' => null, 'account' => null];
        }
        try {
            $app = $this->http()->withToken($assertion)->get('/app');
            if (! $app->ok() || (string) $app->json('id') !== $credentials['app_id']) {
                return ['status' => 'app', 'app' => null, 'account' => null];
            }
            $slug = is_string($app->json('slug')) ? $app->json('slug') : null;
            if (! self::validId($credentials['installation_id'])) {
                return ['status' => 'installation', 'app' => $slug, 'account' => null];
            }
            $installation = $this->http()->withToken($assertion)->get('/app/installations/'.$credentials['installation_id']);
        } catch (ConnectionException) {
            return ['status' => 'unreachable', 'app' => null, 'account' => null];
        }
        if (! $installation->ok()) {
            return ['status' => 'installation', 'app' => $slug, 'account' => null];
        }
        $account = $installation->json('account.login');

        return ['status' => 'ready', 'app' => $slug, 'account' => is_string($account) ? $account : null];
    }
}
