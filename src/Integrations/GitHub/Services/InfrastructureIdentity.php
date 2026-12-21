<?php

namespace MM\Aeris\Integrations\GitHub\Services;

use DomainException;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;
use stdClass;
use UnexpectedValueException;

class InfrastructureIdentity
{
    /**
     * Authenticate one pinned GitHub Actions run against its portal dispatch journal.
     *
     * @param  string  $token  Short-lived GitHub OIDC token.
     * @return stdClass Confirmed provisioning run.
     */
    public function authenticate(#[\SensitiveParameter] string $token): stdClass
    {
        if (strlen($token) > 8192 || ! preg_match('/\A[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\z/', $token)) {
            throw new RuntimeException('Invalid provisioning identity.');
        }
        $header = json_decode(JWT::urlsafeB64Decode(explode('.', $token, 2)[0]), true);
        if (! is_array($header) || ($header['alg'] ?? null) !== 'RS256'
            || ! is_string($header['kid'] ?? null) || $header['kid'] === '' || strlen($header['kid']) > 128) {
            throw new RuntimeException('Invalid provisioning identity.');
        }
        try {
            $response = Http::acceptJson()->connectTimeout(5)->timeout(10)->withoutRedirecting()
                ->get('https://token.actions.githubusercontent.com/.well-known/jwks');
        } catch (ConnectionException) {
            throw new RuntimeException('GitHub provisioning identity could not be verified.', 503);
        }
        $body = $response->body();
        $jwks = $response->json();
        if (! $response->ok() || strlen($body) > 262144 || ! is_array($jwks) || ! is_array($jwks['keys'] ?? null)
            || ! array_is_list($jwks['keys']) || count($jwks['keys']) < 1 || count($jwks['keys']) > 20) {
            throw new RuntimeException('GitHub provisioning identity could not be verified.', 503);
        }
        $keys = [];
        foreach ($jwks['keys'] as $key) {
            if (! is_array($key)) {
                throw new RuntimeException('GitHub provisioning identity could not be verified.', 503);
            }
            if (($key['kty'] ?? null) !== 'RSA' || ($key['alg'] ?? null) !== 'RS256' || ($key['use'] ?? null) !== 'sig') {
                continue;
            }
            if (! is_string($key['kid'] ?? null)
                || $key['kid'] === '' || strlen($key['kid']) > 128 || isset($keys[$key['kid']])) {
                throw new RuntimeException('GitHub provisioning identity could not be verified.', 503);
            }
            $keys[$key['kid']] = $key;
        }
        try {
            $claims = JWT::decode($token, JWK::parseKeySet(['keys' => array_values($keys)]));
        } catch (InvalidArgumentException|UnexpectedValueException|DomainException) {
            throw new RuntimeException('Invalid provisioning identity.');
        }
        $audience = $claims->aud ?? null;
        $prefix = 'aeris-provisioning:';
        $id = is_string($audience) && str_starts_with($audience, $prefix) ? substr($audience, strlen($prefix)) : null;
        if (! is_string($id) || ! Str::isUuid($id)) {
            throw new RuntimeException('Invalid provisioning identity.');
        }
        $run = DB::table('infrastructure_runs')->where('id', $id)->first();
        $subjects = [];
        if ($run) {
            $environment = str_replace(':', '%3A', $run->environment);
            $subjects[] = 'repo:'.$run->repository.':environment:'.$environment;
            $ownerId = $claims->repository_owner_id ?? null;
            $repositoryId = $claims->repository_id ?? null;
            if (is_string($ownerId) && preg_match('/\A[1-9][0-9]*\z/', $ownerId)
                && is_string($repositoryId) && preg_match('/\A[1-9][0-9]*\z/', $repositoryId)) {
                [$owner, $repository] = explode('/', $run->repository, 2);
                $subjects[] = 'repo:'.$owner.'@'.$ownerId.'/'.$repository.'@'.$repositoryId.':environment:'.$environment;
            }
        }
        $now = time();
        if (! $run || ! is_int($claims->iat ?? null) || ! is_int($claims->nbf ?? null)
            || ! is_int($claims->exp ?? null) || $claims->iat > $now || $claims->iat < $now - 600
            || $claims->nbf > $now || $claims->nbf >= $claims->exp
            || $claims->exp <= $now || $claims->exp > $claims->iat + 600
            || ! is_string($claims->jti ?? null) || $claims->jti === '' || strlen($claims->jti) > 255
            || ($claims->iss ?? null) !== 'https://token.actions.githubusercontent.com'
            || ($claims->event_name ?? null) !== 'workflow_dispatch'
            || ($claims->repository ?? null) !== $run->repository || ($claims->environment ?? null) !== $run->environment
            || ! in_array($claims->sub ?? null, $subjects, true)
            || ! is_string($claims->workflow_ref ?? null)
            || ! str_starts_with($claims->workflow_ref, $run->repository.'/.github/workflows/'.$run->workflow.'@')
            || ! ctype_digit((string) $run->run_id) || ($claims->run_id ?? null) !== (string) $run->run_id
            || ($claims->run_attempt ?? null) !== '1' || ($run->operation ?? null) !== 'provision'
            || ! in_array($run->status, ['queued', 'in_progress', 'waiting', 'requested', 'success', 'failure',
                'cancelled', 'timed_out', 'action_required', 'neutral', 'skipped', 'stale', 'startup_failure'], true)) {
            throw new RuntimeException('Invalid provisioning identity.');
        }
        $commit = $this->commit($run);
        if (($claims->sha ?? null) !== $commit || ($claims->workflow_sha ?? null) !== $commit) {
            throw new RuntimeException('Invalid provisioning identity.');
        }

        return $run;
    }

    /**
     * Use the commit recorded for the run, reading it from GitHub (never from the token) when dispatch could not record it.
     *
     * @param  stdClass  $run  Journaled provisioning run.
     * @return string Full commit SHA GitHub ran.
     */
    private function commit(stdClass $run): string
    {
        $commit = $run->commit_sha ?? null;
        if (is_string($commit) && preg_match('/\A[a-f0-9]{40}\z/', $commit)) {
            return $commit;
        }
        $github = app(InfrastructureActions::class);
        try {
            $commit = $github->run((int) $run->run_id, $github->target($run))['commit'];
        } catch (ValidationException) {
            $commit = null;
        }
        if ($commit === null) {
            throw new RuntimeException('GitHub provisioning identity could not be verified.', 503);
        }
        DB::table('infrastructure_runs')->where('id', $run->id)->whereNull('commit_sha')->update(['commit_sha' => $commit]);
        $run->commit_sha = DB::table('infrastructure_runs')->where('id', $run->id)->value('commit_sha');

        return $run->commit_sha;
    }
}
