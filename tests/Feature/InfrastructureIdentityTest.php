<?php

namespace Tests\Feature;

use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use MM\Aeris\Integrations\GitHub\Services\InfrastructureIdentity;
use OpenSSLAsymmetricKey;
use RuntimeException;
use Tests\TestCase;

class InfrastructureIdentityTest extends TestCase
{
    use RefreshDatabase;

    private OpenSSLAsymmetricKey $key;

    private string $runId;

    private string $sha;

    /**
     * Create a pinned run and an isolated signing key.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.aeris_worker.local_portal_enabled' => true]);
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        $this->assertInstanceOf(OpenSSLAsymmetricKey::class, $key);
        $this->key = $key;
        $details = openssl_pkey_get_details($key);
        $this->assertIsArray($details);
        $encode = fn (string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
        Http::preventStrayRequests();
        Http::fake(['https://token.actions.githubusercontent.com/.well-known/jwks' => Http::response(['keys' => [[
            'kty' => 'RSA', 'use' => 'sig', 'alg' => 'RS256', 'kid' => 'test-key',
            'n' => $encode($details['rsa']['n']), 'e' => $encode($details['rsa']['e']),
        ]]])]);
        $pool = DB::table('worker_pools')->insertGetId(['name' => 'Test', 'mode' => 'shared']);
        $this->runId = (string) Str::uuid();
        $this->sha = str_repeat('a', 40);
        DB::table('infrastructure_runs')->insert(['id' => $this->runId, 'worker_pool_id' => $pool,
            'repository' => 'example/infra', 'workflow' => 'provision-worker.yml', 'ref' => $this->sha,
            'environment' => 'production', 'profile' => 'test', 'private_address' => '10.0.0.2/24',
            'preflight' => false, 'operation' => 'provision', 'run_id' => 12345, 'status' => 'queued',
            'profile_payload' => json_encode(['worker' => ['api_port' => 8443]], JSON_THROW_ON_ERROR),
            'created_at' => now(), 'updated_at' => now()]);
    }

    /**
     * Only the signed token for the exact journaled run authenticates.
     *
     * @return void
     */
    public function test_authenticates_a_pinned_journaled_workflow(): void
    {
        $run = app(InfrastructureIdentity::class)->authenticate($this->token());
        $this->assertSame($this->runId, $run->id);
        $this->assertSame(12345, $run->run_id);
    }

    /**
     * Reject claims that could bind another workflow, run, realm or request.
     *
     * @return void
     */
    public function test_rejects_untrusted_or_stale_workflow_claims(): void
    {
        foreach ([
            ['aud' => 'aeris-provisioning:'.Str::uuid()],
            ['iss' => 'https://other.example'],
            ['repository' => 'example/other'],
            ['environment' => 'other'],
            ['sub' => 'repo:example/infra:environment:other'],
            ['workflow_ref' => 'example/infra/.github/workflows/other.yml@refs/heads/main'],
            ['sha' => str_repeat('b', 40)],
            ['workflow_sha' => str_repeat('b', 40)],
            ['run_id' => '12346'],
            ['run_attempt' => '2'],
            ['event_name' => 'push'],
            ['iat' => time() - 700, 'nbf' => time() - 700, 'exp' => time() - 1],
            ['iat' => time() - 5, 'exp' => time() + 700],
        ] as $claims) {
            try {
                app(InfrastructureIdentity::class)->authenticate($this->token($claims));
                $this->fail('Invalid workflow claims must be rejected.');
            } catch (RuntimeException $exception) {
                $this->assertSame('Invalid provisioning identity.', $exception->getMessage());
            }
        }
        DB::table('infrastructure_runs')->where('id', $this->runId)->update(['ref' => 'main']);
        $this->expectException(RuntimeException::class);
        app(InfrastructureIdentity::class)->authenticate($this->token());
    }

    /**
     * Reject a token not signed by the published provider keys.
     *
     * @return void
     */
    public function test_rejects_an_invalid_signature(): void
    {
        $other = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        $this->assertInstanceOf(OpenSSLAsymmetricKey::class, $other);
        $this->expectException(RuntimeException::class);
        app(InfrastructureIdentity::class)->authenticate($this->token(key: $other));
    }

    /**
     * Do not inherit a looser JWT clock skew from another application integration.
     *
     * @return void
     */
    public function test_rejects_future_not_before_despite_global_jwt_leeway(): void
    {
        $previous = JWT::$leeway;
        JWT::$leeway = 60;
        try {
            $this->expectException(RuntimeException::class);
            app(InfrastructureIdentity::class)->authenticate($this->token(['nbf' => time() + 30]));
        } finally {
            JWT::$leeway = $previous;
        }
    }

    /**
     * Keep enrollment disabled and reject preview or unauthenticated callers.
     *
     * @return void
     */
    public function test_capabilities_require_a_pinned_live_run_and_do_not_claim_enrollment(): void
    {
        $url = '/api/v1/infrastructure/provisioning/capabilities';
        $this->getJson($url)->assertUnauthorized();
        $this->withToken($this->token())->getJson($url)->assertOk()
            ->assertJson(['contract_version' => 1, 'events' => true, 'enrollment' => false]);
        DB::table('infrastructure_runs')->where('id', $this->runId)->update(['operation' => 'preview']);
        $this->withToken($this->token())->getJson($url)->assertUnauthorized();
    }

    /**
     * Record ordered events once and reject altered or cross-run replays.
     *
     * @return void
     */
    public function test_events_are_bound_to_the_run_and_reconciled_idempotently(): void
    {
        $url = '/api/v1/infrastructure/provisioning/events';
        $poolId = DB::table('infrastructure_runs')->where('id', $this->runId)->value('worker_pool_id');
        $event = ['contract_version' => 1, 'event_id' => (string) Str::uuid(), 'request_id' => $this->runId,
            'pool_id' => $poolId, 'phase' => 'requested', 'provider' => 'katapult'];
        $this->withToken($this->token())->postJson($url, $event)->assertOk()
            ->assertJson(['accepted' => true, 'event_id' => $event['event_id']]);
        $this->withToken($this->token())->getJson($url.'/'.$event['event_id'])->assertOk()
            ->assertJson(['accepted' => true, 'event' => $event]);
        $this->withToken($this->token())->getJson($url.'/'.Str::uuid())->assertNotFound();
        $this->withToken($this->token())->postJson($url, array_reverse($event, true))->assertOk();
        $this->withToken($this->token())->postJson($url, array_replace($event, ['provider' => 'other']))->assertStatus(409);
        $this->withToken($this->token())->postJson($url, array_replace($event, ['event_id' => (string) Str::uuid()]))->assertStatus(409);
        $this->withToken($this->token())->postJson($url, array_replace($event, ['pool_id' => $poolId + 1]))->assertStatus(422);
        $this->withToken($this->token())->postJson($url, array_replace($event, [
            'event_id' => (string) Str::uuid(), 'phase' => 'installation_started',
            'provider_server_id' => 'server1', 'worker_api_url' => 'https://10.0.0.2:8443',
        ]))->assertStatus(409);
        $created = array_replace($event, ['event_id' => (string) Str::uuid(), 'phase' => 'infrastructure_created',
            'provider_server_id' => 'server1', 'worker_api_url' => 'https://10.0.0.2:8443']);
        $this->withToken($this->token())->postJson($url, array_replace($created, ['worker_api_url' => 'https://10.0.0.3:8443']))->assertStatus(422);
        $this->withToken($this->token())->postJson($url, $created)->assertOk();
        $started = array_replace($created, ['event_id' => (string) Str::uuid(), 'phase' => 'installation_started']);
        $this->withToken($this->token())->postJson($url, array_replace($started, ['provider_server_id' => 'server2']))->assertStatus(409);
        $this->withToken($this->token())->postJson($url, $started)->assertOk();
        $reported = array_replace($started, ['event_id' => (string) Str::uuid(), 'phase' => 'installation_reported']);
        $this->withToken($this->token())->postJson($url, $reported)->assertOk();
        $this->assertSame('installation_reported', DB::table('infrastructure_runs')->where('id', $this->runId)->value('provisioning_phase'));
        $this->assertDatabaseCount('infrastructure_run_events', 4);
        $this->assertDatabaseCount('worker_connections', 0);
        DB::table('infrastructure_runs')->where('id', $this->runId)->update(['status' => 'success']);
        $this->withToken($this->token())->getJson($url.'/'.$reported['event_id'])->assertOk();
        $this->withToken($this->token())->postJson($url, $reported)->assertOk();
        $this->withToken($this->token())->postJson($url, array_replace($event, [
            'event_id' => (string) Str::uuid(), 'phase' => 'failed', 'error_code' => 'failed',
        ]))->assertStatus(409);
    }

    /**
     * Build a short-lived signed GitHub-style token.
     *
     * @param  array<string, mixed>  $overrides  Claims to replace.
     * @param  OpenSSLAsymmetricKey|null  $key  Optional alternative signer.
     * @return string Signed test identity.
     */
    private function token(array $overrides = [], ?OpenSSLAsymmetricKey $key = null): string
    {
        $claims = ['iss' => 'https://token.actions.githubusercontent.com', 'aud' => 'aeris-provisioning:'.$this->runId,
            'sub' => 'repo:example/infra:environment:production', 'iat' => time() - 5, 'nbf' => time() - 5,
            'exp' => time() + 300, 'jti' => 'test-token', 'event_name' => 'workflow_dispatch',
            'repository' => 'example/infra', 'environment' => 'production',
            'workflow_ref' => 'example/infra/.github/workflows/provision-worker.yml@refs/heads/main',
            'sha' => $this->sha, 'workflow_sha' => $this->sha, 'run_id' => '12345', 'run_attempt' => '1'];

        return JWT::encode(array_replace($claims, $overrides), $key ?? $this->key, 'RS256', 'test-key');
    }
}
