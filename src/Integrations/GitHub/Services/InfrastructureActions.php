<?php

namespace MM\Aeris\Integrations\GitHub\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Support\Copy;

class InfrastructureActions
{
    /**
     * Limit dispatch to the operator-configured workflow, never a submitted URL.
     *
     * @return array<string, string>
     */
    public function target(): array
    {
        $config = config('aeris.github_infrastructure');
        $rules = [
            'repository' => '~^[a-zA-Z0-9-]+/[a-zA-Z0-9_-][a-zA-Z0-9._-]{0,99}$~D',
            'workflow' => '~^[a-zA-Z0-9_-][a-zA-Z0-9._-]*\.ya?ml$~D',
            'ref' => '~^[a-zA-Z0-9_-][a-zA-Z0-9._/-]*$~D',
            'environment' => '~^[a-zA-Z0-9_-][a-zA-Z0-9._ -]*$~D',
        ];
        foreach ($rules as $name => $pattern) {
            if (! preg_match($pattern, (string) ($config[$name] ?? '')) || strlen($config[$name]) > 255) {
                throw $this->error('configuration');
            }
        }

        return array_intersect_key($config, $rules);
    }

    /**
     * Exchange a short-lived RS256 app assertion for one repository's Actions permission.
     *
     * @return PendingRequest
     */
    private function client(): PendingRequest
    {
        $config = config('aeris.github_infrastructure');
        $repository = $this->target()['repository'];
        $path = $config['key_path'] ?? '';
        if (! ctype_digit((string) ($config['app_id'] ?? '')) || ! ctype_digit((string) ($config['installation_id'] ?? ''))
            || ! is_file($path) || ! is_readable($path)) {
            throw $this->error('configuration');
        }
        $key = openssl_pkey_get_private(file_get_contents($path));
        if (! $key || openssl_pkey_get_details($key)['type'] !== OPENSSL_KEYTYPE_RSA) {
            throw $this->error('configuration');
        }
        $encode = static fn (string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
        $now = time();
        $payload = $encode('{"alg":"RS256","typ":"JWT"}').'.'.$encode(json_encode([
            'iat' => $now - 60, 'exp' => $now + 480, 'iss' => (string) $config['app_id'],
        ], JSON_THROW_ON_ERROR));
        if (! openssl_sign($payload, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw $this->error('configuration');
        }
        $http = Http::baseUrl('https://api.github.com')->accept('application/vnd.github+json')
            ->withHeaders(['X-GitHub-Api-Version' => '2026-03-10'])->withoutRedirecting()->connectTimeout(5)->timeout(12);
        try {
            $response = $http->withToken($payload.'.'.$encode($signature))
                ->post('/app/installations/'.$config['installation_id'].'/access_tokens', [
                    'repositories' => [explode('/', $repository)[1]], 'permissions' => ['actions' => 'write'],
                ]);
        } catch (ConnectionException) {
            throw $this->error('authentication');
        }
        $token = $response->json('token');
        if (! $response->created() || ! is_string($token) || $token === '') {
            throw $this->error('authentication');
        }

        return $http->withToken($token);
    }

    /**
     * Dispatch once and require GitHub's correlated run identifier.
     *
     * @param  array<string, string>  $inputs  Non-secret workflow inputs.
     * @return int
     */
    public function dispatch(array $inputs): int
    {
        $target = $this->target();
        $client = $this->client();
        try {
            $response = $client->post("/repos/{$target['repository']}/actions/workflows/{$target['workflow']}/dispatches",
                ['ref' => $target['ref'], 'inputs' => $inputs]);
        } catch (ConnectionException) {
            throw $this->error('uncertain');
        }
        $id = $response->json('workflow_run_id');
        if (! $response->ok() || ! is_int($id) || $id < 1) {
            throw $this->error($response->clientError() ? 'rejected' : 'uncertain');
        }

        return $id;
    }

    /**
     * Read a recorded run from the configured repository.
     *
     * @param  int  $id  GitHub workflow run ID.
     * @return string
     */
    public function status(int $id): string
    {
        $repo = $this->target()['repository'];
        try {
            $response = $this->client()->get("/repos/{$repo}/actions/runs/{$id}");
        } catch (ConnectionException) {
            throw $this->error('refresh');
        }
        $status = $response->json('conclusion') ?? $response->json('status');
        if (! $response->ok() || $response->json('id') !== $id || ! is_string($status)
            || ! preg_match('/^[a-z_]{1,32}$/D', $status)) {
            throw $this->error('refresh');
        }

        return $status;
    }

    /**
     * Keep tokens and remote response bodies out of the portal.
     *
     * @param  string  $reason  Local error key.
     * @return ValidationException
     */
    private function error(string $reason): ValidationException
    {
        return ValidationException::withMessages(['github' => Copy::text('messages.infrastructure-runs.'.$reason)]);
    }
}
