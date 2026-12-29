<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use MM\Aeris\Applications\Contracts\HostedApplication;
use MM\Aeris\Integrations\Cloudflare\Exceptions\CloudflareHostnameConflict;
use MM\Aeris\Integrations\Cloudflare\Exceptions\CloudflareOperationException;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareDeployment;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareSSHHostname;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareApi;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareEditorAccess;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareRouting;
use MM\Aeris\Integrations\Models\Integration;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Services\AerisWorker;
use Mockery;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class CloudflareEditorAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    /**
     * Provision and reuse DNS-only aliases for supported native destination types.
     *
     * @param  string  $target  Reachable worker address.
     * @param  string  $type  Expected DNS record type.
     * @return void
     */
    #[TestWith(['203.0.113.5', 'A'])]
    #[TestWith(['2001:db8::5', 'AAAA'])]
    #[TestWith(['worker.example.com', 'CNAME'])]
    public function test_native_ssh_records_are_unproxied_owned_and_idempotent(string $target, string $type): void
    {
        $environment = $this->environment();
        $remote = null;
        $creates = 0;
        Http::fake(function ($request) use (&$remote, &$creates) {
            if ($request->method() === 'POST') {
                $remote = $request->data() + ['id' => str_repeat('c', 32)];
                $creates++;

                return Http::response(['success' => true, 'result' => $remote]);
            }

            return Http::response(['success' => true, 'result' => $remote === null ? [] : [$remote]]);
        });
        $access = app(CloudflareEditorAccess::class);
        $this->assertSame('ssh.dev-example.example.com', $access->ssh($environment, $target));
        $this->assertSame('ssh.dev-example.example.com', $access->ssh($environment, $target));
        $this->assertDatabaseHas('cloudflare_ssh_hostnames', ['site_environment_id' => $environment->id,
            'record_type' => $type, 'target' => $target, 'state' => 'configured']);
        $this->assertSame(1, $creates);
        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && $request['proxied'] === false && $request['type'] === $type
            && str_starts_with($request['comment'], 'aeris:test:ssh:'));
    }

    /**
     * Allocate a stable alternate alias without changing an occupied default.
     *
     * @return void
     */
    public function test_occupied_ssh_hostname_gets_a_stable_suffix(): void
    {
        $environment = $this->environment();
        $remote = null;
        Http::fake(function ($request) use (&$remote) {
            if ($request->method() === 'POST') {
                $remote = $request->data() + ['id' => str_repeat('c', 32)];

                return Http::response(['success' => true, 'result' => $remote]);
            }
            if ($request['name'] === 'ssh.dev-example.example.com') {
                return Http::response(['success' => true, 'result' => [['name' => $request['name'], 'type' => 'A', 'content' => '203.0.113.99']]]);
            }

            return Http::response(['success' => true, 'result' => $remote === null ? [] : [$remote]]);
        });
        $access = app(CloudflareEditorAccess::class);
        $expected = 'ssh-'.$environment->id.'.dev-example.example.com';
        $this->assertSame($expected, $access->ssh($environment, '203.0.113.5'));
        $this->assertSame($expected, $access->ssh($environment, '203.0.113.5'));
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET' && ($request['name'] ?? null) === 'ssh.dev-example.example.com');
        $this->assertCount(1, Http::recorded(fn ($request) => $request->method() === 'POST'));
    }

    /**
     * Stop bounded alias selection with a visible collision and no DNS mutations.
     *
     * @return void
     */
    public function test_all_generated_ssh_names_in_use_fail_without_changing_dns(): void
    {
        $environment = $this->environment();
        Http::fake(fn ($request) => Http::response(['success' => true, 'result' => [['name' => $request['name'], 'type' => 'A']]]));
        try {
            app(CloudflareEditorAccess::class)->ssh($environment, '203.0.113.5');
            $this->fail('Occupied aliases must not be reused.');
        } catch (CloudflareOperationException $exception) {
            $this->assertStringContainsString('already in use', $exception->getMessage());
        }
        Http::assertSentCount(5);
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
        $this->assertDatabaseCount('cloudflare_ssh_hostnames', 0);
    }

    /**
     * Publish the native alias before SSH is enabled on a configured new site.
     *
     * @return void
     */
    public function test_site_publication_provisions_a_disabled_native_ssh_alias(): void
    {
        $environment = $this->environment();
        $worker = Mockery::mock(AerisWorker::class);
        $worker->shouldReceive('identity')->once()->andReturn(['development_ssh_supported' => true]);
        $worker->shouldReceive('developmentSSH')->once()->with('example', Mockery::type(HostedApplication::class))->andReturn(['enabled' => false, 'available' => true, 'hostname' => '203.0.113.5']);
        Http::fake(fn ($request) => Http::response(['success' => true, 'result' => $request->method() === 'POST'
            ? $request->data() + ['id' => str_repeat('c', 32)] : []]));
        app(CloudflareEditorAccess::class)->provisionSSH($environment, $worker);
        $this->assertDatabaseHas('cloudflare_ssh_hostnames', ['site_environment_id' => $environment->id,
            'hostname' => 'ssh.dev-example.example.com', 'state' => 'configured']);
    }

    /**
     * Defer the alias while an unsaved recovery placement is still reserved in the database.
     *
     * @return void
     */
    public function test_site_publication_skips_ssh_while_the_persisted_environment_is_still_reserved(): void
    {
        $environment = $this->environment();
        $environment->forceFill(['worker_action_pending' => 'recovery:example', 'worker_claim_confirmed' => false])->saveOrFail();
        $environment->forceFill(['worker_action_pending' => null, 'worker_claim_confirmed' => true]);
        $worker = Mockery::mock(AerisWorker::class);
        $worker->shouldNotReceive('identity');
        $worker->shouldNotReceive('developmentSSH');
        app(CloudflareEditorAccess::class)->provisionSSH($environment, $worker);
        Http::assertNothingSent();
        $this->assertDatabaseCount('cloudflare_ssh_hostnames', 0);
    }

    /**
     * Leave site creation intact while native SSH still has its unconfigured defaults.
     *
     * @return void
     */
    public function test_site_publication_does_not_publish_an_unavailable_localhost_ssh_address(): void
    {
        $environment = $this->environment();
        $worker = Mockery::mock(AerisWorker::class);
        $worker->shouldReceive('identity')->once()->andReturn(['development_ssh_supported' => true]);
        $worker->shouldReceive('developmentSSH')->once()->with('example', Mockery::type(HostedApplication::class))
            ->andReturn(['enabled' => false, 'available' => false, 'hostname' => 'localhost']);
        app(CloudflareEditorAccess::class)->provisionSSH($environment, $worker);
        Http::assertNothingSent();
        $this->assertDatabaseCount('cloudflare_ssh_hostnames', 0);
    }

    /**
     * Recheck configured browser routes rather than trusting stale local readiness.
     *
     * @return void
     */
    public function test_browser_access_reconciles_its_own_https_gateway_route(): void
    {
        $environment = $this->environment();
        $deployment = CloudflareDeployment::firstOrFail();
        $route = $deployment->routes()->create(['site_environment_id' => $environment->id, 'kind' => 'editor',
            'hostname' => 'editor-dev-example.example.com', 'origin' => 'http://localhost:8091', 'state' => 'configured']);
        $routing = Mockery::mock(CloudflareRouting::class);
        $routing->shouldReceive('ensureWorkerTunnel')->once()->with($environment->worker_connection_id);
        $routing->shouldReceive('reconcile')->once()->with(Mockery::on(fn ($candidate) => $candidate->id === $route->id));
        $this->app->instance(CloudflareRouting::class, $routing);
        $worker = Mockery::mock(AerisWorker::class);
        $worker->shouldReceive('themeEditorOrigin')->once()->with('example', 'https://editor-dev-example.example.com')
            ->andReturn(['origin' => 'https://editor-dev-example.example.com', 'port' => 8091]);
        $this->assertSame('https://editor-dev-example.example.com', app(CloudflareEditorAccess::class)->browser($environment, $worker));
        Http::assertNothingSent();
    }

    /**
     * Retain ownership after an uncertain create so a retry can recover safely.
     *
     * @return void
     */
    public function test_uncertain_create_recovers_the_same_hostname_without_duplicates(): void
    {
        $environment = $this->environment();
        $remote = null;
        $creates = 0;
        Http::fake(function ($request) use (&$remote, &$creates) {
            if ($request->method() === 'POST') {
                $creates++;
                $remote = $request->data() + ['id' => str_repeat('c', 32)];
                throw new ConnectionException('Provider response interrupted.');
            }

            return Http::response(['success' => true, 'result' => $remote === null ? [] : [$remote]]);
        });
        try {
            app(CloudflareEditorAccess::class)->ssh($environment, '203.0.113.5');
            $this->fail('An uncertain DNS creation must not report success.');
        } catch (CloudflareOperationException $exception) {
            $this->assertSame('error', CloudflareSSHHostname::firstOrFail()->state);
        }
        $this->assertSame('ssh.dev-example.example.com', app(CloudflareEditorAccess::class)->ssh($environment, '203.0.113.5'));
        $this->assertSame('configured', CloudflareSSHHostname::firstOrFail()->state);
        $this->assertSame(1, $creates);
    }

    /**
     * Retarget only an exactly owned record when its worker address changes.
     *
     * @return void
     */
    public function test_owned_alias_can_follow_a_changed_worker_address_and_be_deleted(): void
    {
        $environment = $this->environment();
        $remote = null;
        Http::fake(function ($request) use (&$remote) {
            if (in_array($request->method(), ['POST', 'PUT'], true)) {
                $remote = $request->data() + ['id' => str_repeat('c', 32)];

                return Http::response(['success' => true, 'result' => $remote]);
            }
            if ($request->method() === 'DELETE') {
                $remote = null;

                return Http::response(['success' => true, 'result' => ['id' => str_repeat('c', 32)]]);
            }

            return Http::response(['success' => true, 'result' => $remote === null ? [] : [$remote]]);
        });
        $access = app(CloudflareEditorAccess::class);
        $access->ssh($environment, '203.0.113.5');
        $access->ssh($environment, 'worker.example.com');
        $this->assertDatabaseHas('cloudflare_ssh_hostnames', ['target' => 'worker.example.com', 'record_type' => 'CNAME',
            'state' => 'configured', 'pending_target' => null]);
        $environment->update(['worker_action_pending' => 'cleanup:test']);
        $access->removeSSH($environment->id, 'cleanup:test');
        $this->assertDatabaseCount('cloudflare_ssh_hostnames', 0);
        Http::assertSent(fn ($request) => $request->method() === 'PUT' && $request['content'] === 'worker.example.com' && $request['proxied'] === false);
    }

    /**
     * Retain ownership when a provider's delete response cannot be trusted.
     *
     * @return void
     */
    public function test_unconfirmed_delete_keeps_its_native_dns_reservation(): void
    {
        $environment = $this->environment();
        $record = CloudflareSSHHostname::create(['site_environment_id' => $environment->id, 'zone_id' => str_repeat('a', 32),
            'hostname' => 'ssh.dev-example.example.com', 'record_type' => 'A', 'target' => '203.0.113.5',
            'dns_id' => str_repeat('c', 32), 'state' => 'configured']);
        $environment->update(['worker_action_pending' => 'cleanup:test']);
        Http::fake(fn ($request) => Http::response(['success' => true, 'result' => $request->method() === 'DELETE'
            ? ['id' => str_repeat('d', 32)] : [['id' => $record->dns_id, 'name' => $record->hostname,
                'type' => 'A', 'content' => $record->target, 'proxied' => false, 'comment' => 'aeris:test:ssh:'.$record->id]]]));
        try {
            app(CloudflareEditorAccess::class)->removeSSH($environment->id, 'cleanup:test');
            $this->fail('A mismatched deletion must not release ownership.');
        } catch (CloudflareOperationException $exception) {
            $this->assertNotNull($record->fresh());
        }
        $this->assertSame('cleanup:test', $environment->fresh()->worker_action_pending);
    }

    /**
     * Fail visibly rather than adopting a collision that appears after reservation.
     *
     * @return void
     */
    public function test_dns_create_race_returns_a_specific_hostname_collision(): void
    {
        $this->environment();
        Http::fake(['api.cloudflare.com/*' => Http::response(['success' => false, 'errors' => [
            ['code' => 81053, 'message' => 'A record already exists.'],
        ]], 400)]);
        $this->expectException(CloudflareHostnameConflict::class);
        $this->expectExceptionMessage('This hostname is already in use.');
        app(CloudflareApi::class)->request('POST', '/zones/'.str_repeat('a', 32).'/dns_records', ['name' => 'ssh.dev-example.example.com'], true);
    }

    /**
     * Gate access before worker or provider changes when integration is disabled.
     *
     * @return void
     */
    public function test_disabled_integration_cannot_provision_ssh(): void
    {
        $environment = $this->environment();
        Integration::where('provider', 'cloudflare')->update(['enabled' => false]);
        $this->expectException(CloudflareOperationException::class);
        $this->expectExceptionMessage('Enable the Cloudflare integration');
        app(CloudflareEditorAccess::class)->ssh($environment, '203.0.113.5');
    }

    /**
     * Build a settled development site and portal-owned worker tunnel.
     *
     * @return SiteEnvironment Confirmed managed environment.
     */
    private function environment(): SiteEnvironment
    {
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example.com', 'token' => str_repeat('w', 32)]);
        $worker->forceFill(['cloudflare_enabled' => true])->saveOrFail();
        Integration::create(['provider' => 'cloudflare', 'enabled' => true,
            'credentials' => ['token' => 'test-read-token', 'write_token' => 'test-write-token'],
            'settings' => ['account_id' => str_repeat('b', 32), 'zone_id' => str_repeat('a', 32),
                'zone_name' => 'example.com', 'automatic_domains' => true, 'instance_id' => 'test']]);
        $site = Site::create(['application' => 'meros', 'slug' => 'example', 'title' => 'Example']);
        $environment = $site->environments()->create(['name' => 'development', 'worker_site_slug' => 'example',
            'worker_connection_id' => $worker->id, 'worker_claim_confirmed' => true, 'status' => 'ready',
            'url' => 'https://dev-example.example.com', 'port' => 18082]);
        $deployment = CloudflareDeployment::create(['worker_key' => 'worker:'.$worker->id, 'worker_connection_id' => $worker->id,
            'account_id' => str_repeat('b', 32), 'zone_id' => str_repeat('a', 32), 'state' => 'running',
            'name' => 'test', 'tunnel_id' => '12345678-1234-1234-1234-123456789abc']);
        $deployment->routes()->create(['site_environment_id' => $environment->id, 'kind' => 'site',
            'hostname' => 'dev-example.example.com', 'origin' => 'http://localhost:18082', 'state' => 'configured']);

        return $environment;
    }
}
