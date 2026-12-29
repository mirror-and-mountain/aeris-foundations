<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Alerts\Models\AlertDelivery;
use MM\Aeris\Alerts\Services\AlertEvents;
use MM\Aeris\CustomerPortal\Models\PortalPlan;
use MM\Aeris\CustomerPortal\Models\PortalPurchase;
use MM\Aeris\CustomerPortal\Models\PortalSiteRequest;
use MM\Aeris\CustomerPortal\ServiceTypes\WebHosting;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Features\Models\FeatureConfiguration;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareWorkerCompatibility;
use MM\Aeris\Integrations\GitHub\Services\InfrastructureActions;
use MM\Aeris\Integrations\Models\Integration;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Sites\Models\SiteRecovery;
use MM\Aeris\Sites\Services\EnvironmentSizes;
use MM\Aeris\Users\Models\User;
use MM\Aeris\Workers\Jobs\ReplenishWorkerPool;
use MM\Aeris\Workers\Models\Location;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Models\WorkerPool;
use MM\Aeris\Workers\Services\AerisWorker;
use MM\Aeris\Workers\Services\InfrastructureInstallationPolicy;
use MM\Aeris\Workers\Services\InfrastructureProvisioning;
use MM\Aeris\Workers\Services\WorkerPools;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class WorkerPoolsTest extends TestCase
{
    use RefreshDatabase;
    use UsesPortalAuthentication;

    /**
     * Authenticate an operator without making infrastructure requests.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.aeris_worker.local_portal_enabled' => true]);
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        Http::preventStrayRequests();
        $this->mock(CloudflareWorkerCompatibility::class)->shouldReceive('status')->andReturn(['operational' => true]);
    }

    /**
     * Pools, profiles and locations follow offering Web Hosting to customers and stay with super admins.
     *
     * @return void
     */
    public function test_pools_follow_customer_hosting_and_require_a_super_admin(): void
    {
        $this->get(route('workers.index'))->assertOk()->assertDontSee(route('infrastructure.pools.index'))
            ->assertDontSee(route('infrastructure.locations.index'));
        $this->get(route('infrastructure.pools.index'))->assertNotFound();
        $this->get(route('infrastructure.locations.index'))->assertNotFound();
        $this->enableHosting();
        $this->get(route('workers.index'))->assertOk()->assertSee(route('infrastructure.pools.index'))
            ->assertSee(route('infrastructure.locations.index'));
        $this->get(route('infrastructure.pools.index'))->assertOk()
            ->assertDontSee('Automatic server provisioning is not enabled');
        $this->get(route('infrastructure.pools.create'))->assertOk()
            ->assertSee('Add at least one location and one machine size before creating pools.')->assertDontSee('Dedicated to');
        $operator = auth('web')->user();
        $this->actingAs(User::create(['name' => 'Organization manager', 'role' => PortalRole::OrganizationManager,
            'email' => 'organization-manager@example.test', 'password' => 'example-password']), 'web');
        $this->get(route('infrastructure.pools.index'))->assertForbidden();
        $this->actingAs($operator, 'web');
        PortalSetting::current()->update(['web_hosting_enabled' => false]);
        $this->get(route('infrastructure.pools.index'))->assertNotFound();
        $this->get(route('infrastructure.locations.index'))->assertNotFound();
    }

    /**
     * Name locations uniquely and keep them while connectors, pools or plans depend on them.
     *
     * @return void
     */
    public function test_locations_are_unique_and_cannot_be_deleted_while_in_use(): void
    {
        $this->enableHosting();
        $this->post(route('infrastructure.locations.store'), ['name' => 'London'])->assertSessionHasNoErrors();
        $this->post(route('infrastructure.locations.store'), ['name' => 'London'])->assertSessionHasErrors('name');
        $location = Location::sole();
        $this->put(route('infrastructure.locations.update', $location), ['name' => 'London 1'])->assertSessionHasNoErrors();
        $this->assertSame('London 1', $location->fresh()->name);
        $connector = $this->connector($location);
        $this->delete(route('infrastructure.locations.destroy', $location))->assertSessionHasErrors('location');
        DB::table('provisioning_connectors')->where('id', $connector)->delete();
        $this->delete(route('infrastructure.locations.destroy', $location))->assertSessionHasNoErrors();
        $this->assertDatabaseCount('locations', 0);
    }

    /**
     * Offer a pool only profiles whose connector provisions into the pool's location.
     *
     * @return void
     */
    public function test_pool_profiles_must_provision_into_the_pool_location(): void
    {
        $this->enableHosting();
        [$pool, $profile] = $this->profiledPool();
        $elsewhere = $this->connector($this->location('New York'), 'New York infra');
        DB::table('provisioning_profiles')->where('id', $profile)->update(['provisioning_connector_id' => $elsewhere,
            'worker_version' => 'v1.0.0-beta.1', 'runtime_version' => 'v1.0.0-beta.1',
            'runtime_reference' => 'ghcr.io/mirror-and-mountain/aeris-worker-release@sha256:'.str_repeat('a', 64)]);
        $this->assertSame(0, $pool->profiles()->count());
        $this->get(route('infrastructure.runs.index', $pool))->assertOk()->assertDontSee('name="profile_id"', false);
        $actions = $this->mock(InfrastructureActions::class);
        $actions->shouldReceive('target')->andReturn(['repository' => 'example/infra', 'workflow' => 'provision-worker.yml',
            'ref' => 'main', 'environment' => 'test', 'installation_id' => '1']);
        $actions->shouldNotReceive('dispatch');
        $this->post(route('infrastructure.runs.store', $pool), [
            'profile_id' => $profile, 'operation' => 'preflight', 'private_address' => '10.42.0.20/24',
        ])->assertSessionHasErrors('profile_id');
        $update = array_replace($this->policyInput(), ['name' => $pool->name, 'mode' => $pool->mode,
            'automatic_profile_id' => $profile, 'automatic_addresses' => '10.42.0.20/24']);
        $this->put(route('infrastructure.pools.update', $pool), $update)->assertSessionHasErrors('automatic_profile_id');
        DB::table('provisioning_profiles')->where('id', $profile)
            ->update(['provisioning_connector_id' => DB::table('provisioning_connectors')->where('name', 'Infra')->value('id')]);
        $this->put(route('infrastructure.pools.update', $pool), $update)->assertSessionHasNoErrors();
        $this->assertSame($profile, $pool->fresh()->automatic_profile_id);
    }

    /**
     * Dispatch the reviewed workflow with a scoped installation token and track its run.
     *
     * @return void
     */
    public function test_operator_can_dispatch_and_refresh_preparation_without_registering_workers(): void
    {
        $empty = $this->pool();
        [$pool, $profile] = $this->profiledPool('dedicated');
        $this->get(route('infrastructure.runs.index', $pool))->assertNotFound();
        $this->enableHosting();
        $this->get(route('infrastructure.runs.index', $empty))->assertOk()->assertSee('No provisioning profile matches this pool')
            ->assertSee(route('infrastructure.profiles'))->assertDontSee('name="profile_id"', false);
        $file = tmpfile();
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);
        fwrite($file, $pem);
        fflush($file);
        config(['aeris.github_infrastructure' => ['app_id' => '123', 'installation_id' => '456',
            'key_path' => stream_get_meta_data($file)['uri']]]);
        $this->get(route('infrastructure.runs.index', $pool))->assertOk()->assertSee('Profile dedicated')
            ->assertSee('Infra (example/infra, test)')
            ->assertSee(route('infrastructure.pools.edit', $pool));
        Http::fake([
            'https://api.github.com/app/installations/456/access_tokens' => Http::response(['token' => 'test-installation'], 201),
            'https://api.github.com/repos/example/infra/actions/workflows/provision-worker.yml/dispatches' => Http::sequence()
                ->push(['workflow_run_id' => 987])->pushStatus(504),
            'https://api.github.com/repos/example/infra/actions/runs/987' => Http::sequence()
                ->pushStatus(502)->push(['id' => 987, 'conclusion' => 'success', 'head_sha' => str_repeat('c', 40)]),
        ]);
        $url = route('infrastructure.runs.store', $pool);
        $data = ['profile_id' => $profile, 'operation' => 'preflight', 'private_address' => '10.42.0.20/24'];
        $this->post($url, $data)->assertRedirect()->assertSessionHasNoErrors();
        $run = DB::table('infrastructure_runs')->sole();
        $this->assertSame(987, $run->run_id);
        $this->assertNull($run->commit_sha);
        $this->get(route('infrastructure.runs.index', $pool))->assertOk()->assertSee('commit not recorded yet');
        Http::assertSent(fn ($request) => $request->url() === 'https://api.github.com/app/installations/456/access_tokens'
            && $request['repositories'] === ['infra'] && $request['permissions'] === ['actions' => 'write']);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/dispatches')
            && $request->hasHeader('Authorization', 'Bearer test-installation')
            && collect($request['inputs'])->except('profile_json')->sortKeys()->all() === collect(['environment' => 'test',
                'pool_id' => (string) $pool->id, 'request_id' => $run->id, 'profile' => 'portal-'.$profile, 'package_id' => 'rock-8',
                'pool_mode' => $pool->mode, 'private_address' => '10.42.0.20/24', 'preflight' => 'true',
                'operation' => 'preview'])->sortKeys()->all()
            && json_decode($request['inputs']['profile_json'], true)['pool_mode'] === $pool->mode);
        $this->post(route('infrastructure.runs.refresh', [$pool, $run->id]))->assertSessionHasNoErrors();
        $this->assertSame(str_repeat('c', 40), DB::table('infrastructure_runs')->sole()->commit_sha);
        $this->get(route('infrastructure.runs.index', $pool))->assertOk()->assertSee('success')
            ->assertSee('https://github.com/example/infra/actions/runs/987')->assertDontSee('test-installation')
            ->assertSee('https://github.com/example/infra/commit/'.str_repeat('c', 40));
        $this->post($url, $data)->assertSessionHasErrors('github');
        $this->assertDatabaseHas('infrastructure_runs', ['status' => 'unconfirmed', 'run_id' => null]);
        Http::assertSentCount(8);
        $this->assertSame(0, $pool->workers()->count());
        fclose($file);
    }

    /**
     * Dispatch a billable provisioning run only after its release and queue preconditions pass.
     *
     * @return void
     */
    public function test_operator_can_dispatch_a_provision_run_with_immutable_releases(): void
    {
        $this->enableHosting();
        [$pool, $profile] = $this->profiledPool();
        DB::table('provisioning_profiles')->where('id', $profile)->update([
            'worker_version' => 'v1.0.0-beta.1',
            'runtime_version' => 'v1.0.0-beta.1',
            'runtime_reference' => 'ghcr.io/mirror-and-mountain/aeris-worker-release@sha256:'.str_repeat('a', 64),
        ]);
        config(['aeris.worker_bundle_queue_connection' => 'database', 'queue.connections.database.retry_after' => 1200]);
        $actions = $this->mock(InfrastructureActions::class);
        $target = ['repository' => 'example/infra', 'workflow' => 'provision-worker.yml', 'ref' => '1.x', 'environment' => 'test'];
        $actions->shouldReceive('target')->once()->andReturn($target);
        $actions->shouldReceive('run')->once()->with(988, $target)->andReturn(['status' => 'queued', 'commit' => null]);
        $actions->shouldReceive('dispatch')->once()->withArgs(fn (array $inputs): bool => $inputs['operation'] === 'provision' && $inputs['preflight'] === 'true'
            && $inputs['request_id'] === DB::table('infrastructure_runs')->value('id')
        )->andReturn(988);

        $this->post(route('infrastructure.runs.store', $pool), [
            'profile_id' => $profile, 'operation' => 'provision', 'private_address' => '10.42.0.20/24',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $run = DB::table('infrastructure_runs')->sole();
        $this->assertSame('provision', $run->operation);
        $this->assertTrue((bool) $run->preflight);
        $this->assertSame(988, $run->run_id);
        $this->assertSame(['worker_version' => 'v1.0.0-beta.1', 'runtime_version' => 'v1.0.0-beta.1',
            'runtime_reference' => 'ghcr.io/mirror-and-mountain/aeris-worker-release@sha256:'.str_repeat('a', 64)],
            json_decode($run->release_snapshot, true, flags: JSON_THROW_ON_ERROR));
        $snapshot = app(InfrastructureInstallationPolicy::class)->forRun($run);
        $this->assertEquals($snapshot['releases'], $snapshot['profile']->releases);
        $this->assertSame(1, AlertDelivery::where('type', 'infrastructure.queued')->count());
        $this->assertSame('10.42.0.20', AlertDelivery::where('type', 'infrastructure.queued')->value('context')['address']);
    }

    /**
     * Expand mixed address inventories and reject unsafe, overlapping or oversized ranges.
     *
     * @return void
     */
    public function test_reserved_address_ranges_are_bounded_and_validated(): void
    {
        $this->assertSame(['10.0.0.2/24', '10.0.0.3/24', '10.0.0.8/24'],
            InfrastructureProvisioning::expandAddresses("10.0.0.2-10.0.0.3/24\n10.0.0.8/24"));
        $this->assertCount(1000, InfrastructureProvisioning::expandAddresses('10.0.0.1-10.0.3.232/16'));
        foreach ([
            '10.0.0.3-10.0.0.2/24',
            '10.0.0.0-10.0.0.2/24',
            '10.0.0.254-10.0.0.255/24',
            '10.0.0.254-10.0.1.1/24',
            '8.8.8.1-8.8.8.2/24',
            '10.0.0.1-10.0.3.233/16',
            '10.0.0.1-10.0.0.2',
            "10.0.0.1-10.0.0.3/24\n10.0.0.3/25",
            "10.0.0.1-10.0.3.232/16\n10.0.4.1/16",
        ] as $invalid) {
            try {
                InfrastructureProvisioning::expandAddresses($invalid);
                $this->fail('Accepted invalid address inventory: '.$invalid);
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('automatic_addresses', $exception->errors());
            }
        }
    }

    /**
     * Replenish an opted-in pool only after a claim or headroom deficit, without duplicate runs.
     *
     * @return void
     */
    public function test_replenishment_respects_targets_inventory_and_reserved_addresses(): void
    {
        $this->enableHosting();
        [$pool, $profile] = $this->profiledPool();
        DB::table('provisioning_profiles')->where('id', $profile)->update([
            'worker_version' => 'v1.0.0-beta.1', 'runtime_version' => 'v1.0.0-beta.1',
            'runtime_reference' => 'ghcr.io/mirror-and-mountain/aeris-worker-release@sha256:'.str_repeat('a', 64),
        ]);
        config(['aeris.worker_bundle_queue_connection' => 'database', 'queue.connections.database.retry_after' => 1200]);
        $settings = array_replace($this->policyInput(), ['name' => $pool->name, 'automatic_profile_id' => $profile,
            'automatic_addresses' => '10.0.0.2-10.0.0.3/24']);
        unset($settings['mode']);
        $this->get(route('infrastructure.pools.edit', $pool))->assertOk()->assertSee('Automatic server provisioning');
        $this->put(route('infrastructure.pools.update', $pool), array_replace($settings, [
            'automatic_addresses' => "10.0.0.3/24\n10.0.0.3/25",
        ]))->assertSessionHasErrors('automatic_addresses');
        $this->put(route('infrastructure.pools.update', $pool), $settings)->assertSessionHasNoErrors();
        $this->assertSame(['10.0.0.2/24', '10.0.0.3/24'], $pool->fresh()->automatic_addresses);

        $worker = $this->worker($pool);
        $worker->update(['resource_status' => $worker->resource_status + ['environment_limit_supported' => true,
            'max_environments' => 0, 'environment_slots_used' => 0, 'environments_registered' => 0]]);
        $this->recordRun($pool, 'failure');
        $actions = $this->mock(InfrastructureActions::class);
        $target = ['repository' => 'example/infra', 'workflow' => 'provision-worker.yml', 'ref' => '1.x', 'environment' => 'test'];
        $actions->shouldReceive('target')->once()->andReturn($target);
        $actions->shouldReceive('run')->once()->with(988, $target)->andReturn(['status' => 'queued', 'commit' => null]);
        $actions->shouldReceive('dispatch')->once()->withArgs(fn (array $inputs): bool => $inputs['operation'] === 'provision'
            && $inputs['preflight'] === 'true' && $inputs['private_address'] === '10.0.0.3/24'
            && DB::table('infrastructure_runs')->where('id', $inputs['request_id'])->value('status') === 'unconfirmed'
        )->andReturn(988);

        Http::fake(['https://worker.example.test/v1/worker' => fn () => Http::response(['service' => 'aeris-worker',
            'api_version' => '1', 'resources' => $worker->fresh()->resource_status])]);
        $check = fn () => (new ReplenishWorkerPool($pool->id))->handle(app(InfrastructureProvisioning::class), $actions);
        $check();
        $this->assertDatabaseCount('infrastructure_runs', 1);
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $this->environment($organization, 'new-site', $worker)->update(['status' => 'provisioning']);
        $pool->update(['maximum_workers' => 1]);
        $check();
        $this->assertDatabaseCount('infrastructure_runs', 1);
        $pool->update(['maximum_workers' => 2]);
        $check();
        $check();
        $this->assertDatabaseCount('infrastructure_runs', 2);
        $this->assertDatabaseHas('infrastructure_runs', ['run_id' => 988, 'private_address' => '10.0.0.3/24', 'status' => 'queued']);
    }

    /**
     * Reject unsafe provisioning requests before dispatching a provider workflow.
     *
     * @return void
     */
    public function test_provisioning_requires_durable_queue_release_capacity_and_unused_address(): void
    {
        $this->enableHosting();
        [$pool, $profile] = $this->profiledPool();
        $url = route('infrastructure.runs.store', $pool);
        $input = ['profile_id' => $profile, 'operation' => 'provision', 'private_address' => '10.42.0.20/24'];
        config(['aeris.worker_bundle_queue_connection' => 'database', 'queue.connections.database.retry_after' => 1200]);
        $actions = $this->mock(InfrastructureActions::class);
        $actions->shouldReceive('target')->times(3)->andReturn([
            'repository' => 'example/infra', 'workflow' => 'provision-worker.yml', 'ref' => '1.x', 'environment' => 'test',
        ]);
        $actions->shouldNotReceive('dispatch');

        $pool->update(['maximum_workers' => 1]);
        $this->worker($pool, 'existing-worker');
        $this->post($url, $input)->assertSessionHasErrors('profile_id');
        DB::table('provisioning_profiles')->where('id', $profile)->update([
            'worker_version' => 'v1.0.0-beta.1',
            'runtime_version' => 'v1.0.0-beta.1',
            'runtime_reference' => 'ghcr.io/mirror-and-mountain/aeris-worker-release@sha256:'.str_repeat('a', 64),
        ]);
        $this->post($url, $input)->assertSessionHasErrors('operation');
        $pool->update(['maximum_workers' => 10]);

        $addressOwner = $this->worker(null, 'address-owner');
        $addressOwner->forceFill(['url' => 'https://10.42.0.20:8443'])->saveOrFail();
        $this->post($url, $input)->assertSessionHasErrors('private_address');
        $this->assertDatabaseCount('infrastructure_runs', 0);

        config(['queue.connections.database.retry_after' => 900]);
        $this->post($url, [
            'profile_id' => $profile, 'operation' => 'provision', 'private_address' => '10.42.1.20/24',
        ])->assertSessionHasErrors('operation');
    }

    /**
     * Block invalid guest addresses and disabled pools before contacting GitHub.
     *
     * @return void
     */
    public function test_preparation_requires_an_enabled_pool_and_private_host(): void
    {
        $this->enableHosting();
        [$pool, $profile] = $this->profiledPool();
        $url = route('infrastructure.runs.store', $pool);
        foreach (['10.0.0.0/24', '10.0.0.255/24', '8.8.8.8/24', '192.168.0.1/8'] as $ip) {
            $this->post($url, ['profile_id' => $profile, 'operation' => 'preview', 'private_address' => $ip])
                ->assertSessionHasErrors('private_address');
        }
        $this->post($url, ['profile' => 'krystal-ubuntu-shared', 'operation' => 'preview', 'private_address' => '10.42.0.20/24'])
            ->assertSessionHasErrors('profile_id');
        $pool->update(['enabled' => false]);
        $this->post($url)->assertNotFound();
        Http::assertNothingSent();
    }

    /**
     * Do not dispatch using a pool disabled after route binding.
     *
     * @return void
     */
    public function test_preparation_rechecks_pool_before_journaling_dispatch(): void
    {
        $this->enableHosting();
        [$pool, $profile] = $this->profiledPool();
        $actions = $this->mock(InfrastructureActions::class);
        $actions->shouldReceive('target')->once()->andReturnUsing(function () use ($pool): array {
            $pool->update(['enabled' => false]);

            return ['repository' => 'example/infra', 'workflow' => 'provision-worker.yml', 'ref' => 'main', 'environment' => 'test'];
        });
        $actions->shouldNotReceive('dispatch');

        $this->post(route('infrastructure.runs.store', $pool), [
            'profile_id' => $profile, 'operation' => 'preview', 'private_address' => '10.42.0.20/24',
        ])->assertNotFound();
        $this->assertDatabaseCount('infrastructure_runs', 0);
    }

    /**
     * Show recorded provisioning phases without treating them as worker readiness.
     *
     * @return void
     */
    public function test_pool_preparation_history_shows_authenticated_event_ids(): void
    {
        $this->enableHosting();
        $pool = $this->pool();
        $run = (string) Str::uuid();
        $event = (string) Str::uuid();
        DB::table('infrastructure_runs')->insert(['id' => $run, 'worker_pool_id' => $pool->id,
            'repository' => 'example/infra', 'workflow' => 'provision-worker.yml', 'ref' => '1.x',
            'commit_sha' => str_repeat('a', 40), 'environment' => 'test', 'profile' => 'test', 'private_address' => '10.0.0.2/24',
            'preflight' => false, 'operation' => 'provision', 'run_id' => 987, 'status' => 'in_progress',
            'created_at' => now(), 'updated_at' => now()]);
        DB::table('infrastructure_run_events')->insert(['id' => $event, 'infrastructure_run_id' => $run,
            'phase' => 'installation_reported', 'payload' => '{}', 'created_at' => now()]);
        $this->get(route('infrastructure.runs.index', $pool))->assertOk()
            ->assertSee('Provisioning / in_progress')->assertSee('Recorded provisioning events')
            ->assertSee('not independent worker readiness')->assertSee('installation_reported')->assertSee($event)
            ->assertSee('Connector version')->assertSee('https://github.com/example/infra/commit/'.str_repeat('a', 40));
    }

    /**
     * Keep an operator's confirmed installation failure distinct from the GitHub workflow.
     *
     * @return void
     */
    public function test_operator_can_record_a_provisioning_failure_without_changing_github_status(): void
    {
        $this->enableHosting();
        $pool = $this->pool();
        $run = $this->recordRun($pool);
        $url = route('infrastructure.runs.failure', [$pool, $run]);
        $this->get(route('infrastructure.runs.index', $pool))->assertOk()->assertSee('Mark provisioning failed')
            ->assertSee('GitHub workflow')->assertSee($run);
        DB::table('infrastructure_runs')->where('id', $run)->update(['run_id' => null]);
        $this->get(route('infrastructure.runs.index', $pool))->assertOk()->assertSee($url);
        DB::table('infrastructure_runs')->where('id', $run)->update(['run_id' => 987]);
        $this->post($url, ['confirmation' => 'incorrect', 'reason' => 'Installer exceeded memory'])
            ->assertSessionHasErrors('confirmation');
        $this->post($url, ['confirmation' => $run])->assertSessionHasErrors('reason');
        $this->assertDatabaseHas('infrastructure_runs', ['id' => $run, 'status' => 'success', 'operator_failed_at' => null]);
        $this->post($url, ['confirmation' => $run, 'reason' => 'Installer exceeded memory'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $record = DB::table('infrastructure_runs')->where('id', $run)->first();
        $this->assertSame('success', $record->status);
        $this->assertSame('Installer exceeded memory', $record->operator_failure_reason);
        $this->assertSame((string) auth('web')->id(), $record->operator_failure_by);
        $this->assertNotNull($record->operator_failed_at);
        $this->assertSame(1, AlertDelivery::where('type', 'infrastructure.failed')->count());
        $this->get(route('infrastructure.runs.index', $pool))->assertOk()
            ->assertSee('Provisioning marked failed by an operator')->assertSee('Installer exceeded memory')
            ->assertDontSee($url);
        $this->post($url, ['confirmation' => $run, 'reason' => 'Replace audit record'])
            ->assertSessionHasErrors('confirmation');
        $actions = $this->mock(InfrastructureActions::class);
        $actions->shouldReceive('target')->once()->andReturn([]);
        $actions->shouldReceive('run')->once()->andReturn(['status' => 'success', 'commit' => null]);
        $this->post(route('infrastructure.runs.refresh', [$pool, $run]))->assertRedirect();
        $this->assertDatabaseHas('infrastructure_runs', ['id' => $run, 'status' => 'success',
            'operator_failure_reason' => 'Installer exceeded memory']);
    }

    /**
     * Failed workflows and ready provisioned workers each email the operator recipients once.
     *
     * @return void
     */
    public function test_infrastructure_alerts_report_failed_workflows_and_ready_workers_once(): void
    {
        $this->enableHosting();
        $pool = $this->pool();
        $failed = $this->recordRun($pool, 'in_progress');
        $actions = $this->mock(InfrastructureActions::class);
        $actions->shouldReceive('target')->twice()->andReturn([]);
        $actions->shouldReceive('run')->twice()->andReturn(['status' => 'failure', 'commit' => null]);
        $this->post(route('infrastructure.runs.refresh', [$pool, $failed]))->assertRedirect();
        $this->post(route('infrastructure.runs.refresh', [$pool, $failed]))->assertRedirect();
        $this->assertSame(1, AlertDelivery::where('type', 'infrastructure.failed')->count());

        $worker = $this->worker($pool);
        $run = $this->recordRun($pool);
        DB::table('infrastructure_runs')->where('id', $run)->update(['worker_connection_id' => $worker->id, 'bundle_state' => 'consumed']);
        app(AlertEvents::class)->workerProvisioned($worker);
        app(AlertEvents::class)->workerProvisioned($worker);
        $delivery = AlertDelivery::where('type', 'infrastructure.succeeded')->sole();
        $this->assertSame($pool->name, $delivery->context['pool']);
        $this->get(route('settings.mail'))->assertOk()->assertSee('Site Infrastructure')->assertSee('Machine provisioned and ready');
    }

    /**
     * Reject stale, unrelated and unauthorized failure confirmations.
     *
     * @return void
     */
    public function test_provisioning_failure_requires_a_successful_run_in_the_selected_pool_and_an_admin(): void
    {
        $this->enableHosting();
        $pool = $this->pool();
        $other = $this->pool('dedicated');
        $run = $this->recordRun($pool, 'in_progress');
        $data = ['confirmation' => $run, 'reason' => 'Installer failed'];
        $this->post(route('infrastructure.runs.failure', [$pool, $run]), $data)->assertSessionHasErrors('confirmation');
        $this->post(route('infrastructure.runs.failure', [$other, $run]), $data)->assertNotFound();
        DB::table('infrastructure_runs')->where('id', $run)->update(['status' => 'success', 'operation' => 'preview']);
        $this->post(route('infrastructure.runs.failure', [$pool, $run]), $data)->assertSessionHasErrors('confirmation');
        DB::table('infrastructure_runs')->where('id', $run)->update(['operation' => 'provision']);
        $this->actingAs(User::create(['name' => 'Manager', 'role' => PortalRole::OrganizationManager,
            'email' => 'restricted@example.test', 'password' => 'example-password']), 'web');
        $this->post(route('infrastructure.runs.failure', [$pool, $run]), $data)->assertForbidden();
        $this->assertDatabaseHas('infrastructure_runs', ['id' => $run, 'operator_failed_at' => null]);
    }

    /**
     * Delete an unused pool and its finished local run history only after explicit confirmation.
     *
     * @return void
     */
    public function test_unused_pool_deletion_requires_confirmation_and_removes_finished_run_history(): void
    {
        $this->enableHosting();
        $pool = $this->pool();
        $run = $this->recordRun($pool, 'in_progress');
        $event = (string) Str::uuid();
        DB::table('infrastructure_run_events')->insert(['id' => $event, 'infrastructure_run_id' => $run,
            'phase' => 'requested', 'payload' => '{}', 'created_at' => now()]);
        $url = route('infrastructure.pools.destroy', $pool);
        $this->get(route('infrastructure.pools.edit', $pool))->assertSee('Delete worker pool')
            ->assertSee('permanently deletes this pool');
        $this->delete($url, ['confirmation' => 'wrong', 'inspected' => 1])->assertSessionHasErrors('confirmation');
        $this->delete($url, ['confirmation' => $pool->name])->assertSessionHasErrors('inspected');
        $this->delete($url, ['confirmation' => $pool->name, 'inspected' => 1])->assertSessionHasErrors('pool');
        DB::table('infrastructure_runs')->where('id', $run)->update(['status' => 'failure', 'bundle_state' => 'building']);
        $this->delete($url, ['confirmation' => $pool->name, 'inspected' => 1])->assertSessionHasErrors('pool');
        DB::table('infrastructure_runs')->where('id', $run)->update(['bundle_state' => 'failed']);
        $this->delete($url, ['confirmation' => $pool->name, 'inspected' => 1])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('worker_pools', ['id' => $pool->id]);
        $this->assertDatabaseMissing('infrastructure_runs', ['id' => $run]);
        $this->assertDatabaseMissing('infrastructure_run_events', ['id' => $event]);
    }

    /**
     * Preserve pools referenced by workers, plans and immutable site-order snapshots.
     *
     * @return void
     */
    public function test_pool_deletion_refuses_workers_and_recorded_orders(): void
    {
        $this->enableHosting();
        $pool = $this->pool();
        $url = route('infrastructure.pools.destroy', $pool);
        $data = ['confirmation' => $pool->name, 'inspected' => 1];
        $worker = $this->worker($pool);
        $this->delete($url, $data)->assertSessionHasErrors('pool');
        $worker->forceFill(['worker_pool_id' => null])->saveOrFail();
        $organization = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        PortalSiteRequest::create(['application' => 'meros', 'organization_id' => $organization->id, 'slug' => 'first',
            'title' => 'First', 'status' => 'ready', 'plan_snapshot' => ['worker_pool' => ['id' => $pool->id]]]);
        $this->delete($url, $data)->assertSessionHasErrors('pool');
        $this->assertDatabaseHas('worker_pools', ['id' => $pool->id]);
    }

    /**
     * Restrict pool deletion to administrators with infrastructure policies enabled.
     *
     * @return void
     */
    public function test_pool_deletion_requires_enabled_policies_and_an_admin(): void
    {
        $pool = $this->pool();
        $url = route('infrastructure.pools.destroy', $pool);
        $data = ['confirmation' => $pool->name, 'inspected' => 1];
        $this->delete($url, $data)->assertNotFound();
        $this->enableHosting();
        $this->actingAs(User::create(['name' => 'Manager', 'role' => PortalRole::OrganizationManager,
            'email' => 'restricted@example.test', 'password' => 'example-password']), 'web');
        $this->delete($url, $data)->assertForbidden();
        $this->assertDatabaseHas('worker_pools', ['id' => $pool->id]);
    }

    /**
     * Configure profiles and dispatch an immutable, pool-matched preparation snapshot.
     *
     * @return void
     */
    public function test_operator_profiles_are_validated_and_used_for_preparation(): void
    {
        $this->enableHosting();
        $size = DB::table('provider_sizes')->insertGetId([
            'provider' => 'Katapult', 'name' => 'Rock', 'package_id' => 'rock-8',
            'memory_gb' => 8, 'cpu_cores' => 4, 'storage_gb' => 100, 'usage' => 'shared',
            'max_development_environments' => 2, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $connector = $this->connector($this->location());
        $row = ['name' => 'Shared workers', 'provider_size_id' => $size, 'provisioning_connector_id' => $connector, 'system_disk_gb' => 80,
            'api_port' => 8443, 'site_cpu_millis' => 3600, 'site_memory_mb' => 7373, 'site_disk_mb' => 60000,
            'worker_version' => 'v1.0.0-beta.14', 'runtime_version' => 'v1.0.0-beta.14',
            'runtime_reference' => 'ghcr.io/mirror-and-mountain/aeris-worker-release@sha256:'.str_repeat('a', 64)];
        $url = route('infrastructure.profiles.update');
        $this->get(route('infrastructure.profiles'))->assertOk()->assertSee('Provisioning profiles')
            ->assertSee('Worker version tag')->assertSee('Runtime release digest reference')
            ->assertSee('x-on:change="changeSize(profile)"', false)
            ->assertSee('\u0022cpu_cores\u0022:4,\u0022memory_gb\u0022:8,\u0022storage_gb\u0022:100', false);
        $this->put($url, ['catalog_ready' => 1, 'version' => 0, 'profiles' => [$row]])->assertSessionHasNoErrors();
        $profile = DB::table('provisioning_profiles')->sole();
        $this->assertSame('Shared workers', $profile->name);
        $this->assertSame($row['runtime_reference'], $profile->runtime_reference);
        $this->put($url, ['catalog_ready' => 1, 'version' => 0, 'profiles' => []])->assertSessionHasErrors('profiles');
        $this->put($url, ['catalog_ready' => 1, 'version' => 1, 'profiles' => [
            array_replace($row, ['id' => $profile->id, 'site_memory_mb' => 7374]),
        ]])->assertSessionHasErrors('profiles.0');
        $this->assertSame(7373, DB::table('provisioning_profiles')->sole()->site_memory_mb);
        foreach ([
            ['worker_version' => 'latest'],
            ['runtime_version' => null],
            ['runtime_reference' => 'image:latest'],
            ['worker_version' => 'v1.0.0-01'],
        ] as $invalid) {
            $this->put($url, ['catalog_ready' => 1, 'version' => 1, 'profiles' => [
                array_replace($row, ['id' => $profile->id], $invalid),
            ]])->assertSessionHasErrors('profiles.0');
        }
        $this->put(route('infrastructure.provider-sizes.update'), [
            'catalog_ready' => 1, 'version' => 0,
        ])->assertSessionHasErrors('sizes');
        $this->assertDatabaseHas('provider_sizes', ['id' => $size]);

        $pool = WorkerPool::create($this->policyInput() + ['provider_size_id' => $size, 'location_id' => $this->location()->id]);
        $this->get(route('infrastructure.runs.index', $pool))->assertOk()->assertSee('Shared workers');
        $actions = $this->mock(InfrastructureActions::class);
        $actions->shouldReceive('target')->twice()->andReturn([
            'repository' => 'example/infra', 'workflow' => 'provision-worker.yml', 'ref' => 'main', 'environment' => 'test',
        ]);
        $testTransactionLevel = DB::transactionLevel();
        $actions->shouldReceive('dispatch')->once()->withArgs(function (array $inputs) use ($profile, $row, $testTransactionLevel): bool {
            $terms = json_decode($inputs['profile_json'], true, flags: JSON_THROW_ON_ERROR);

            return DB::transactionLevel() === $testTransactionLevel && DB::table('infrastructure_runs')->where('id', $inputs['request_id'])->exists()
                && $inputs['profile'] === 'portal-'.$profile->id && $inputs['package_id'] === 'rock-8'
                && $terms['pool_mode'] === 'shared' && $terms['worker']['site_memory_mb'] === 7373
                && $terms['releases'] === ['worker_version' => $row['worker_version'],
                    'runtime_version' => $row['runtime_version'], 'runtime_reference' => $row['runtime_reference']]
                && ! array_key_exists('worker_version', $terms['worker']);
        })->andReturn(987);
        $this->post(route('infrastructure.runs.store', $pool), [
            'profile_id' => $profile->id, 'operation' => 'preflight', 'private_address' => '10.42.0.20/24',
        ])->assertSessionHasNoErrors();
        $run = DB::table('infrastructure_runs')->sole();
        $this->assertSame('Shared workers', $run->profile_name);
        $this->assertSame('rock-8', $run->provider_package_id);
        $this->assertSame(7373, json_decode($run->profile_payload, true, flags: JSON_THROW_ON_ERROR)['worker']['site_memory_mb']);
        $release = json_decode($run->release_snapshot, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(['worker_version' => $row['worker_version'], 'runtime_version' => $row['runtime_version'],
            'runtime_reference' => $row['runtime_reference']], $release);
        $policy = json_decode($run->installation_policy, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(1, $policy->schema_version);
        $this->assertSame(60000, $policy->site_disk_mb);
        $this->assertSame(3600, $policy->resources->cpu_millis);
        $this->assertSame(7373, $policy->resources->memory_mb);
        $this->assertSame(0, $policy->resources->max_environments);
        $this->assertSame(2, $policy->resources->environment_type_limits->development);
        $this->assertSame(0, $policy->resources->environment_type_limits->production);
        $this->assertSame([], get_object_vars($policy->resources->hosting_size_policy));
        $this->get(route('infrastructure.runs.index', $pool))->assertOk()
            ->assertSee('Recorded profile settings')->assertSee('rock-8')
            ->assertSee('Provisioning releases')->assertSee($row['runtime_reference'])
            ->assertSee('Recorded capacity policy')->assertSee('Preparation does not install or enforce them.');
        $this->put($url, ['catalog_ready' => 1, 'version' => 1, 'profiles' => [
            array_replace($row, ['id' => $profile->id, 'site_memory_mb' => 5000, 'worker_version' => 'v1.0.1']),
        ]])->assertSessionHasNoErrors();
        $this->assertSame(7373, json_decode(DB::table('infrastructure_runs')->sole()->profile_payload, true, flags: JSON_THROW_ON_ERROR)['worker']['site_memory_mb']);
        $this->assertSame($release, json_decode(DB::table('infrastructure_runs')->sole()->release_snapshot, true, flags: JSON_THROW_ON_ERROR));

        $other = $this->pool('dedicated');
        $this->post(route('infrastructure.runs.store', $other), [
            'profile_id' => $profile->id, 'operation' => 'preflight', 'private_address' => '10.42.0.21/24',
        ])->assertSessionHasErrors('profile_id');
        $this->assertDatabaseCount('infrastructure_runs', 1);
    }

    /**
     * Manage connector targets for customised private repositories and check App access without dispatching.
     *
     * @return void
     */
    public function test_operator_can_manage_and_check_private_connector_repositories(): void
    {
        $this->enableHosting();
        $file = $this->githubAppKey(['installation_id' => '456']);
        $url = route('settings.integrations.github.connectors.store');
        $connector = ['name' => 'Custom Katapult', 'repository' => 'acme/private-connector',
            'workflow' => 'provision-worker.yml', 'ref' => 'main', 'environment' => 'aeris', 'installation_id' => '789'];
        $this->get(route('settings.integrations.github'))->assertOk()->assertSee('Add a connector')
            ->assertSee('Using the legacy AERIS_GITHUB_* environment settings')->assertSee(route('infrastructure.locations.index'));
        $this->post($url, $connector)->assertSessionHasErrors('location_id');
        $connector['location_id'] = $this->location()->id;
        foreach ([['repository' => 'https://github.com/acme/x'], ['workflow' => '../x.yml'], ['installation_id' => 'abc'], ['ref' => 'bad ref'], ['location_id' => 999]] as $invalid) {
            $this->post($url, array_replace($connector, $invalid))->assertSessionHasErrors();
        }
        $this->post($url, $connector)->assertSessionHasNoErrors();
        $this->post($url, $connector)->assertSessionHasErrors('name');
        $id = DB::table('provisioning_connectors')->sole()->id;

        Http::fake([
            'https://api.github.com/app/installations/789/access_tokens' => Http::sequence()
                ->push(['token' => 'scoped-read'], 201)->push(['token' => 'scoped-read'], 201)
                ->push(['token' => 'scoped-read'], 201)->push(['token' => 'scoped-read'], 201)->pushStatus(422),
            'https://api.github.com/repos/acme/private-connector' => Http::response(['full_name' => 'acme/private-connector', 'private' => true]),
            'https://api.github.com/repos/acme/private-connector/actions/workflows/provision-worker.yml' => Http::sequence()
                ->push(['state' => 'active'])->pushStatus(404)->push(['state' => 'active'])->push(['state' => 'active']),
            'https://api.github.com/repos/acme/private-connector/environments/aeris' => Http::sequence()
                ->push(['name' => 'aeris', 'protection_rules' => [['type' => 'branch_policy']]])->pushStatus(404)
                ->push(['name' => 'aeris', 'protection_rules' => [['type' => 'required_reviewers']]]),
        ]);
        $check = route('settings.integrations.github.connectors.check', $id);
        $this->post($check)->assertSessionHas('status_type', 'success');
        $this->assertDatabaseHas('provisioning_connectors', ['id' => $id, 'check_status' => 'ready', 'check_visibility' => 'private']);
        Http::assertSent(fn ($request) => $request->url() === 'https://api.github.com/app/installations/789/access_tokens'
            && $request['repositories'] === ['private-connector'] && $request['permissions'] === ['actions' => 'read']);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/dispatches'));
        $this->post($check)->assertSessionHas('status_type', 'warning');
        $this->assertDatabaseHas('provisioning_connectors', ['id' => $id, 'check_status' => 'workflow']);
        $this->post($check)->assertSessionHas('status_type', 'warning');
        $this->assertDatabaseHas('provisioning_connectors', ['id' => $id, 'check_status' => 'environment']);
        $this->post($check)->assertSessionHas('status_type', 'warning');
        $this->assertDatabaseHas('provisioning_connectors', ['id' => $id, 'check_status' => 'environment_reviewers']);
        $this->post($check)->assertSessionHas('status_type', 'warning');
        $this->assertDatabaseHas('provisioning_connectors', ['id' => $id, 'check_status' => 'installation', 'check_visibility' => null]);
        $this->get(route('settings.integrations.github'))->assertOk()->assertSee('App not installed')->assertDontSee('scoped-read');

        $this->put(route('settings.integrations.github.connectors.update', $id), array_replace($connector, ['ref' => 'v2']))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('provisioning_connectors', ['id' => $id, 'ref' => 'v2', 'check_status' => null]);

        $size = DB::table('provider_sizes')->insertGetId([
            'provider' => 'Katapult', 'name' => 'Rock', 'package_id' => 'rock-8', 'memory_gb' => 8, 'cpu_cores' => 4,
            'storage_gb' => 100, 'usage' => 'shared',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->put(route('infrastructure.profiles.update'), ['catalog_ready' => 1, 'version' => 0, 'profiles' => [[
            'name' => 'Shared workers', 'provider_size_id' => $size, 'system_disk_gb' => 80, 'api_port' => 8443,
            'site_cpu_millis' => 3600, 'site_memory_mb' => 7373, 'site_disk_mb' => 60000, 'provisioning_connector_id' => $id,
        ]]])->assertSessionHasNoErrors();
        $this->assertSame($id, DB::table('provisioning_profiles')->sole()->provisioning_connector_id);
        $this->get(route('settings.integrations.github'))->assertSee('Used by 1 provisioning profiles.');
        $this->delete(route('settings.integrations.github.connectors.destroy', $id))->assertSessionHasErrors('connector');
        $this->assertDatabaseHas('provisioning_connectors', ['id' => $id]);
        fclose($file);
    }

    /**
     * Dispatch and refresh through a profile's connector and its own App installation.
     *
     * @return void
     */
    public function test_profile_connector_dispatches_to_its_repository_and_installation(): void
    {
        $this->enableHosting();
        $file = $this->githubAppKey(['installation_id' => '456']);
        $connector = DB::table('provisioning_connectors')->insertGetId([
            'name' => 'Custom', 'repository' => 'acme/private-connector', 'workflow' => 'custom.yml',
            'ref' => 'release', 'environment' => 'aeris', 'installation_id' => '789', 'location_id' => $this->location()->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $size = DB::table('provider_sizes')->insertGetId([
            'provider' => 'Katapult', 'name' => 'Rock', 'package_id' => 'rock-8', 'memory_gb' => 8, 'cpu_cores' => 4,
            'storage_gb' => 100, 'usage' => 'shared',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $profile = DB::table('provisioning_profiles')->insertGetId([
            'name' => 'Shared workers', 'provider_size_id' => $size, 'system_disk_gb' => 80, 'api_port' => 8443,
            'site_cpu_millis' => 3600, 'site_memory_mb' => 7373, 'site_disk_mb' => 60000,
            'provisioning_connector_id' => $connector, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $pool = WorkerPool::create($this->policyInput() + ['provider_size_id' => $size, 'location_id' => $this->location()->id]);
        Http::fake([
            'https://api.github.com/app/installations/789/access_tokens' => Http::response(['token' => 'custom-installation'], 201),
            'https://api.github.com/repos/acme/private-connector/actions/workflows/custom.yml/dispatches' => Http::response(['workflow_run_id' => 55]),
            'https://api.github.com/repos/acme/private-connector/actions/runs/55' => Http::response(['id' => 55, 'status' => 'in_progress', 'head_sha' => str_repeat('d', 40)]),
        ]);
        $this->get(route('infrastructure.runs.index', $pool))->assertOk()->assertSee('Shared workers — Custom (acme/private-connector, aeris)');
        $this->post(route('infrastructure.runs.store', $pool), [
            'profile_id' => $profile, 'operation' => 'preflight', 'private_address' => '10.42.0.20/24',
        ])->assertSessionHasNoErrors();
        $run = DB::table('infrastructure_runs')->sole();
        $this->assertSame(['acme/private-connector', 'custom.yml', 'release', 'aeris', '789', $connector, 55],
            [$run->repository, $run->workflow, $run->ref, $run->environment, $run->installation_id, $run->provisioning_connector_id, $run->run_id]);
        $this->assertSame(str_repeat('d', 40), $run->commit_sha);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/dispatches') && $request['ref'] === 'release'
            && $request['inputs']['environment'] === 'aeris' && $request->hasHeader('Authorization', 'Bearer custom-installation'));

        DB::table('provisioning_connectors')->where('id', $connector)->update(['repository' => 'acme/other', 'installation_id' => '999']);
        $this->post(route('infrastructure.runs.refresh', [$pool, $run->id]))->assertSessionHasNoErrors();
        $this->assertSame('in_progress', DB::table('infrastructure_runs')->sole()->status);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/installations/456/')
            || str_contains($request->url(), '/installations/999/') || str_contains($request->url(), 'acme/other'));
        fclose($file);
    }

    /**
     * Save the GitHub App under Settings → Integrations; it overrides environment settings and never echoes the key.
     *
     * @return void
     */
    public function test_github_integration_saves_app_credentials(): void
    {
        $this->enableHosting();
        $file = $this->githubAppKey(['installation_id' => '111']);
        $this->get(route('settings.integrations'))->assertOk()->assertSee('GitHub (Infrastructure Provisioning)')
            ->assertSee('GitHub App for provisioning connector workflows')
            ->assertSee(route('settings.integrations.github'));
        $this->get(route('settings.integrations.github'))->assertOk()
            ->assertSee('GitHub (Infrastructure Provisioning)')
            ->assertSee('Using the legacy AERIS_GITHUB_* environment settings');

        openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]), $pem);
        openssl_pkey_export(openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]), $ecPem);
        $url = route('settings.integrations.github.update');
        $settings = ['app_id' => '321', 'installation_id' => '654'];
        $this->put($url, $settings)->assertSessionHasErrors('private_key');
        $this->put($url, $settings + ['private_key' => $ecPem])->assertSessionHasErrors('private_key');
        $this->put($url, ['app_id' => 'abc', 'installation_id' => '654', 'private_key' => $pem])->assertSessionHasErrors('app_id');
        $this->assertDatabaseMissing('integrations', ['provider' => 'github']);
        $connector = DB::table('provisioning_connectors')->insertGetId([
            'name' => 'Custom', 'repository' => 'acme/private-connector', 'workflow' => 'custom.yml',
            'ref' => 'release', 'environment' => 'aeris', 'location_id' => $this->location()->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->put($url, $settings + ['private_key' => $pem])->assertSessionHasNoErrors();
        $this->put($url, ['app_id' => '322', 'installation_id' => '654'])->assertSessionHasNoErrors();
        $record = Integration::where('provider', 'github')->sole();
        $this->assertSame(trim($pem), trim($record->credentials['private_key']));
        $this->assertSame(['app_id' => '322', 'installation_id' => '654'], $record->settings);
        $this->assertStringNotContainsString('PRIVATE KEY', (string) DB::table('integrations')->where('provider', 'github')->value('credentials'));
        $this->get(route('settings.integrations.github'))->assertOk()->assertSee('Using the App saved here.')
            ->assertSee('A private key is saved.')->assertDontSee(substr(trim($pem), 40, 40));
        $this->get(route('settings.integrations'))->assertOk()->assertSee('Connected');

        Http::fake([
            'https://api.github.com/app' => Http::response(['id' => 322, 'slug' => 'aeris-provisioning']),
            'https://api.github.com/app/installations/654' => Http::response(['account' => ['login' => 'acme']]),
            'https://api.github.com/app/installations/654/access_tokens' => Http::response(['token' => 'saved-app'], 201),
            'https://api.github.com/repos/acme/private-connector/actions/workflows/custom.yml/dispatches' => Http::response(['workflow_run_id' => 77]),
        ]);
        $this->post(route('settings.integrations.github.check'))->assertSessionHas('status_type', 'success')
            ->assertSessionHas('status', 'GitHub confirmed the App (aeris-provisioning) and its installation on acme.');
        $this->assertSame('ready', $record->fresh()->settings['check_status']);

        [$pool, $profile] = $this->profiledPool();
        $this->delete(route('settings.integrations.github.connectors.destroy', $connector))->assertSessionHasErrors('connector');
        $this->get(route('infrastructure.runs.index', $pool))->assertOk()->assertSee('Custom (acme/private-connector, aeris)');
        $this->post(route('infrastructure.runs.store', $pool), [
            'profile_id' => $profile, 'operation' => 'preflight', 'private_address' => '10.42.0.20/24',
        ])->assertSessionHasNoErrors();
        $run = DB::table('infrastructure_runs')->sole();
        $this->assertSame(['acme/private-connector', 'custom.yml', '654'], [$run->repository, $run->workflow, $run->installation_id]);
        Http::assertSent(fn ($request) => $request->url() === 'https://api.github.com/app/installations/654/access_tokens'
            && str_contains($request->header('Authorization')[0] ?? '', '.'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/installations/111/') || str_contains($request->url(), 'example/infra'));

        $this->delete(route('settings.integrations.github.destroy'))->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('integrations', ['provider' => 'github']);
        $this->get(route('settings.integrations.github'))->assertOk()->assertSee('Using the legacy AERIS_GITHUB_* environment settings');
        fclose($file);
    }

    /**
     * Configure the infrastructure GitHub App with a temporary RSA signing key.
     *
     * @param  array<string, string>  $config  Extra infrastructure settings.
     * @return resource Open temporary key file; close it after the test.
     */
    private function githubAppKey(array $config)
    {
        $file = tmpfile();
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);
        fwrite($file, $pem);
        fflush($file);
        config(['aeris.github_infrastructure' => $config + ['app_id' => '123', 'key_path' => stream_get_meta_data($file)['uri']]]);

        return $file;
    }

    /**
     * Require the policy snapshot migration before dispatching a portal profile.
     *
     * @return void
     */
    public function test_profile_preparation_requires_the_installation_policy_migration(): void
    {
        $this->enableHosting();
        $pool = $this->pool();
        Schema::table('infrastructure_runs', fn ($table) => $table->dropColumn('installation_policy'));
        $actions = $this->mock(InfrastructureActions::class);
        $actions->shouldNotReceive('target');
        $actions->shouldNotReceive('dispatch');

        $this->post(route('infrastructure.runs.store', $pool), [
            'profile_id' => 1, 'operation' => 'preflight', 'private_address' => '10.42.0.20/24',
        ])->assertServiceUnavailable()->assertSeeText('Run the portal database migrations');
        $this->assertDatabaseCount('infrastructure_runs', 0);
    }

    /**
     * Save policy thresholds and idle memberships, but reject impossible inventory targets.
     *
     * @return void
     */
    public function test_operator_can_manage_pool_policies_and_idle_worker_memberships(): void
    {
        $this->enableHosting();
        $worker = $this->worker();
        $size = $this->machineSize();
        $data = $this->policyInput() + ['workers' => [$worker->id], 'provider_size_id' => $size, 'location_id' => $this->location()->id];
        $this->post(route('infrastructure.pools.store'), $data)->assertRedirect()->assertSessionHasNoErrors();
        $pool = WorkerPool::firstOrFail();
        $this->assertSame('shared', $pool->mode);
        $this->assertSame($pool->id, $worker->fresh()->worker_pool_id);
        $this->get(route('infrastructure.pools.edit', $pool))->assertOk()->assertSee('Worker membership');
        $this->get(route('infrastructure.pools.index'))->assertOk()->assertSee('Test pool')->assertSee('Below target');
        $this->assertNull($worker->fresh()->pool_runtime_ready);
        $update = array_diff_key($data, ['workers' => true, 'provider_size_id' => true, 'location_id' => true]);
        $this->put(route('infrastructure.pools.update', $pool), $update)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull($worker->fresh()->worker_pool_id);
        $this->put(route('infrastructure.pools.update', $pool), $update + ['location_id' => $this->location('New York')->id])
            ->assertSessionHasErrors('location_id');
        $this->post(route('infrastructure.pools.store'), array_replace($data, ['name' => 'Invalid', 'minimum_spare_workers' => 2, 'maximum_workers' => 1]))
            ->assertSessionHasErrors('maximum_workers');
        $this->post(route('infrastructure.pools.store'), array_replace($data, ['name' => 'Duplicate', 'workers' => []]))
            ->assertSessionHasErrors('location_id');
        $this->post(route('infrastructure.pools.store'), array_replace($data, ['name' => 'New York', 'workers' => [],
            'location_id' => $this->location('New York')->id]))->assertSessionHasNoErrors();
        $this->assertDatabaseCount('worker_pools', 2);
    }

    /**
     * Bind only a matching provider size and keep its machine definition stable.
     *
     * @return void
     */
    public function test_provider_size_pool_binding_preserves_its_definition(): void
    {
        $this->enableHosting();
        $size = ['provider' => 'Katapult', 'name' => 'Rock 8', 'memory_gb' => 8, 'cpu_cores' => 4,
            'storage_gb' => 125, 'usage' => 'dedicated'];
        $id = DB::table('provider_sizes')->insertGetId($size);
        $input = $this->policyInput() + ['provider_size_id' => $id];
        $this->location();
        $this->get(route('infrastructure.pools.create'))->assertOk()
            ->assertSeeInOrder(['id="pool-provider-size"', 'Katapult — Rock 8', 'id="pool-location"', 'London'], false)
            ->assertSee('A pool holds the workers for one machine size in one location.');
        $this->post(route('infrastructure.pools.store'), $input)->assertSessionHasErrors('location_id');
        $input['location_id'] = $this->location()->id;
        $this->post(route('infrastructure.pools.store'), array_replace($input, ['spare_cpu_millis' => 100]))
            ->assertSessionHasErrors('spare_cpu_millis');
        $this->post(route('infrastructure.pools.store'), $input)->assertSessionHasNoErrors();
        $pool = WorkerPool::firstOrFail();
        $this->assertSame($id, $pool->provider_size_id);
        $this->assertSame('dedicated', $pool->mode);
        $page = $this->get(route('infrastructure.pools.edit', $pool))->assertOk()->assertSee('Katapult')->assertSee('Rock 8');
        $document = new \DOMDocument;
        $document->loadHTML($page->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($document);
        $this->assertSame(3, $xpath->query('//input[@type="number" and starts-with(@name, "spare_") and @disabled]')->length);
        $this->assertSame(3, $xpath->query('//input[@type="hidden" and starts-with(@name, "spare_") and @value="0" and not(@disabled)]')->length);
        unset($input['location_id']);
        $this->put(route('infrastructure.pools.update', $pool), $input)->assertSessionHasErrors('provider_size_id');
        $this->put(route('infrastructure.provider-sizes.update'), [
            'catalog_ready' => 1, 'version' => 0,
        ])->assertSessionHasErrors('sizes');
        $size['max_development_environments'] = 2;
        $this->put(route('infrastructure.provider-sizes.update'), [
            'catalog_ready' => 1, 'version' => 0, 'sizes' => [['id' => $id] + $size],
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('provider_sizes', ['id' => $id, 'max_development_environments' => 2]);
        $size['memory_gb'] = 16;
        $this->put(route('infrastructure.provider-sizes.update'), [
            'catalog_ready' => 1, 'version' => 1, 'sizes' => [['id' => $id] + $size],
        ])->assertSessionHasErrors('sizes');
    }

    /**
     * Refuse sized-pool placement until fresh worker observations prove the machine size's capacity settings.
     *
     * @return void
     */
    public function test_sized_pool_requires_a_fresh_matching_worker_environment_limit(): void
    {
        $this->enableHosting();
        $id = DB::table('provider_sizes')->insertGetId(['provider' => 'Katapult', 'name' => 'Rock 8',
            'memory_gb' => 8, 'cpu_cores' => 4, 'storage_gb' => 125, 'usage' => 'shared']);
        $pool = WorkerPool::create($this->policyInput() + ['provider_size_id' => $id, 'location_id' => $this->location()->id]);
        $worker = $this->worker($pool);
        $worker->update(['resource_status' => array_diff_key($worker->resource_status, array_flip(['environment_limit_supported',
            'max_environments', 'environment_slots_used', 'environments_registered']))]);
        $worker = $worker->fresh();
        $pools = app(WorkerPools::class);
        $this->assertFalse($pools->ready($worker));
        $status = $worker->resource_status + ['environment_limit_supported' => true,
            'max_environments' => 0, 'environment_slots_used' => 2, 'environments_registered' => 1];
        $worker->update(['resource_status' => $status]);
        $this->assertTrue($pools->ready($worker->fresh()));
        foreach ([
            ['environment_limit_supported' => false],
            ['max_environments' => 3],
            ['environment_slots_used' => 0],
            ['hosting_size_policy' => ['development' => ['basic' => ['max_environments' => 1, 'resources' => []]]]],
        ] as $invalid) {
            $worker->update(['resource_status' => array_replace($status, $invalid)]);
            $this->assertFalse($pools->ready($worker->fresh()));
        }
        DB::table('provider_sizes')->where('id', $id)->update(['max_development_environments' => 1]);
        $worker->update(['resource_status' => $status]);
        $this->assertFalse($pools->ready($worker->fresh()));
        $typed = $status + ['environment_type_limits_supported' => true,
            'environment_type_limits' => ['development' => 1, 'staging' => 0, 'production' => 0],
            'environment_type_slots_used' => ['development' => 1, 'staging' => 0, 'production' => 1]];
        $worker->update(['resource_status' => $typed]);
        $this->assertTrue($pools->ready($worker->fresh()));
        $typed['environment_type_limits']['development'] = 2;
        $worker->update(['resource_status' => $typed]);
        $this->assertFalse($pools->ready($worker->fresh()));
        DB::table('provider_sizes')->where('id', $id)->update(['max_development_environments' => 0]);
        $worker->update(['resource_status' => $status, 'checked_at' => now()->subMinutes(6)]);
        $organization = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $this->expectException(ValidationException::class);
        $this->environment($organization, 'new-site', $worker->fresh());
    }

    /**
     * Reject malformed slot observations while retaining compatibility with older workers.
     *
     * @return void
     */
    public function test_worker_resource_status_validates_optional_environment_slot_fields(): void
    {
        $worker = $this->worker();
        $capacity = $this->workerCapacity();
        $response = fn (array $resources): array => ['service' => 'aeris-worker', 'api_version' => '1', 'resources' => $resources];
        $reported = $capacity;
        Http::fake(function () use ($response, &$reported) {
            return Http::response($response($reported));
        });
        $this->assertSame($capacity, AerisWorker::forConnection($worker)->resourceStatus());
        foreach ([
            ['environment_limit_supported' => true],
            ['environment_limit_supported' => true, 'max_environments' => '3', 'environment_slots_used' => 0],
            ['environment_limit_supported' => true, 'max_environments' => 3, 'environment_slots_used' => -1],
            ['environment_limit_supported' => true, 'max_environments' => 3, 'environment_slots_used' => 0, 'environments_registered' => 1],
        ] as $invalid) {
            $reported = $capacity + $invalid;
            $this->assertNull(AerisWorker::forConnection($worker)->identity()['resources']);
        }
        $valid = $capacity + ['environment_limit_supported' => true, 'max_environments' => 3,
            'environment_slots_used' => 2, 'environments_registered' => 1];
        $reported = $valid;
        $this->assertSame($valid, AerisWorker::forConnection($worker)->resourceStatus());
        $typed = $valid + ['environment_type_limits_supported' => true,
            'environment_type_limits' => ['development' => 1, 'staging' => 0, 'production' => 0],
            'environment_type_slots_used' => ['development' => 1, 'staging' => 0, 'production' => 1]];
        $reported = $typed;
        $this->assertSame($typed, AerisWorker::forConnection($worker)->resourceStatus());
        $reported['environment_type_slots_used']['production'] = 0;
        $this->assertNull(AerisWorker::forConnection($worker)->identity()['resources']);
        $allocation = EnvironmentSizes::options()['development'][0]['allocation'];
        $reported = $valid + ['hosting_size_policy_supported' => true,
            'hosting_size_policy' => ['development' => ['basic' => ['max_environments' => 2, 'resources' => $allocation]]],
            'hosting_size_slots_used' => ['development' => ['basic' => 2]]];
        $this->assertSame($reported, AerisWorker::forConnection($worker)->resourceStatus());
        $reported['hosting_size_slots_used']['development']['basic'] = 1;
        $this->assertNull(AerisWorker::forConnection($worker)->identity()['resources']);
        $reported['hosting_size_slots_used']['development']['basic'] = 2;
        $reported['hosting_size_policy']['development']['basic']['max_environments'] = '2';
        $this->assertNull(AerisWorker::forConnection($worker)->identity()['resources']);
    }

    /**
     * Do not reinterpret a busy worker's existing sites as pool inventory.
     *
     * @return void
     */
    public function test_busy_workers_cannot_join_or_leave_a_pool(): void
    {
        $this->enableHosting();
        $worker = $this->worker();
        $organization = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $this->environment($organization, 'existing', $worker);
        $this->post(route('infrastructure.pools.store'), $this->policyInput() + ['workers' => [$worker->id],
            'provider_size_id' => $this->machineSize(), 'location_id' => $this->location()->id])->assertSessionHasErrors('workers');
        $this->assertDatabaseCount('worker_pools', 0);
        $this->assertNull($worker->fresh()->worker_pool_id);
        $pool = $this->pool();
        $idle = $this->worker($pool, 'idle');
        $this->environment($organization, 'pooled', $idle);
        $this->put(route('infrastructure.pools.update', $pool), $this->policyInput())->assertSessionHasErrors('workers');
        $this->assertSame($pool->id, $idle->fresh()->worker_pool_id);
    }

    /**
     * Do not reinterpret an existing pool's isolation mode through model updates.
     *
     * @return void
     */
    public function test_isolation_mode_is_immutable_outside_the_operator_form(): void
    {
        $pool = $this->pool('dedicated');
        $this->expectException(ValidationException::class);
        $pool->update(['mode' => 'shared']);
    }

    /**
     * Require leaving a pool explicitly before joining another policy.
     *
     * @return void
     */
    public function test_idle_workers_cannot_be_taken_from_another_pool(): void
    {
        $this->enableHosting();
        $original = $this->pool();
        $worker = $this->worker($original);
        $target = $this->pool('dedicated');
        $data = array_replace($this->policyInput(), ['name' => $target->name, 'workers' => [$worker->id]]);
        unset($data['mode']);
        $this->put(route('infrastructure.pools.update', $target), $data)->assertSessionHasErrors('workers');
        $this->assertSame($original->id, $worker->fresh()->worker_pool_id);
    }

    /**
     * Refuse new placements when an individual pool is paused.
     *
     * @return void
     */
    public function test_disabled_pools_cannot_accept_new_sites(): void
    {
        $this->enableHosting();
        $pool = $this->pool();
        $worker = $this->worker($pool);
        $pool->update(['enabled' => false]);
        $organization = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $this->expectException(ValidationException::class);
        $this->environment($organization, 'new-site', $worker);
    }

    /**
     * Retain ownership of recovery destinations before environment placement changes.
     *
     * @return void
     */
    public function test_pending_recovery_claims_protect_a_dedicated_destination(): void
    {
        $this->enableHosting();
        $worker = $this->worker($this->pool('dedicated'));
        $organization = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $site = $organization->sites()->create(['application' => 'meros', 'slug' => 'recovering', 'title' => 'Recovering']);
        SiteRecovery::create(['site_id' => $site->id, 'kind' => 'migration', 'state' => 'queued',
            'destination_worker_id' => $worker->id, 'environments' => [], 'routing' => []]);
        $this->expectException(ValidationException::class);
        $this->environment($organization, 'second', $worker);
    }

    /**
     * Keep unresolved recovery ownership out of dedicated spare capacity and new placements.
     *
     * @return void
     */
    public function test_recovery_without_a_retained_site_still_protects_dedicated_inventory(): void
    {
        $this->enableHosting();
        $pool = $this->pool('dedicated');
        $worker = $this->worker($pool);
        SiteRecovery::create(['kind' => 'migration', 'state' => 'failed',
            'destination_worker_id' => $worker->id, 'environments' => [], 'routing' => []]);
        $this->assertSame(0, app(WorkerPools::class)->report($pool)['spare']);
        $organization = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $this->expectException(ValidationException::class);
        $this->environment($organization, 'first', $worker);
    }

    /**
     * Permit mixed organizations only in shared pools.
     *
     * @return void
     */
    public function test_shared_workers_can_host_sites_from_different_organizations(): void
    {
        $this->enableHosting();
        $worker = $this->worker($this->pool());
        foreach (['alpha', 'beta'] as $slug) {
            $organization = Organization::create(['name' => ucfirst($slug), 'slug' => $slug]);
            $this->environment($organization, $slug, $worker);
        }
        $this->assertDatabaseCount('site_environments', 2);
    }

    /**
     * Permit a site's other environments but refuse another site on its dedicated worker.
     *
     * @return void
     */
    public function test_site_dedicated_workers_enforce_site_exclusivity(): void
    {
        $this->enableHosting();
        $worker = $this->worker($this->pool('dedicated'));
        $organization = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $first = $this->environment($organization, 'first', $worker);
        $first->site->environments()->create(['name' => 'staging', 'worker_site_slug' => 'first-stage',
            'worker_connection_id' => $worker->id, 'status' => 'provisioning']);
        $this->assertDatabaseCount('site_environments', 2);
        $this->expectException(ValidationException::class);
        $this->environment($organization, 'second', $worker);
    }

    /**
     * Reserve exclusivity before a remote hold is confirmed, retaining uncertain releases.
     *
     * @return void
     */
    public function test_unfinished_purchase_claims_protect_dedicated_workers(): void
    {
        $this->enableHosting();
        $pool = $this->pool('dedicated');
        $worker = $this->worker($pool);
        $organization = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $request = PortalSiteRequest::create(['application' => 'meros', 'organization_id' => $organization->id, 'slug' => 'first',
            'title' => 'First', 'status' => 'checkout', 'plan_snapshot' => []]);
        $purchase = PortalPurchase::create(['organization_id' => $organization->id, 'portal_site_request_id' => $request->id,
            'reference' => str_repeat('a', 32), 'hold_id' => str_repeat('b', 32), 'worker_connection_id' => $worker->id,
            'reserved_slug' => 'first', 'state' => 'holding', 'hold_environments' => []]);
        $report = app(WorkerPools::class)->report($pool);
        $this->assertSame(0, $report['spare']);
        DB::transaction(fn () => app(WorkerPools::class)->assertPlacement(
            WorkerConnection::lockForUpdate()->findOrFail($worker->id), $organization->id, 'first', $purchase->hold_id));
        $purchase->update(['reserved_slug' => null, 'hold_release_pending' => true]);
        $this->expectException(ValidationException::class);
        DB::transaction(fn () => app(WorkerPools::class)->assertPlacement(
            WorkerConnection::lockForUpdate()->findOrFail($worker->id), $organization->id, 'second'));
    }

    /**
     * Keep established isolation after Web Hosting stops being offered to customers.
     *
     * @return void
     */
    public function test_disabling_hosting_preserves_existing_sites_and_isolation(): void
    {
        $this->enableHosting();
        $worker = $this->worker($this->pool('dedicated'));
        $organization = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $first = $this->environment($organization, 'first', $worker);
        PortalSetting::current()->update(['web_hosting_enabled' => false]);
        $this->assertFalse(app(WorkerPools::class)->enabled());
        $first->site->environments()->create(['name' => 'staging', 'worker_site_slug' => 'first-stage',
            'worker_connection_id' => $worker->id, 'status' => 'provisioning']);
        $this->assertDatabaseCount('site_environments', 2);
        $this->expectException(ValidationException::class);
        $this->environment($organization, 'second', $worker);
    }

    /**
     * Place plan terms in the pool serving the plan's size and location, retaining the snapshot independently of edits.
     *
     * @return void
     */
    public function test_hosting_plan_pool_terms_are_snapshotted_and_unavailable_when_disabled(): void
    {
        $this->enableHosting();
        $pool = $this->pool('dedicated');
        $plan = PortalPlan::create(['applications' => ['meros'], 'name' => 'Dedicated', 'currency' => 'USD', 'monthly_price' => 1200,
            'environments' => ['production' => 'basic'], 'provider_size_id' => $pool->provider_size_id, 'location_ids' => [$pool->location_id]]);
        $terms = $plan->snapshot();
        $this->assertSame(['id' => $pool->id, 'name' => $pool->name, 'mode' => $pool->mode], $terms['worker_pool']);
        $this->assertSame(['id' => $pool->location_id, 'name' => 'London'], $terms['location']);
        $this->assertSame([$pool->location_id], WebHosting::validate(Request::create('/', 'POST', [
            'environments' => ['production' => 'basic'], 'provider_size_id' => $pool->provider_size_id, 'location_ids' => [$pool->location_id],
            'applications' => ['meros'],
        ]))['location_ids']);
        $pool->update(['name' => 'Renamed', 'enabled' => false]);
        $this->assertSame('Test dedicated', $terms['worker_pool']['name']);
        $this->assertFalse($plan->fresh()->choice(EnvironmentSizes::current())['available']);
        $this->expectException(ValidationException::class);
        $plan->snapshot();
    }

    /**
     * Respect the recorded pool when creating or moving an existing site's environments.
     *
     * @return void
     */
    public function test_plan_linked_sites_cannot_move_outside_the_recorded_pool(): void
    {
        $this->enableHosting();
        $pool = $this->pool();
        $worker = $this->worker($pool);
        $other = $this->worker(null, 'other');
        $organization = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $environment = $this->environment($organization, 'first', $worker);
        PortalSiteRequest::create(['application' => 'meros', 'organization_id' => $organization->id, 'site_id' => $environment->site_id,
            'slug' => 'first', 'title' => 'First', 'status' => 'ready',
            'plan_snapshot' => ['worker_pool' => ['id' => $pool->id, 'mode' => $pool->mode]]]);
        $this->expectException(ValidationException::class);
        $environment->update(['worker_connection_id' => $other->id]);
    }

    /**
     * Measure exact target boundaries without counting stale workers or unsupported disk.
     *
     * @return void
     */
    public function test_policy_reports_use_recent_verified_capacity_and_exact_thresholds(): void
    {
        $this->enableHosting();
        $pool = $this->pool();
        $worker = $this->worker($pool);
        $pool->update(['maximum_workers' => 1, 'spare_cpu_millis' => 100000,
            'spare_memory_mb' => 100000, 'spare_disk_mb' => 100000]);
        $report = app(WorkerPools::class)->report($pool);
        $this->assertSame(1, $report['spare']);
        $this->assertFalse($report['below_target']);
        $this->assertTrue($report['at_limit']);
        $pool->update(['spare_cpu_millis' => 100001]);
        $this->assertTrue(app(WorkerPools::class)->report($pool)['below_target']);
        $worker->update(['resource_status' => array_replace($worker->resource_status, ['disk_quota_supported' => false])]);
        $this->assertSame(0, app(WorkerPools::class)->report($pool)['disk_mb']);
        $worker->update(['checked_at' => now()->subMinutes(6)]);
        $report = app(WorkerPools::class)->report($pool);
        $this->assertSame(0, $report['ready']);
        $this->assertSame(0, $report['cpu_millis']);
        $worker->update(['checked_at' => now(), 'pool_runtime_ready' => false]);
        $this->assertFalse(app(WorkerPools::class)->ready($worker->fresh()));
    }

    /**
     * Count purchased environments that are not created yet as used pool headroom.
     *
     * @return void
     */
    public function test_policy_reports_deduct_purchased_environments_not_yet_created(): void
    {
        $this->enableHosting();
        $pool = $this->pool();
        $worker = $this->worker($pool);
        $remaining = $worker->resource_status['remaining']['cpu_millis'];
        $pool->update(['minimum_spare_workers' => 0, 'spare_cpu_millis' => $remaining, 'spare_memory_mb' => 0, 'spare_disk_mb' => 0]);
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $environment = $this->environment($organization, 'first', $worker);
        $this->assertFalse(app(WorkerPools::class)->report($pool)['below_target']);
        $staging = EnvironmentSizes::options()['staging'][0];
        PortalSiteRequest::create(['application' => 'meros', 'organization_id' => $organization->id, 'site_id' => $environment->site_id,
            'slug' => 'first', 'title' => 'First', 'status' => 'ready', 'plan_snapshot' => ['environments' => [
                'staging' => ['id' => $staging['id'], 'name' => $staging['name'], 'allocation' => $staging['allocation']],
            ]]]);

        $this->assertTrue(app(WorkerPools::class)->report($pool)['below_target']);
        Http::fake(['https://worker.example.test/v1/worker' => Http::response(['service' => 'aeris-worker',
            'api_version' => '1', 'resources' => $worker->resource_status])]);
        $this->assertTrue(app(WorkerPools::class)->report($pool, app(WorkerPools::class)->liveStatuses($pool))['below_target']);
    }

    /**
     * Periodically recheck only enabled pools that provision servers automatically.
     *
     * @return void
     */
    public function test_scheduled_replenishment_checks_automatic_pools(): void
    {
        $this->enableHosting();
        config(['aeris.worker_bundle_queue_connection' => 'database']);
        [$automatic, $profile] = $this->profiledPool();
        $automatic->update(['automatic_profile_id' => $profile]);
        $this->pool('dedicated');
        Bus::fake();

        ReplenishWorkerPool::checkAll();

        Bus::assertDispatchedTimes(ReplenishWorkerPool::class, 1);
        Bus::assertDispatched(ReplenishWorkerPool::class, fn (ReplenishWorkerPool $job): bool => $job->poolId === $automatic->id);
    }

    /**
     * Offer Web Hosting to customers, which makes pools, profiles and locations available.
     *
     * @return void
     */
    private function enableHosting(): void
    {
        $settings = PortalSetting::current();
        $settings->id = 1;
        $settings->customer_portals_enabled = true;
        $settings->web_hosting_enabled = true;
        $settings->saveOrFail();
        FeatureConfiguration::updateOrCreate(['feature' => 'service:web-hosting', 'scope_key' => 'operator'],
            ['settings' => ['application_meros' => true]]);
    }

    /**
     * Find or create a named location.
     *
     * @param  string  $name  Location name.
     * @return Location
     */
    private function location(string $name = 'London'): Location
    {
        return Location::firstOrCreate(['name' => $name]);
    }

    /**
     * Create a provider machine size.
     *
     * @param  string  $usage  Shared or dedicated usage.
     * @param  string|null  $name  Size name; defaults to one derived from the usage.
     * @return int Provider size ID.
     */
    private function machineSize(string $usage = 'shared', ?string $name = null): int
    {
        return DB::table('provider_sizes')->insertGetId([
            'provider' => 'Katapult', 'name' => $name ?? 'Rock '.$usage, 'package_id' => 'rock-8', 'memory_gb' => 8, 'cpu_cores' => 4,
            'storage_gb' => 100, 'usage' => $usage, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * Create a GitHub provisioning connector for a location.
     *
     * @param  Location  $location  Location the connector provisions into.
     * @param  string  $name  Connector name.
     * @return int Connector ID.
     */
    private function connector(Location $location, string $name = 'Infra'): int
    {
        return DB::table('provisioning_connectors')->insertGetId(['name' => $name, 'location_id' => $location->id,
            'repository' => 'example/infra', 'workflow' => 'provision-worker.yml', 'ref' => 'main', 'environment' => 'test',
            'created_at' => now(), 'updated_at' => now()]);
    }

    /**
     * Create a pool with its own machine size in London.
     *
     * @param  string  $mode  Hosting isolation, also used as the machine size usage.
     * @return WorkerPool
     */
    private function pool(string $mode = 'shared'): WorkerPool
    {
        return WorkerPool::create(array_replace($this->policyInput(), ['name' => 'Test '.$mode, 'mode' => $mode,
            'provider_size_id' => $this->machineSize($mode, 'Size for test '.$mode), 'location_id' => $this->location()->id]));
    }

    /**
     * Create a provisioning run with an independently recorded connector outcome.
     *
     * @param  WorkerPool  $pool  Owning pool.
     * @param  string  $status  GitHub workflow status.
     * @return string Run UUID.
     */
    private function recordRun(WorkerPool $pool, string $status = 'success'): string
    {
        $id = (string) Str::uuid();
        DB::table('infrastructure_runs')->insert(['id' => $id, 'worker_pool_id' => $pool->id,
            'repository' => 'example/infra', 'workflow' => 'provision.yml', 'ref' => '1.x',
            'environment' => 'test', 'profile' => 'test', 'private_address' => '10.0.0.2/24',
            'operation' => 'provision', 'preflight' => true, 'run_id' => 987, 'status' => $status,
            'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    /**
     * Create a London pool for its own machine size, with one matching profile using a London connector.
     *
     * @param  string  $mode  Hosting isolation, also used as the machine size usage.
     * @return array{0: WorkerPool, 1: int} The pool and the profile ID.
     */
    private function profiledPool(string $mode = 'shared'): array
    {
        $size = $this->machineSize($mode);
        $location = $this->location();
        $connector = DB::table('provisioning_connectors')->where('location_id', $location->id)->value('id') ?? $this->connector($location);
        $profile = DB::table('provisioning_profiles')->insertGetId([
            'name' => 'Profile '.$mode, 'provider_size_id' => $size, 'provisioning_connector_id' => $connector,
            'system_disk_gb' => 80, 'api_port' => 8443, 'site_cpu_millis' => 3600, 'site_memory_mb' => 7373, 'site_disk_mb' => 60000,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $pool = WorkerPool::create(array_replace($this->policyInput(), ['name' => 'Test '.$mode, 'mode' => $mode,
            'provider_size_id' => $size, 'location_id' => $location->id]));

        return [$pool, $profile];
    }

    /**
     * Provide common policy form input.
     *
     * @return array<string, int|string>
     */
    private function policyInput(): array
    {
        return ['name' => 'Test pool', 'mode' => 'shared', 'enabled' => 1, 'minimum_spare_workers' => 1,
            'maximum_workers' => 10, 'spare_cpu_millis' => 0, 'spare_memory_mb' => 0, 'spare_disk_mb' => 0];
    }

    /**
     * Create a worker with fresh observed capacity and a verified runtime.
     *
     * @param  WorkerPool|null  $pool  Optional membership.
     * @param  string  $name  Distinct worker name.
     * @return WorkerConnection
     */
    private function worker(?WorkerPool $pool = null, string $name = 'worker'): WorkerConnection
    {
        $worker = WorkerConnection::create(['name' => $name, 'url' => 'https://'.$name.'.example.test', 'token' => str_repeat('a', 32)]);
        $worker->forceFill(['worker_pool_id' => $pool?->id])->saveOrFail();
        $worker->fill(['connection_status' => 'online', 'checked_at' => now(),
            'pool_runtime_ready' => true, 'pool_runtime_checked_at' => now(),
            'resource_status' => array_replace($this->poolWorkerCapacity(), ['resource_holds_supported' => true,
                'disk_quota_supported' => true, 'disk_budget_mb' => 100000, 'disk_remaining_mb' => 100000])])->saveOrFail();

        return $worker;
    }

    /**
     * Reserve a site environment through the shared model-level placement guard.
     *
     * @param  Organization  $organization  Site owner.
     * @param  string  $slug  Logical site name.
     * @param  WorkerConnection  $worker  Destination worker.
     * @return SiteEnvironment
     */
    private function environment(Organization $organization, string $slug, WorkerConnection $worker): SiteEnvironment
    {
        $site = $organization->sites()->create(['application' => 'meros', 'slug' => $slug, 'title' => ucfirst($slug)]);

        return $site->environments()->create(['name' => 'production', 'worker_site_slug' => $slug,
            'worker_connection_id' => $worker->id, 'status' => 'ready', 'worker_claim_confirmed' => true]);
    }
}
