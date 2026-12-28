<?php

namespace Tests\Feature;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use MM\Aeris\Api\Models\ApiToken;
use MM\Aeris\Backups\Models\SiteBackup;
use MM\Aeris\Demos\Jobs\RunDemoBackupCleanup;
use MM\Aeris\Demos\Jobs\RunDemoCleanup;
use MM\Aeris\Demos\Models\DemoCredential;
use MM\Aeris\Demos\Models\DemoRequest;
use MM\Aeris\Demos\Services\DemoCleanup;
use MM\Aeris\Demos\Services\DemoCredentials;
use MM\Aeris\Demos\Services\DemoFeature;
use MM\Aeris\Demos\Services\DemoProvisioning;
use MM\Aeris\Demos\Services\DemoRequests;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareDeployment;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareRoute;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareApi;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareRouting;
use MM\Aeris\Integrations\Models\Integration;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Sites\Services\ResourceAllocations;
use MM\Aeris\Sites\Services\ResourcePlans;
use MM\Aeris\Workers\Models\WorkerConnection;
use Mockery;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class DemoProvisioningTest extends TestCase
{
    use UsesPortalAuthentication;

    /**
     * Use a real committed transaction boundary for one-shot credential submission.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate')->assertSuccessful();
        Storage::fake('local');
        Queue::fake();
        config(['queue.default' => 'database', 'queue.connections.database.retry_after' => 1100,
            'services.aeris_worker.local_portal_enabled' => true]);
    }

    /**
     * Prepare a backup and simulate worker operations and a confirmed owned route.
     *
     * @param  bool  $ambiguous  Fail the password-bearing worker request.
     * @param  bool  $realRouting  Exercise Cloudflare routing against a simulated provider.
     * @param  bool  $browser  Reserve through the authenticated Demo settings action.
     * @param  bool  $sizePolicy  Require a classified hosting size.
     * @return array{DemoRequest, ApiToken, object} Request, owner and mutable observations.
     */
    private function fixture(bool $ambiguous = false, bool $realRouting = false, bool $browser = false, bool $sizePolicy = false): array
    {
        $worker = WorkerConnection::create(['name' => 'Demo worker', 'url' => 'http://127.0.0.1:8081', 'token' => str_repeat('a', 32)]);
        $deployment = CloudflareDeployment::create(['worker_key' => $realRouting ? 'worker:'.$worker->id : 'demo', 'worker_connection_id' => $worker->id,
            'account_id' => str_repeat('a', 32), 'zone_id' => str_repeat('b', 32),
            'tunnel_id' => '12345678-1234-4234-8234-123456789abc', 'name' => 'Demo', 'state' => 'configured']);
        $allocation = ResourceAllocations::defaults('development');
        $source = Organization::create(['slug' => 'demo-org', 'name' => 'Demo organization'])->sites()->create(['application' => 'meros', 'slug' => 'source', 'title' => 'Source', 'resource_plan' => ResourcePlans::fromAllocation($allocation, 'development')]);
        $source->environments()->create(['name' => 'development', 'worker_site_slug' => 'source', 'worker_connection_id' => $worker->id,
            'status' => 'ready', 'worker_claim_confirmed' => true, 'port' => 8082, 'url' => 'https://source.example.test',
            'resource_allocation' => $allocation,
            'size_snapshot' => $sizePolicy ? ['id' => 'basic', 'name' => 'Basic', 'allocation' => $allocation] : null]);
        PortalSetting::current()->fill(['demo_site_enabled' => true, 'demo_source_site_id' => $source->id])->saveOrFail();
        $feature = Mockery::mock(DemoFeature::class);
        $feature->shouldReceive('assertCloudflareReady')->zeroOrMoreTimes();
        $this->app->instance(DemoFeature::class, $feature);
        if ($realRouting) {
            $worker->forceFill(['cloudflare_enabled' => true])->saveOrFail();
            Integration::create(['provider' => 'cloudflare', 'enabled' => true,
                'credentials' => ['token' => str_repeat('r', 32), 'write_token' => str_repeat('w', 32)],
                'settings' => ['connected' => true, 'domains_enabled' => true, 'account_id' => $deployment->account_id,
                    'zone_id' => $deployment->zone_id, 'zone_name' => 'example.test', 'instance_id' => 'instance']]);
        }
        $routing = $realRouting
            ? Mockery::mock(CloudflareRouting::class, [app(CloudflareApi::class)])->makePartial()
            : Mockery::mock(CloudflareRouting::class);
        if (! $realRouting) {
            $routing->shouldReceive('siteUrl')->zeroOrMoreTimes()->andReturnUsing(fn (string $slug) => 'https://'.$slug.'.example.test');
            $routing->shouldReceive('publishSite')->zeroOrMoreTimes()->andReturnUsing(function (SiteEnvironment $environment) use ($deployment): void {
                CloudflareRoute::firstOrCreate(['site_environment_id' => $environment->id, 'kind' => 'site'], [
                    'cloudflare_deployment_id' => $deployment->id, 'hostname' => parse_url($environment->url, PHP_URL_HOST),
                    'origin' => 'http://localhost:'.$environment->port, 'state' => 'configured',
                ]);
            });
        }
        $routing->shouldReceive('ensureWorkerTunnel')->zeroOrMoreTimes();
        $this->app->instance(CloudflareRouting::class, $routing);
        $observations = (object) ['demo' => null, 'starts' => 0, 'ambiguous' => $ambiguous,
            'site_missing' => false, 'site_stopped' => false, 'site_removed' => false, 'site_mismatch' => false,
            'cancel_active' => false, 'cancels' => 0, 'purges' => 0, 'dns' => null, 'create' => null, 'size_mismatch' => false,
            'ingress' => [['hostname' => 'unrelated.example.test', 'service' => 'http://localhost:9000'], ['service' => 'http_status:404']]];
        Http::fake(function (Request $request) use ($observations, $allocation, $deployment, $sizePolicy) {
            $url = $request->url();
            if (str_starts_with($url, 'https://api.cloudflare.com/')) {
                if (str_contains($url, '/dns_records')) {
                    if ($request->method() === 'POST') {
                        $observations->dns = $request->data() + ['id' => str_repeat('c', 32)];
                        $result = $observations->dns;
                    } elseif ($request->method() === 'DELETE' && $observations->dns !== null
                        && str_ends_with($url, '/dns_records/'.$observations->dns['id'])) {
                        $result = ['id' => $observations->dns['id']];
                        $observations->dns = null;
                    } elseif ($request->method() === 'GET') {
                        $result = $observations->dns === null ? [] : [$observations->dns];
                    } else {
                        throw new RuntimeException('Unexpected simulated DNS request.');
                    }
                } elseif (str_contains($url, '/configurations')) {
                    if ($request->method() === 'PUT') {
                        $observations->ingress = $request['config']['ingress'];
                    } elseif ($request->method() !== 'GET') {
                        throw new RuntimeException('Unexpected simulated tunnel request.');
                    }
                    $result = ['config' => ['ingress' => $observations->ingress]];
                } elseif ($request->method() === 'GET' && str_ends_with($url, '/zones/'.$deployment->zone_id)) {
                    $result = ['id' => $deployment->zone_id, 'name' => 'example.test', 'account' => ['id' => $deployment->account_id]];
                } else {
                    throw new RuntimeException('Unexpected simulated Cloudflare request.');
                }

                return Http::response(['success' => true, 'result' => $result]);
            }
            if (str_ends_with($url, '/v1/worker')) {
                $capacity = $this->workerCapacity();
                if ($sizePolicy) {
                    $capacity += ['hosting_size_policy_supported' => true,
                        'hosting_size_policy' => ['development' => ['basic' => ['max_environments' => 2, 'resources' => $allocation]]],
                        'hosting_size_slots_used' => ['development' => ['basic' => 1]]];
                }

                return Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'demo_restore_supported' => true,
                    'resources' => $capacity]);
            }
            if ($request->method() === 'GET' && str_ends_with($url, '/v1/sites/source')) {
                return Http::response(['application' => 'meros', 'slug' => 'source', 'title' => 'Source', 'port' => 8082, 'url' => 'https://source.example.test',
                    'status' => 'ready', 'environment' => 'development', 'size_id' => 'basic', 'resources' => $allocation]);
            }
            $demo = $observations->demo;
            if ($request->method() === 'PUT' && str_ends_with($url, '/bundle')) {
                $backup = SiteBackup::findOrFail($demo->backup_id);

                return Http::response(['operation_id' => $demo->restore_id, 'size' => $backup->size, 'sha256' => $backup->sha256]);
            }
            if ($request->method() === 'POST' && str_ends_with($url, '/demo-restores')) {
                $observations->starts++;
                $observations->create = $request['restore']['create'];
                if ($observations->ambiguous) {
                    throw new ConnectionException('uncertain');
                }

                return Http::response(['operation_id' => $demo->restore_id, 'site_slug' => $demo->slug,
                    'state' => 'queued', 'phase' => 'queued', 'error' => null], 202);
            }
            if ($request->method() === 'POST' && str_ends_with($url, '/seed-cancel')) {
                $observations->cancels++;

                return Http::response(['operation_id' => $demo->restore_id, 'active' => $observations->cancel_active]);
            }
            if ($request->method() === 'DELETE' && str_ends_with($url, '/bundle')) {
                return Http::response(['status' => 'deleted']);
            }
            if (str_contains($url, '/restores/')) {
                if ($observations->ambiguous) {
                    return Http::response([], 404);
                }

                return Http::response(['operation_id' => $demo->restore_id, 'site_slug' => $demo->slug,
                    'state' => 'succeeded', 'phase' => 'complete', 'error' => null]);
            }
            if ($request->method() === 'DELETE' && str_ends_with($url, '/ingress')) {
                return Http::response(['status' => 'released']);
            }
            if ($request->method() === 'DELETE' && str_ends_with($url, '/v1/sites/'.$demo->slug)) {
                $observations->purges++;
                $observations->site_missing = true;

                return Http::response(['status' => 'deleted']);
            }
            if ($observations->site_missing) {
                return Http::response([], 404);
            }

            $site = ['application' => 'meros', 'slug' => $demo->slug, 'title' => 'Demo', 'port' => 8083, 'url' => $demo->url,
                'status' => $observations->site_removed ? 'removed' : ($observations->site_stopped ? 'stopped' : 'ready'), 'is_demo' => true,
                'theme_slug' => $observations->site_mismatch ? 'other' : 'source', 'environment' => 'development',
                'resources' => $allocation, 'demo_provision_by' => now()->addHours(2)->toRfc3339String(),
                'demo_expires_at' => ($observations->site_stopped ? now()->subMinute() : now()->addHour())->toRfc3339String()];
            if ($sizePolicy) {
                $site['size_id'] = $observations->size_mismatch ? 'other' : 'basic';
            }

            return Http::response($site);
        });
        $issued = ApiToken::issue('Demo', ['demos:write']);
        $token = $issued['token'];
        $observations->secret = $issued['secret'];
        if ($browser) {
            $this->signInManager();
            $this->withSession(['auth.password_confirmed_at' => time()])
                ->post('/settings/demo/tests', ['api_token_id' => $token->id, 'idempotency_key' => (string) Str::uuid()])
                ->assertRedirect('/settings/demo')->assertSessionHasNoErrors();
            $demo = DemoRequest::firstOrFail();
        } else {
            $demo = app(DemoRequests::class)->reserve($token, 'request-1');
        }
        $observations->demo = $demo;
        $backup = SiteBackup::findOrFail($demo->backup_id);
        $data = 'verified-backup';
        Storage::disk('local')->put('site-backups/'.$backup->id.'.tar.gz', $data);
        $backup->update(['state' => 'ready', 'size' => strlen($data), 'sha256' => hash('sha256', $data)]);

        return [$demo, $token, $observations];
    }

    /**
     * Create and remove a demo route through the real routing service and a simulated provider.
     *
     * @param  bool  $browser  Whether the request originates in Demo settings.
     * @return void
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function test_demo_publishes_and_cleans_up_its_owned_cloudflare_route(bool $browser): void
    {
        [$demo, $token, $observations] = $this->fixture(realRouting: true, browser: $browser);
        $service = app(DemoProvisioning::class);
        $service->advance($demo);
        $service->advance($demo);
        $this->assertSame('ready', $service->advance($demo)->state);
        $route = CloudflareRoute::firstOrFail();
        $this->assertSame(parse_url($demo->url, PHP_URL_HOST), $observations->dns['name']);
        $this->assertSame('aeris:instance:route:'.$route->id, $observations->dns['comment']);
        $this->assertContains(['hostname' => $route->hostname, 'service' => $route->origin], $observations->ingress);
        if ($browser) {
            $this->get('/settings/demo')->assertOk()->assertSee('Ready')->assertSee('Reveal credentials once');
            $private = json_decode(Crypt::decryptString(DemoCredential::findOrFail($demo->id)->ciphertext), true, flags: JSON_THROW_ON_ERROR);
            $this->post("/settings/demo/tests/{$demo->id}/credentials")->assertOk()
                ->assertHeader('Cache-Control', 'no-store, private')->assertHeader('Referrer-Policy', 'no-referrer')
                ->assertSee($private['username'])->assertSee($private['password']);
            $this->assertNull(DemoCredential::findOrFail($demo->id)->ciphertext);
            $this->post("/settings/demo/tests/{$demo->id}/credentials")->assertStatus(409);
            $this->postJson("/api/v1/demos/{$demo->id}/credentials", [], ['Authorization' => 'Bearer '.$observations->secret])->assertStatus(409);
            $this->get('/settings/demo')->assertOk()->assertDontSee($private['password']);
            $this->assertStringNotContainsString($private['password'], json_encode(session()->all(), JSON_THROW_ON_ERROR));
        } else {
            $this->assertNotEmpty(app(DemoCredentials::class)->claim($demo->id, $token)['password']);
        }

        $observations->site_stopped = true;
        $observations->site_removed = true;
        $demo->update(['expires_at' => now()->subMinute()]);
        $this->assertTrue(app(DemoCleanup::class)->advance($demo));
        $this->assertNull($observations->dns);
        $this->assertSame([['hostname' => 'unrelated.example.test', 'service' => 'http://localhost:9000'], ['service' => 'http_status:404']], $observations->ingress);
        $this->assertDatabaseCount('cloudflare_routes', 0);
        $this->assertSame(1, $observations->purges);
        if ($browser) {
            $this->get('/settings/demo')->assertOk()->assertSee('Expired')->assertSee('Cleanup complete')
                ->assertDontSee('Reveal credentials once')->assertDontSee('Open demo');
        }
    }

    /**
     * Publish credentials only after the worker and owned route are confirmed.
     *
     * @return void
     */
    public function test_restore_is_submitted_once_and_credentials_require_a_confirmed_route(): void
    {
        [$demo, $token, $observations] = $this->fixture();
        $service = app(DemoProvisioning::class);
        $this->assertSame('uploaded', $service->advance($demo)->phase);
        $service->advance($demo);
        $this->assertSame(1, $observations->starts);
        $this->assertArrayNotHasKey('size_id', $observations->create);
        $this->assertNull(DemoCredential::findOrFail($demo->id)->available_at);
        $ready = $service->advance($demo);
        $this->assertSame('ready', $ready->state);
        $credentials = app(DemoCredentials::class)->claim($demo->id, $token);
        $this->assertSame('demo_admin', $credentials['username']);
        $this->assertSame($demo->url, $credentials['url']);
        $this->assertNotEmpty($credentials['password']);
        $service->advance($demo);
        $this->assertSame(1, $observations->starts);
    }

    /**
     * Preserve the admitted size across restore, verification, and cleanup.
     *
     * @return void
     */
    public function test_demo_uses_and_verifies_its_reserved_hosting_size(): void
    {
        [$demo, , $observations] = $this->fixture(realRouting: true, sizePolicy: true);
        $this->assertSame('basic', $demo->fresh()->worker_size_id);
        $service = app(DemoProvisioning::class);
        $service->advance($demo);
        $service->advance($demo);
        $this->assertSame('basic', $observations->create['size_id']);
        $observations->size_mismatch = true;
        try {
            $service->advance($demo);
            $this->fail('A different hosting size must not be published.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('does not match', $exception->getMessage());
        }
        $this->assertNull(DemoCredential::findOrFail($demo->id)->available_at);
        $observations->size_mismatch = false;
        $this->assertSame('ready', $service->advance($demo)->state);
        $demo->update(['expires_at' => now()->subMinute()]);
        $observations->site_stopped = true;
        $observations->site_removed = true;
        $observations->size_mismatch = true;
        try {
            app(DemoCleanup::class)->advance($demo);
            $this->fail('Cleanup must not remove a differently classified site.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('does not match', $exception->getMessage());
        }
        $this->assertSame(0, $observations->purges);
        $observations->size_mismatch = false;
        $this->assertTrue(app(DemoCleanup::class)->advance($demo));
    }

    /**
     * The API scopes status and one-time credentials to the requesting token.
     *
     * @return void
     */
    public function test_api_retries_status_and_claim_are_token_owned_and_one_time(): void
    {
        [$demo, $token, $observations] = $this->fixture();
        $other = ApiToken::issue('Other', ['demos:write']);
        $this->withToken($other['secret'])->getJson('/api/v1/demos/'.$demo->id)->assertNotFound();
        $this->withToken($other['secret'])->postJson('/api/v1/demos/'.$demo->id.'/credentials')->assertNotFound();
        $this->withToken($observations->secret)->postJson('/api/v1/demos', [], ['Idempotency-Key' => 'request-1'])
            ->assertStatus(202)->assertJsonPath('data.id', $demo->id)->assertJsonPath('data.state', 'queued');
        $this->postJson('/api/v1/demos/'.$demo->id.'/credentials')->assertStatus(409);
        $this->postJson('/api/v1/demos')->assertUnprocessable();
        $service = app(DemoProvisioning::class);
        $service->advance($demo);
        $service->advance($demo);
        $service->advance($demo);
        $this->getJson('/api/v1/demos/'.$demo->id)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.state', 'ready')->assertJsonPath('data.url', $demo->url)
            ->assertJsonMissingPath('data.password')->assertJsonMissingPath('data.backup_id');
        $result = $this->postJson('/api/v1/demos/'.$demo->id.'/credentials')->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('data.username', 'demo_admin')
            ->assertJsonPath('data.url', $demo->url)->json('data');
        $this->assertNotEmpty($result['password']);
        $this->postJson('/api/v1/demos/'.$demo->id.'/credentials')->assertStatus(409);
        $this->assertNull(DemoCredential::findOrFail($demo->id)->ciphertext);
    }

    /**
     * A new API request reserves exactly one clone for repeated idempotency keys.
     *
     * @return void
     */
    public function test_api_creates_one_request_per_idempotency_key(): void
    {
        [$existing, $token, $observations] = $this->fixture();
        SiteEnvironment::findOrFail($existing->source_environment_id)->update(['worker_action_pending' => null]);
        $this->withToken($observations->secret);
        $response = $this->postJson('/api/v1/demos', [], ['Idempotency-Key' => 'new-demo'])->assertStatus(202);
        $id = $response->json('data.id');
        $this->assertNotSame($existing->id, $id);
        $this->postJson('/api/v1/demos', [], ['Idempotency-Key' => 'new-demo'])
            ->assertStatus(202)->assertJsonPath('data.id', $id);
        $this->assertDatabaseCount('demo_requests', 2);
        $limited = ApiToken::issue('No demo access', ['sites:write']);
        $this->withToken($limited['secret'])->postJson('/api/v1/demos', [], ['Idempotency-Key' => 'forbidden'])->assertForbidden();
    }

    /**
     * Expired requests do not expose a URL or allow late credential claims.
     *
     * @return void
     */
    public function test_api_reports_expiry_and_rejects_late_claim(): void
    {
        [$demo, $token, $observations] = $this->fixture();
        $service = app(DemoProvisioning::class);
        $service->advance($demo);
        $service->advance($demo);
        $service->advance($demo);
        $demo->update(['expires_at' => now()->subSecond()]);
        $this->withToken($observations->secret)->getJson('/api/v1/demos/'.$demo->id)
            ->assertOk()->assertJsonPath('data.state', 'expired')->assertJsonPath('data.url', null);
        $this->postJson('/api/v1/demos/'.$demo->id.'/credentials')->assertStatus(409);
    }

    /**
     * Never replay a credential-bearing worker submission after a timeout.
     *
     * @return void
     */
    public function test_ambiguous_submission_is_only_inspected_not_replayed(): void
    {
        [$demo, $token, $observations] = $this->fixture(true);
        $service = app(DemoProvisioning::class);
        $service->advance($demo);
        try {
            $service->advance($demo);
            $this->fail('The simulated worker timeout should be reported.');
        } catch (RuntimeException $exception) {
            $this->assertNotEmpty($exception->getMessage());
        }
        $this->assertNotNull(DemoCredential::findOrFail($demo->id)->submission_started_at);
        $service->advance($demo);
        $this->assertSame(1, $observations->starts);
        $this->assertNull(DemoCredential::findOrFail($demo->id)->available_at);
    }

    /**
     * Revoking a token during route publication prevents credential availability.
     *
     * @return void
     */
    public function test_revoked_token_during_route_publication_cannot_receive_credentials(): void
    {
        [$demo, $token] = $this->fixture();
        $service = app(DemoProvisioning::class);
        $service->advance($demo);
        $service->advance($demo);
        $routing = Mockery::mock(CloudflareRouting::class);
        $routing->shouldReceive('publishSite')->once()->andReturnUsing(function (SiteEnvironment $environment) use ($token): void {
            $deployment = CloudflareDeployment::firstOrFail();
            CloudflareRoute::create(['site_environment_id' => $environment->id, 'kind' => 'site',
                'cloudflare_deployment_id' => $deployment->id, 'hostname' => parse_url($environment->url, PHP_URL_HOST),
                'origin' => 'http://localhost:'.$environment->port, 'state' => 'configured']);
            $token->update(['abilities' => ['demos:read']]);
        });
        $this->app->instance(CloudflareRouting::class, $routing);

        $this->assertSame('failed', $service->advance($demo)->state);
        $this->assertNull(DemoCredential::findOrFail($demo->id)->available_at);
        $this->assertSame('demo:'.$demo->id, Site::findOrFail($demo->site_id)->rootEnvironment->worker_action_pending);
    }

    /**
     * Worker identity must match before publishing a route or credentials.
     *
     * @return void
     */
    public function test_mismatched_worker_identity_cannot_publish_credentials(): void
    {
        [$demo, $token, $observations] = $this->fixture();
        $service = app(DemoProvisioning::class);
        $service->advance($demo);
        $service->advance($demo);
        $observations->site_mismatch = true;
        try {
            $service->advance($demo);
            $this->fail('A different worker site must not be published.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('does not match', $exception->getMessage());
        }
        $this->assertNull(DemoCredential::findOrFail($demo->id)->available_at);
        $this->assertDatabaseCount('cloudflare_routes', 0);
    }

    /**
     * An unconfirmed provider route cannot make credentials available.
     *
     * @return void
     */
    public function test_unconfirmed_route_cannot_publish_credentials(): void
    {
        [$demo] = $this->fixture();
        $service = app(DemoProvisioning::class);
        $service->advance($demo);
        $service->advance($demo);
        $routing = Mockery::mock(CloudflareRouting::class);
        $routing->shouldReceive('publishSite')->once();
        $this->app->instance(CloudflareRouting::class, $routing);
        try {
            $service->advance($demo);
            $this->fail('An unconfirmed route must not be published.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('route is not confirmed', $exception->getMessage());
        }
        $this->assertNull(DemoCredential::findOrFail($demo->id)->available_at);
        $this->assertSame('demo:'.$demo->id, Site::findOrFail($demo->site_id)->rootEnvironment->worker_action_pending);
    }

    /**
     * An ambiguous submission must be fenced at the worker before an absent site is released.
     *
     * @return void
     */
    public function test_cleanup_fences_a_late_restore_and_waits_for_uploads_to_drain(): void
    {
        [$demo, $token, $observations] = $this->fixture(true);
        $provisioning = app(DemoProvisioning::class);
        $provisioning->advance($demo);
        try {
            $provisioning->advance($demo);
            $this->fail('The simulated worker timeout should be reported.');
        } catch (RuntimeException $exception) {
            $this->assertNotEmpty($exception->getMessage());
        }
        $demo->update(['state' => 'failed']);
        $observations->site_missing = true;
        $observations->cancel_active = true;
        $cleanup = app(DemoCleanup::class);
        $this->assertFalse($cleanup->advance($demo));
        $this->assertModelExists(Site::findOrFail($demo->site_id));
        $observations->cancel_active = false;
        $backupId = $demo->backup_id;
        $this->assertTrue($cleanup->advance($demo));
        $this->assertSame(2, $observations->cancels);
        $this->assertNull($demo->fresh()->site_id);
        $this->assertNull($demo->fresh()->backup_id);
        $this->assertSame('cleaned', $demo->fresh()->phase);
        $this->assertNull(DemoCredential::find($demo->id));
        $backup = SiteBackup::findOrFail($backupId);
        $this->assertSame('demo', $backup->provenance);
        Queue::fake();
        $cleanup->dispatchDue();
        Queue::assertPushed(RunDemoBackupCleanup::class, fn ($job) => $job->backupId === $backupId);
        $cleanup->cleanBackup($backup);
        $this->assertNull(SiteBackup::find($backupId));
        Storage::disk('local')->assertMissing('site-backups/'.$backupId.'.tar.gz');
    }

    /**
     * An expired demo retains its route and fence until provider cleanup succeeds.
     *
     * @return void
     */
    public function test_expired_demo_retries_owned_route_cleanup_before_purge(): void
    {
        [$demo, $token, $observations] = $this->fixture();
        $provisioning = app(DemoProvisioning::class);
        $provisioning->advance($demo);
        $provisioning->advance($demo);
        $provisioning->advance($demo);
        $demo->update(['expires_at' => now()->subMinute()]);
        $observations->site_stopped = true;
        $observations->site_removed = true;
        $routing = Mockery::mock(CloudflareRouting::class);
        $calls = 0;
        $routing->shouldReceive('removeForDeletion')->twice()->andReturnUsing(function (CloudflareRoute $route) use (&$calls): void {
            if (++$calls === 1) {
                throw new RuntimeException('Provider cleanup not confirmed.');
            }
            $route->deleteOrFail();
        });
        $this->app->instance(CloudflareRouting::class, $routing);
        $cleanup = app(DemoCleanup::class);
        try {
            $cleanup->advance($demo);
            $this->fail('Unconfirmed provider cleanup must retain the demo.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Provider cleanup not confirmed.', $exception->getMessage());
        }
        $environment = Site::findOrFail($demo->site_id)->rootEnvironment;
        $this->assertSame('cleanup:'.$demo->id, $environment->fresh()->worker_action_pending);
        $this->assertSame(0, $observations->purges);
        $this->assertTrue($cleanup->advance($demo));
        $this->assertSame(1, $observations->purges);
        $this->assertSame('expired', $demo->fresh()->state);
        $this->assertNull($demo->fresh()->site_id);
    }

    /**
     * Cleanup refuses an expired worker site with a different identity.
     *
     * @return void
     */
    public function test_cleanup_preserves_a_mismatched_worker_site(): void
    {
        [$demo, $token, $observations] = $this->fixture();
        $demo->update(['state' => 'failed']);
        $observations->site_stopped = true;
        $observations->site_mismatch = true;
        try {
            app(DemoCleanup::class)->advance($demo);
            $this->fail('A different worker site must not be deleted.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('does not match', $exception->getMessage());
        }
        $this->assertSame('demo:'.$demo->id, Site::findOrFail($demo->site_id)->rootEnvironment->worker_action_pending);
        $this->assertSame(0, $observations->purges);
    }

    /**
     * A missing worker record is not proof that an accepted restore was purged.
     *
     * @return void
     */
    public function test_cleanup_preserves_an_accepted_restore_with_a_missing_worker_site(): void
    {
        [$demo, $token, $observations] = $this->fixture();
        $demo->update(['state' => 'failed']);
        $observations->site_missing = true;
        try {
            app(DemoCleanup::class)->advance($demo);
            $this->fail('A recorded restore with a missing site requires inspection.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('worker demo is missing', $exception->getMessage());
        }
        $this->assertSame('demo:'.$demo->id, Site::findOrFail($demo->site_id)->rootEnvironment->worker_action_pending);
        $this->assertNotNull($demo->fresh()->backup_id);
    }

    /**
     * The worker deadline, not just the portal deadline, gates destructive cleanup.
     *
     * @return void
     */
    public function test_cleanup_waits_until_the_worker_confirms_expiry_and_stop(): void
    {
        [$demo, $token, $observations] = $this->fixture();
        $demo->update(['state' => 'failed']);
        $this->assertFalse(app(DemoCleanup::class)->advance($demo));
        $this->assertSame('demo:'.$demo->id, Site::findOrFail($demo->site_id)->rootEnvironment->worker_action_pending);
        $this->assertSame(0, $observations->purges);
    }

    /**
     * A changed route must not be deleted under the demo cleanup reservation.
     *
     * @return void
     */
    public function test_cleanup_preserves_an_unrelated_route(): void
    {
        [$demo, $token, $observations] = $this->fixture();
        $service = app(DemoProvisioning::class);
        $service->advance($demo);
        $service->advance($demo);
        $service->advance($demo);
        $demo->update(['expires_at' => now()->subMinute()]);
        $observations->site_stopped = true;
        $environment = Site::findOrFail($demo->site_id)->rootEnvironment;
        $route = CloudflareRoute::where('site_environment_id', $environment->id)->firstOrFail();
        $route->update(['hostname' => 'other.example.test']);
        try {
            app(DemoCleanup::class)->advance($demo);
            $this->fail('A different owned route must not be deleted.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('route does not match', $exception->getMessage());
        }
        $this->assertModelExists($route);
        $this->assertSame('demo:'.$demo->id, $environment->fresh()->worker_action_pending);
        $this->assertSame(0, $observations->purges);
    }

    /**
     * Only overdue or failed requests are scheduled for cleanup.
     *
     * @return void
     */
    public function test_cleanup_scheduler_only_dispatches_due_requests(): void
    {
        [$demo] = $this->fixture();
        Queue::fake();
        $cleanup = app(DemoCleanup::class);
        $cleanup->dispatchDue();
        Queue::assertNotPushed(RunDemoCleanup::class);
        $demo->update(['provision_by' => now()->subMinute()]);
        $cleanup->dispatchDue();
        Queue::assertPushed(RunDemoCleanup::class, fn ($job) => $job->demoId === $demo->id);
        $demo->update(['phase' => 'cleaned']);
        Queue::fake();
        $cleanup->dispatchDue();
        Queue::assertNotPushed(RunDemoCleanup::class);
    }
}
