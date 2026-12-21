<?php

namespace Tests\Feature;

use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use MM\Aeris\Integrations\GitHub\Services\InfrastructureIdentity;
use MM\Aeris\Sites\Services\ResourceAllocations;
use MM\Aeris\Workers\Jobs\BuildProvisioningWorkerBundle;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Services\InfrastructureInstallationPolicy;
use MM\Aeris\Workers\Services\WorkerBundle;
use MM\Aeris\Workers\Services\WorkerBundleArchive;
use MM\Aeris\Workers\Services\WorkerPrivateFiles;
use Mockery;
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
            'repository' => 'example/infra', 'workflow' => 'provision-worker.yml', 'ref' => '1.x',
            'commit_sha' => $this->sha, 'environment' => 'production', 'profile' => 'test', 'private_address' => '10.0.0.2/24',
            'preflight' => false, 'operation' => 'provision', 'run_id' => 12345, 'status' => 'queued',
            'profile_payload' => json_encode(['schema_version' => 1, 'pool_mode' => 'shared', 'system_disk_gb' => 80,
                'worker' => ['api_port' => 8443, 'site_cpu_millis' => 3600, 'site_memory_mb' => 7373,
                    'site_disk_mb' => 60000]], JSON_THROW_ON_ERROR),
            'release_snapshot' => json_encode($this->releaseSelection(), JSON_THROW_ON_ERROR),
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
     * Accept GitHub's immutable subject only when its names and IDs match the signed claims.
     *
     * @return void
     */
    public function test_authenticates_immutable_github_subjects(): void
    {
        $claims = ['repository_owner_id' => '123', 'repository_id' => '456',
            'sub' => 'repo:example@123/infra@456:environment:production'];
        $run = app(InfrastructureIdentity::class)->authenticate($this->token($claims));
        $this->assertSame($this->runId, $run->id);

        foreach ([
            ['repository_owner_id' => '124'],
            ['repository_id' => '457'],
            ['repository_owner_id' => null],
            ['repository_id' => '456:environment:test'],
            ['sub' => 'repo:other@123/infra@456:environment:production'],
            ['sub' => 'repo:example@123/infra@456:environment:other'],
            ['sha' => str_repeat('b', 40)],
        ] as $invalid) {
            try {
                app(InfrastructureIdentity::class)->authenticate($this->token(array_replace($claims, $invalid)));
                $this->fail('Mismatched immutable identity claims must be rejected.');
            } catch (RuntimeException $exception) {
                $this->assertSame('Invalid provisioning identity.', $exception->getMessage());
            }
        }
    }

    /**
     * Match GitHub's escaped environment names in both default subject formats.
     *
     * @return void
     */
    public function test_authenticates_subjects_with_colons_in_environment_names(): void
    {
        DB::table('infrastructure_runs')->where('id', $this->runId)->update(['environment' => 'production:V1']);
        foreach (['repo:example/infra', 'repo:example@123/infra@456'] as $subject) {
            $run = app(InfrastructureIdentity::class)->authenticate($this->token([
                'repository_owner_id' => '123', 'repository_id' => '456',
                'environment' => 'production:V1', 'sub' => $subject.':environment:production%3AV1',
            ]));
            $this->assertSame($this->runId, $run->id);
        }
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
    }

    /**
     * A run whose commit was not recorded at dispatch reads it from GitHub, never from the token.
     *
     * @return void
     */
    public function test_records_the_dispatched_commit_from_github_before_trusting_claims(): void
    {
        $file = tmpfile();
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);
        fwrite($file, $pem);
        fflush($file);
        config(['aeris.github_infrastructure' => ['app_id' => '123', 'installation_id' => '456',
            'key_path' => stream_get_meta_data($file)['uri']]]);
        Http::fake([
            'https://api.github.com/app/installations/456/access_tokens' => Http::response(['token' => 'read-token'], 201),
            'https://api.github.com/repos/example/infra/actions/runs/12345' => Http::sequence()
                ->push(['id' => 12345, 'status' => 'in_progress', 'head_sha' => $this->sha])
                ->push(['id' => 12345, 'status' => 'in_progress', 'head_sha' => str_repeat('b', 40)])
                ->pushStatus(500),
        ]);
        $unrecorded = fn () => DB::table('infrastructure_runs')->where('id', $this->runId)->update(['commit_sha' => null]);

        $unrecorded();
        app(InfrastructureIdentity::class)->authenticate($this->token());
        $this->assertSame($this->sha, DB::table('infrastructure_runs')->where('id', $this->runId)->value('commit_sha'));

        $unrecorded();
        try {
            app(InfrastructureIdentity::class)->authenticate($this->token());
            $this->fail('A token for another commit must be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Invalid provisioning identity.', $exception->getMessage());
        }

        $unrecorded();
        try {
            app(InfrastructureIdentity::class)->authenticate($this->token());
            $this->fail('An unverifiable commit must not authenticate.');
        } catch (RuntimeException $exception) {
            $this->assertSame(503, $exception->getCode());
        }
        $this->assertNull(DB::table('infrastructure_runs')->where('id', $this->runId)->value('commit_sha'));
        fclose($file);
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
     * Advertise enrollment only when the complete run-scoped bundle schema exists.
     *
     * @return void
     */
    public function test_capabilities_require_a_pinned_live_run_and_advertise_bundle_enrollment(): void
    {
        $url = '/api/v1/infrastructure/provisioning/capabilities';
        $this->getJson($url)->assertUnauthorized();
        $this->withToken($this->token())->getJson($url)->assertOk()
            ->assertJson(['contract_version' => 1, 'events' => true, 'bootstrap_bundle' => true, 'enrollment' => true]);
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
     * Deliver the recorded policy only to its authenticated run, preserving numeric size IDs.
     *
     * @return void
     */
    public function test_installation_policy_is_request_scoped_and_preserves_the_snapshot(): void
    {
        $policy = $this->installationPolicy();
        $encoded = json_encode($policy, JSON_THROW_ON_ERROR);
        DB::table('infrastructure_runs')->where('id', $this->runId)->update(['installation_policy' => $encoded]);
        $url = '/api/v1/infrastructure/provisioning/installation-policy';
        $this->getJson($url)->assertUnauthorized();
        $this->withToken($this->token(['aud' => 'aeris-provisioning:'.Str::uuid()]))->getJson($url)->assertUnauthorized();
        $response = $this->withToken($this->token())->getJson($url)->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJson(['contract_version' => 1, 'request_id' => $this->runId,
                'pool_id' => DB::table('infrastructure_runs')->where('id', $this->runId)->value('worker_pool_id'),
                'profile' => 'test', 'pool_mode' => 'shared', 'private_address' => '10.0.0.2/24', 'api_port' => 8443,
                'releases' => $this->releaseSelection()]);
        $received = json_decode($response->getContent(), flags: JSON_THROW_ON_ERROR)->installation_policy;
        $this->assertEquals(json_decode($encoded, flags: JSON_THROW_ON_ERROR), $received);
        $this->assertIsObject($received->resources->hosting_size_policy->development);
        $this->assertSame(1, $received->resources->hosting_size_policy->development->{'0'}->max_environments);
        $this->assertSame(2, $received->resources->hosting_size_policy->development->{'1'}->max_environments);
        $this->assertDatabaseCount('worker_connections', 0);

        DB::table('infrastructure_runs')->where('id', $this->runId)->update(['status' => 'success']);
        $this->withToken($this->token())->getJson($url)->assertOk();
        DB::table('infrastructure_runs')->where('id', $this->runId)->update(['operation' => 'preview']);
        $this->withToken($this->token())->getJson($url)->assertUnauthorized();
    }

    /**
     * Accept dispatched profile releases only when they match the immutable release snapshot.
     *
     * @return void
     */
    public function test_installation_policy_accepts_matching_dispatched_profile_releases(): void
    {
        $run = DB::table('infrastructure_runs')->where('id', $this->runId)->first();
        $profile = json_decode($run->profile_payload, true, flags: JSON_THROW_ON_ERROR);
        $profile['releases'] = $this->releaseSelection();
        DB::table('infrastructure_runs')->where('id', $this->runId)->update([
            'installation_policy' => json_encode($this->installationPolicy(), JSON_THROW_ON_ERROR),
            'profile_payload' => json_encode($profile, JSON_THROW_ON_ERROR),
        ]);
        $url = '/api/v1/infrastructure/provisioning/installation-policy';
        $this->withToken($this->token())->getJson($url)->assertOk()
            ->assertJson(['releases' => $this->releaseSelection()]);

        foreach ([
            null,
            array_replace($this->releaseSelection(), ['worker_version' => 'v9.0.0']),
            array_replace($this->releaseSelection(), ['unexpected' => true]),
        ] as $releases) {
            $profile['releases'] = $releases;
            DB::table('infrastructure_runs')->where('id', $this->runId)->update([
                'profile_payload' => json_encode($profile, JSON_THROW_ON_ERROR),
            ]);
            $this->withToken($this->token())->getJson($url)->assertStatus(409);
        }
    }

    /**
     * Refuse missing, malformed, mismatched or unsupported policy snapshots.
     *
     * @return void
     */
    public function test_installation_policy_rejects_invalid_recorded_snapshots(): void
    {
        $url = '/api/v1/infrastructure/provisioning/installation-policy';
        $invalid = [
            null, '{',
            array_replace($this->installationPolicy(), ['schema_version' => 2]),
            array_replace($this->installationPolicy(), ['site_disk_mb' => 1]),
            array_replace($this->installationPolicy(), ['secret' => 'not part of the contract']),
        ];
        $wrongResources = $this->installationPolicy();
        $wrongResources['resources']['cpu_millis'] = '3600';
        $invalid[] = $wrongResources;
        $wrongSizes = $this->installationPolicy();
        $wrongSizes['resources']['hosting_size_policy'] = ['production' => []];
        $invalid[] = $wrongSizes;
        $wrongAllocation = $this->installationPolicy();
        $wrongAllocation['resources']['hosting_size_policy'] = (object) ['production' => (object) [
            'basic' => ['max_environments' => 1, 'resources' => ResourceAllocations::defaults('development')],
        ]];
        $invalid[] = $wrongAllocation;
        foreach ($invalid as $value) {
            $encoded = is_array($value) ? json_encode($value, JSON_THROW_ON_ERROR) : $value;
            DB::table('infrastructure_runs')->where('id', $this->runId)->update(['installation_policy' => $encoded]);
            $this->withToken($this->token())->getJson($url)->assertStatus(409)
                ->assertJson(['message' => 'The recorded installation policy is unavailable or invalid.'])
                ->assertDontSee('not part of the contract');
        }
    }

    /**
     * Do not hand off a policy when its recorded profile no longer matches.
     *
     * @return void
     */
    public function test_installation_policy_rejects_a_malformed_or_mismatched_profile(): void
    {
        $run = DB::table('infrastructure_runs')->where('id', $this->runId)->first();
        $profile = json_decode($run->profile_payload, true, flags: JSON_THROW_ON_ERROR);
        $invalid = [
            '{',
            json_encode(array_replace($profile, ['schema_version' => 2]), JSON_THROW_ON_ERROR),
            json_encode(array_replace($profile, ['pool_mode' => 'unknown']), JSON_THROW_ON_ERROR),
            json_encode(array_replace($profile, ['system_disk_gb' => 60]), JSON_THROW_ON_ERROR),
            json_encode(array_replace($profile, ['worker' => array_replace($profile['worker'], ['api_port' => 443])]), JSON_THROW_ON_ERROR),
            json_encode(array_replace($profile, ['worker' => array_replace($profile['worker'], ['site_memory_mb' => 1024])]), JSON_THROW_ON_ERROR),
        ];
        DB::table('infrastructure_runs')->where('id', $this->runId)->update([
            'installation_policy' => json_encode($this->installationPolicy(), JSON_THROW_ON_ERROR),
        ]);
        foreach ($invalid as $value) {
            DB::table('infrastructure_runs')->where('id', $this->runId)->update(['profile_payload' => $value]);
            $this->withToken($this->token())->getJson('/api/v1/infrastructure/provisioning/installation-policy')
                ->assertStatus(409);
        }
    }

    /**
     * Require a complete immutable release selection before installation policy handoff.
     *
     * @return void
     */
    public function test_installation_policy_requires_valid_recorded_releases(): void
    {
        DB::table('infrastructure_runs')->where('id', $this->runId)->update([
            'installation_policy' => json_encode($this->installationPolicy(), JSON_THROW_ON_ERROR),
        ]);
        foreach ([null, '{', json_encode(['worker_version' => 'latest'], JSON_THROW_ON_ERROR),
            json_encode(array_replace($this->releaseSelection(), ['runtime_reference' => 'image:latest']), JSON_THROW_ON_ERROR)] as $value) {
            DB::table('infrastructure_runs')->where('id', $this->runId)->update(['release_snapshot' => $value]);
            $this->withToken($this->token())->getJson('/api/v1/infrastructure/provisioning/installation-policy')
                ->assertStatus(409);
        }
    }

    /**
     * Advertise policy retrieval only when the snapshot migration is installed.
     *
     * @return void
     */
    public function test_installation_policy_requires_its_migration(): void
    {
        $this->withToken($this->token())->getJson('/api/v1/infrastructure/provisioning/capabilities')
            ->assertOk()->assertJson(['installation_policy' => true, 'bootstrap_bundle' => true, 'enrollment' => true]);
        Schema::table('infrastructure_runs', fn ($table) => $table->dropColumn('installation_policy'));
        $this->withToken($this->token())->getJson('/api/v1/infrastructure/provisioning/capabilities')
            ->assertOk()->assertJson(['installation_policy' => false, 'enrollment' => false]);
        $this->withToken($this->token())->getJson('/api/v1/infrastructure/provisioning/installation-policy')
            ->assertStatus(503);
    }

    /**
     * Issue an idempotent, short-lived token and queue its immutable run-specific bundle.
     *
     * @return void
     */
    public function test_bootstrap_token_requires_a_pinned_live_run_and_is_encrypted_at_rest(): void
    {
        Queue::fake();
        config(['queue.connections.database' => ['driver' => 'database', 'retry_after' => 1200]]);
        DB::table('infrastructure_runs')->where('id', $this->runId)->update([
            'installation_policy' => json_encode($this->installationPolicy(), JSON_THROW_ON_ERROR),
        ]);
        $url = '/api/v1/infrastructure/provisioning/bootstrap-token';
        $this->postJson($url)->assertUnauthorized();
        $this->withToken($this->token())->postJson($url)->assertOk()
            ->assertJson(['contract_version' => 1, 'request_id' => $this->runId,
                'bundle_url' => url('/api/v1/infrastructure/provisioning/worker-bundle')]);
        $issued = $this->withToken($this->token())->postJson($url)->assertOk();
        $firstToken = $issued->json('bootstrap_token');
        $this->assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $firstToken);
        $run = DB::table('infrastructure_runs')->where('id', $this->runId)->first();
        $this->assertSame(hash('sha256', $firstToken), $run->bootstrap_token_hash);
        $this->assertNotSame($firstToken, $run->bootstrap_token_encrypted);
        $this->assertSame($firstToken, Crypt::decryptString($run->bootstrap_token_encrypted));
        $this->assertSame('queued', $run->bundle_state);
        Queue::assertPushed(BuildProvisioningWorkerBundle::class, 2);
        DB::table('infrastructure_runs')->where('id', $this->runId)->update(['operation' => 'preview']);
        $this->withToken($this->token())->postJson($url)->assertUnauthorized();
    }

    /**
     * Keep provisioning discovery traffic out of the bootstrap token's rate limit.
     *
     * @return void
     */
    public function test_provisioning_discovery_does_not_exhaust_the_bootstrap_rate_limit(): void
    {
        Queue::fake();
        config(['queue.connections.database' => ['driver' => 'database', 'retry_after' => 1200]]);
        DB::table('infrastructure_runs')->where('id', $this->runId)->update([
            'installation_policy' => json_encode($this->installationPolicy(), JSON_THROW_ON_ERROR),
        ]);
        $base = '/api/v1/infrastructure/provisioning';
        $this->withToken($this->token());
        for ($i = 0; $i < 4; $i++) {
            $this->getJson($base.'/events/'.Str::uuid())->assertNotFound();
        }
        $this->getJson($base.'/installation-policy')->assertOk();
        $event = ['contract_version' => 1, 'event_id' => (string) Str::uuid(), 'request_id' => $this->runId,
            'pool_id' => DB::table('infrastructure_runs')->where('id', $this->runId)->value('worker_pool_id'),
            'phase' => 'requested', 'provider' => 'katapult'];
        $this->postJson($base.'/events', $event)->assertOk();

        for ($i = 0; $i < 6; $i++) {
            $this->postJson($base.'/bootstrap-token')->assertOk();
        }
        $this->postJson($base.'/bootstrap-token')->assertStatus(429);
        $this->getJson($base.'/events/'.$event['event_id'])->assertOk();
    }

    /**
     * Wait for a ready bundle, bind it to the recorded private IP and consume it once.
     *
     * @return void
     */
    public function test_worker_bundle_download_is_private_address_bound_and_single_use(): void
    {
        config(['aeris.access_mode' => 'local', 'aeris.trusted_proxies' => ['127.0.0.1']]);
        $url = '/api/v1/infrastructure/provisioning/worker-bundle';
        $server = ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost', 'HTTP_X_FORWARDED_FOR' => '10.0.0.2'];
        $this->withServerVariables($server)->getJson($url)->assertUnauthorized();
        DB::table('infrastructure_runs')->where('id', $this->runId)->update([
            'bootstrap_token_hash' => hash('sha256', str_repeat('a', 64)),
            'bootstrap_token_expires_at' => now()->addMinutes(30),
            'bootstrap_token_used_at' => null,
            'bundle_state' => 'building',
        ]);
        $token = str_repeat('a', 64);
        $this->withServerVariables($server)->withToken($token)->getJson($url)
            ->assertStatus(202)->assertHeader('Retry-After', '10')->assertJson(['state' => 'building']);
        $this->withServerVariables(array_replace($server, ['HTTP_X_FORWARDED_FOR' => '10.0.0.3']))->withToken($token)->getJson($url)
            ->assertNotFound();

        $worker = WorkerConnection::create([
            'name' => 'Provisioned test worker',
            'url' => 'https://10.0.0.2:8443',
            'token' => str_repeat('b', 64),
            'tls_identity' => ['ca_cert' => 'ca', 'client_cert' => 'cert', 'client_key' => 'key'],
            'source_version' => 'v1.0.0',
            'bundle_platform' => 'linux/amd64',
            'tls_expires_at' => now()->addDays(825),
        ]);
        DB::table('infrastructure_runs')->where('id', $this->runId)->update([
            'worker_connection_id' => $worker->id,
            'bundle_state' => 'ready',
        ]);
        $files = new WorkerPrivateFiles;
        try {
            $archive = $files->write('provisioning.tar.gz', 'private worker archive');
            app(WorkerBundleArchive::class)->store($this->runId, $archive);
            $response = $this->withServerVariables($server)->withToken($token)->get($url)
                ->assertOk()->assertDownload('aeris-worker-v1.0.0-linux-amd64.tar.gz');
            $this->assertSame('private worker archive', $response->streamedContent());
            $this->assertSame('consumed', DB::table('infrastructure_runs')->where('id', $this->runId)->value('bundle_state'));
            $this->withServerVariables($server)->withToken($token)->getJson($url)
                ->assertUnauthorized();
        } finally {
            $files->clean();
        }
    }

    /**
     * Build exclusively from the run's release and resource snapshots, registering no readiness.
     *
     * @return void
     */
    public function test_provisioning_bundle_job_uses_the_immutable_run_snapshots(): void
    {
        DB::table('infrastructure_runs')->where('id', $this->runId)->update([
            'installation_policy' => json_encode($this->installationPolicy(), JSON_THROW_ON_ERROR),
            'bundle_state' => 'queued',
            'bootstrap_token_hash' => hash('sha256', str_repeat('c', 64)),
            'bootstrap_token_expires_at' => now()->addMinutes(30),
        ]);
        $archive = tempnam(sys_get_temp_dir(), 'aeris-provisioning-');
        $this->assertNotFalse($archive);
        file_put_contents($archive, 'worker bundle bytes');
        $builder = Mockery::mock(WorkerBundle::class);
        $builder->shouldReceive('build')->once()->withArgs(function (array $data) {
            $this->assertSame('https://10.0.0.2:8443', $data['url']);
            $this->assertSame('v1.0.0', $data['version']);
            $this->assertSame('v1.0.0', $data['runtime_version']);
            $this->assertSame($this->releaseSelection()['runtime_reference'], $data['runtime_reference']);
            $this->assertSame('linux', $data['os']);
            $this->assertSame('amd64', $data['arch']);
            $this->assertSame(3600, $data['resource_defaults']['cpu_millis']);
            $this->assertSame(7373, $data['resource_defaults']['memory_mb']);
            $this->assertSame(4, $data['resource_defaults']['max_environments']);

            return true;
        })->andReturn(['archive' => $archive, 'token' => str_repeat('d', 64),
            'tls_identity' => ['ca_cert' => 'ca', 'client_cert' => 'cert', 'client_key' => 'key']]);
        try {
            (new BuildProvisioningWorkerBundle($this->runId))->handle(
                $builder, app(InfrastructureInstallationPolicy::class),
                app(WorkerBundleArchive::class),
            );
            $run = DB::table('infrastructure_runs')->where('id', $this->runId)->first();
            $this->assertSame('ready', $run->bundle_state);
            $this->assertNotNull($run->worker_connection_id);
            $worker = WorkerConnection::findOrFail($run->worker_connection_id);
            $this->assertSame((int) $run->worker_pool_id, $worker->worker_pool_id);
            $this->assertSame('unknown', $worker->connection_status);
            $this->assertSame('worker bundle bytes', app(WorkerBundleArchive::class)->read($this->runId));
        } finally {
            unlink($archive);
            app(WorkerBundleArchive::class)->delete($this->runId);
        }
    }

    /**
     * Build a policy containing distinct numeric hosting-size identifiers.
     *
     * @return array<string, mixed>
     */
    private function installationPolicy(): array
    {
        return ['schema_version' => 1, 'site_disk_mb' => 60000, 'resources' => [
            'cpu_millis' => 3600, 'memory_mb' => 7373, 'max_environments' => 4,
            'environment_type_limits' => ['development' => 2, 'staging' => 0, 'production' => 1],
            'hosting_size_policy' => (object) ['development' => (object) [
                '0' => ['max_environments' => 1, 'resources' => ResourceAllocations::defaults('development')],
                '1' => ['max_environments' => 2, 'resources' => ResourceAllocations::defaults('development')],
            ]],
        ]];
    }

    /**
     * Build a syntactically valid immutable release selection.
     *
     * @return array<string, string>
     */
    private function releaseSelection(): array
    {
        return ['worker_version' => 'v1.0.0', 'runtime_version' => 'v1.0.0',
            'runtime_reference' => 'ghcr.io/mirror-and-mountain/aeris-worker-release@sha256:'.str_repeat('a', 64)];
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
