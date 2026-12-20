<?php

namespace MM\Aeris\Integrations\GitHub\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Support\Copy;

class InfrastructureActions
{
    /**
     * Use the GitHub integration's App credentials.
     *
     * @param  GitHubApp  $app  GitHub App credentials and client.
     * @return void
     */
    public function __construct(private GitHubApp $app) {}

    private const RULES = [
        'repository' => '~^[a-zA-Z0-9-]+/[a-zA-Z0-9_-][a-zA-Z0-9._-]{0,99}$~D',
        'workflow' => '~^[a-zA-Z0-9_-][a-zA-Z0-9._-]*\.ya?ml$~D',
        'ref' => '~^[a-zA-Z0-9_-][a-zA-Z0-9._/-]*$~D',
        'environment' => '~^[a-zA-Z0-9_-][a-zA-Z0-9._ -]*$~D',
    ];

    /**
     * Resolve an operator-managed connector, or the default connector, never a submitted URL.
     *
     * @param  object|null  $connector  Stored provisioning connector row; null uses the GitHub integration's
     *                                  default connector, then the environment default.
     * @return array{repository: string, workflow: string, ref: string, environment: string, installation_id: string}
     */
    public function target(?object $connector = null): array
    {
        $connector ??= $this->app->defaultConnector();
        $source = $connector === null ? (array) config('aeris.github_infrastructure') : (array) $connector;
        $installation = (string) (($source['installation_id'] ?? null) ?: ($this->app->credentials()['installation_id'] ?? ''));
        if (! self::valid($source) || ! GitHubApp::validId($installation)) {
            throw $this->error('configuration');
        }

        return array_intersect_key($source, self::RULES) + ['installation_id' => $installation];
    }

    /**
     * Describe the target used by runs without a selected connector; credentials are checked on dispatch.
     *
     * @return array{repository: string, workflow: string, ref: string, environment: string}|null
     */
    public function defaultTarget(): ?array
    {
        $source = (array) ($this->app->defaultConnector() ?? config('aeris.github_infrastructure'));

        return self::valid($source) ? array_intersect_key($source, self::RULES) : null;
    }

    /**
     * Check a connector's repository, workflow, ref and environment formats.
     *
     * @param  array<string, mixed>  $target  Candidate target values.
     * @return bool
     */
    public static function valid(array $target): bool
    {
        foreach (self::RULES as $name => $pattern) {
            $value = $target[$name] ?? null;
            if (! is_string($value) || strlen($value) > 255 || ! preg_match($pattern, $value)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Build an authenticated client for one repository's Actions permission.
     *
     * @param  array<string, string>  $target  Resolved target with an installation ID.
     * @param  string  $access  Actions permission level: read or write.
     * @return PendingRequest
     */
    private function client(array $target, string $access = 'write'): PendingRequest
    {
        return $this->installationClient($target, $access) ?? throw $this->error('authentication');
    }

    /**
     * Exchange a short-lived RS256 app assertion for an installation token scoped to one repository.
     *
     * @param  array<string, string>  $target  Resolved target with an installation ID.
     * @param  string  $access  Actions permission level: read or write.
     * @return PendingRequest|null Null when GitHub refuses or cannot be reached; configuration faults still throw.
     */
    private function installationClient(array $target, string $access): ?PendingRequest
    {
        $credentials = $this->app->credentials();
        if ($credentials === null || ! GitHubApp::validId((string) ($target['installation_id'] ?? '')) || ! self::valid($target)) {
            throw $this->error('configuration');
        }
        $assertion = $this->app->assertion($credentials) ?? throw $this->error('configuration');
        $http = $this->app->http();
        try {
            $response = $http->withToken($assertion)
                ->post('/app/installations/'.$target['installation_id'].'/access_tokens', [
                    'repositories' => [explode('/', $target['repository'])[1]], 'permissions' => ['actions' => $access],
                ]);
        } catch (ConnectionException) {
            return null;
        }
        $token = $response->json('token');
        if (! $response->created() || ! is_string($token) || $token === '') {
            return null;
        }

        return $http->withToken($token);
    }

    /**
     * Dispatch once and require GitHub's correlated run identifier.
     *
     * @param  array<string, string>  $inputs  Non-secret workflow inputs.
     * @param  array<string, string>|null  $target  Resolved target; null uses the environment default.
     * @return int
     */
    public function dispatch(array $inputs, ?array $target = null): int
    {
        $target ??= $this->target();
        $client = $this->client($target);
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
     * Read a recorded run's status and the exact commit GitHub resolved its branch or tag to.
     *
     * @param  int  $id  GitHub workflow run ID.
     * @param  array<string, string>|null  $target  Recorded run target; null uses the environment default.
     * @return array{status: string, commit: string|null} Commit is null when GitHub has not reported a full SHA.
     */
    public function run(int $id, ?array $target = null): array
    {
        $target ??= $this->target();
        try {
            $response = $this->client($target, 'read')->get("/repos/{$target['repository']}/actions/runs/{$id}");
        } catch (ConnectionException) {
            throw $this->error('refresh');
        }
        $status = $response->json('conclusion') ?? $response->json('status');
        if (! $response->ok() || $response->json('id') !== $id || ! is_string($status)
            || ! preg_match('/^[a-z_]{1,32}$/D', $status)) {
            throw $this->error('refresh');
        }
        $commit = $response->json('head_sha');

        return ['status' => $status,
            'commit' => is_string($commit) && preg_match('/\A[a-f0-9]{40}\z/', $commit) ? $commit : null];
    }

    /**
     * Confirm the GitHub App can reach a connector repository and its active workflow without dispatching.
     *
     * @param  array<string, string>  $target  Resolved connector target.
     * @return array{status: string, visibility: string|null}
     */
    public function check(array $target): array
    {
        $client = $this->installationClient($target, 'read');
        if ($client === null) {
            return ['status' => 'installation', 'visibility' => null];
        }
        try {
            $repository = $client->get("/repos/{$target['repository']}");
            if (! $repository->ok() || $repository->json('full_name') === null
                || strcasecmp((string) $repository->json('full_name'), $target['repository']) !== 0) {
                return ['status' => 'repository', 'visibility' => null];
            }
            $visibility = $repository->json('private') === true ? 'private' : 'public';
            $workflow = $client->get("/repos/{$target['repository']}/actions/workflows/{$target['workflow']}");
            if (! $workflow->ok()) {
                return ['status' => 'workflow', 'visibility' => $visibility];
            }
            if ($workflow->json('state') !== 'active') {
                return ['status' => 'workflow_disabled', 'visibility' => $visibility];
            }
            $environment = $client->get("/repos/{$target['repository']}/environments/".rawurlencode($target['environment']));
        } catch (ConnectionException) {
            return ['status' => 'unreachable', 'visibility' => null];
        }

        return ['status' => $this->environmentStatus($environment), 'visibility' => $visibility];
    }

    /**
     * Classify a connector environment response; required reviewers would hold every automated run.
     *
     * @param  Response  $environment  GitHub environment response.
     * @return string
     */
    private function environmentStatus(Response $environment): string
    {
        if (! $environment->ok()) {
            return $environment->status() === 404 ? 'environment' : 'unreachable';
        }
        foreach ((array) $environment->json('protection_rules', []) as $rule) {
            if (is_array($rule) && ($rule['type'] ?? null) === 'required_reviewers') {
                return 'environment_reviewers';
            }
        }

        return 'ready';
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
