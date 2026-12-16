<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use MM\Aeris\CustomerPortal\Models\PortalPlan;
use MM\Aeris\CustomerPortal\Models\PortalPurchase;
use MM\Aeris\CustomerPortal\Models\PortalSiteRequest;
use MM\Aeris\CustomerPortal\ServiceTypes\WordPressHosting;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareWorkerCompatibility;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Sites\Models\SiteRecovery;
use MM\Aeris\Sites\Services\EnvironmentSizes;
use MM\Aeris\Users\Models\User;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Models\WorkerPool;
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
     * Keep the existing manual-worker interface until the operator opts in.
     *
     * @return void
     */
    public function test_policies_are_off_by_default_and_require_hosting_and_a_super_admin(): void
    {
        $this->get(route('workers.index'))->assertOk()->assertDontSee('Worker pools');
        $this->get(route('infrastructure.settings'))->assertOk()->assertSee('Infrastructure policies');
        $this->get(route('infrastructure.pools.index'))->assertNotFound();
        $this->put(route('infrastructure.settings.update'), ['worker_pools_enabled' => 1])->assertRedirect();
        $this->get(route('workers.index'))->assertOk()->assertSee('Worker pools');
        $this->get(route('infrastructure.pools.index'))->assertOk()->assertSee('No worker pools yet.');
        $this->get(route('infrastructure.pools.create'))->assertOk()->assertSee('Dedicated to an organization');
        $operator = auth('web')->user();
        $this->actingAs(User::create(['name' => 'Organization manager', 'role' => PortalRole::OrganizationManager,
            'email' => 'organization-manager@example.test', 'password' => 'example-password']), 'web');
        $this->get(route('infrastructure.settings'))->assertForbidden();
        $this->put(route('infrastructure.settings.update'), ['worker_pools_enabled' => 0])->assertForbidden();
        $this->actingAs($operator, 'web');
        PortalSetting::current()->update(['wordpress_hosting_enabled' => false]);
        $this->get(route('infrastructure.settings'))->assertNotFound();
        $this->get(route('infrastructure.pools.index'))->assertNotFound();
    }

    /**
     * Dispatch the reviewed workflow with a scoped installation token and track its run.
     *
     * @return void
     */
    public function test_operator_can_dispatch_and_refresh_preparation_without_registering_workers(): void
    {
        $pool = $this->pool('dedicated-organization');
        $this->get(route('infrastructure.runs.index', $pool))->assertNotFound();
        $this->enablePolicies();
        $this->get(route('infrastructure.runs.index', $pool))->assertOk()->assertSee('Configure the infrastructure GitHub App');
        $file = tmpfile();
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);
        fwrite($file, $pem);
        fflush($file);
        config(['aeris.github_infrastructure' => ['app_id' => '123', 'installation_id' => '456',
            'key_path' => stream_get_meta_data($file)['uri'], 'repository' => 'example/infra',
            'ref' => 'main', 'environment' => 'test', 'workflow' => 'provision-worker.yml']]);
        $this->get(route('infrastructure.runs.index', $pool))->assertOk()->assertSee('krystal-ubuntu-organization');
        Http::fake([
            'https://api.github.com/app/installations/456/access_tokens' => Http::response(['token' => 'test-installation'], 201),
            'https://api.github.com/repos/example/infra/actions/workflows/provision-worker.yml/dispatches' => Http::sequence()
                ->push(['workflow_run_id' => 987])->pushStatus(504),
            'https://api.github.com/repos/example/infra/actions/runs/987' => Http::response(['id' => 987, 'conclusion' => 'success']),
        ]);
        $url = route('infrastructure.runs.store', $pool);
        $data = ['profile' => 'krystal-ubuntu-organization', 'preflight' => 1, 'private_address' => '10.42.0.20/24'];
        $this->post($url, $data)->assertRedirect()->assertSessionHasNoErrors();
        $run = DB::table('infrastructure_runs')->sole();
        $this->assertSame(987, $run->run_id);
        Http::assertSent(fn ($request) => $request->url() === 'https://api.github.com/app/installations/456/access_tokens'
            && $request['repositories'] === ['infra'] && $request['permissions'] === ['actions' => 'write']);
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer test-installation')
            && $request['inputs'] === ['environment' => 'test', 'pool_id' => (string) $pool->id,
                'request_id' => $run->id, 'profile' => $data['profile'], 'pool_mode' => $pool->mode,
                'private_address' => '10.42.0.20/24', 'preflight' => 'true']);
        $this->post(route('infrastructure.runs.refresh', [$pool, $run->id]))->assertSessionHasNoErrors();
        $this->get(route('infrastructure.runs.index', $pool))->assertOk()->assertSee('success')
            ->assertSee('https://github.com/example/infra/actions/runs/987')->assertDontSee('test-installation');
        $this->post($url, $data)->assertSessionHasErrors('github');
        $this->assertDatabaseHas('infrastructure_runs', ['status' => 'unconfirmed', 'run_id' => null]);
        Http::assertSentCount(6);
        $this->assertSame(0, $pool->workers()->count());
        fclose($file);
    }

    /**
     * Block invalid guest addresses and disabled pools before contacting GitHub.
     *
     * @return void
     */
    public function test_preparation_requires_an_enabled_pool_and_private_host(): void
    {
        $this->enablePolicies();
        $pool = $this->pool();
        $url = route('infrastructure.runs.store', $pool);
        foreach (['10.0.0.0/24', '10.0.0.255/24', '8.8.8.8/24', '192.168.0.1/8'] as $ip) {
            $this->post($url, ['profile' => 'test', 'preflight' => 0, 'private_address' => $ip])
                ->assertSessionHasErrors('private_address');
        }
        $pool->update(['enabled' => false]);
        $this->post($url)->assertNotFound();
        Http::assertNothingSent();
    }

    /**
     * Save policy thresholds and idle memberships, but reject impossible inventory targets.
     *
     * @return void
     */
    public function test_operator_can_manage_pool_policies_and_idle_worker_memberships(): void
    {
        $this->enablePolicies();
        $worker = $this->worker();
        $data = $this->policyInput() + ['workers' => [$worker->id]];
        $this->post(route('infrastructure.pools.store'), $data)->assertRedirect()->assertSessionHasNoErrors();
        $pool = WorkerPool::firstOrFail();
        $this->assertSame($pool->id, $worker->fresh()->worker_pool_id);
        $this->get(route('infrastructure.pools.edit', $pool))->assertOk()->assertSee('Worker membership');
        $this->get(route('infrastructure.pools.index'))->assertOk()->assertSee('Test pool')->assertSee('Below target');
        $this->assertNull($worker->fresh()->pool_runtime_ready);
        $this->put(route('infrastructure.pools.update', $pool), array_diff_key($data, ['mode' => true, 'workers' => true]))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull($worker->fresh()->worker_pool_id);
        $this->put(route('infrastructure.pools.update', $pool), $data)->assertSessionHasErrors('mode');
        $this->post(route('infrastructure.pools.store'), array_replace($data, ['name' => 'Invalid', 'minimum_spare_workers' => 2, 'maximum_workers' => 1]))
            ->assertSessionHasErrors('maximum_workers');
        $this->assertDatabaseCount('worker_pools', 1);
    }

    /**
     * Do not reinterpret a busy worker's existing sites as pool inventory.
     *
     * @return void
     */
    public function test_busy_workers_cannot_join_or_leave_a_pool(): void
    {
        $this->enablePolicies();
        $worker = $this->worker();
        $organization = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $this->environment($organization, 'existing', $worker);
        $this->post(route('infrastructure.pools.store'), $this->policyInput() + ['workers' => [$worker->id]])
            ->assertSessionHasErrors('workers');
        $this->assertDatabaseCount('worker_pools', 0);
        $this->assertNull($worker->fresh()->worker_pool_id);
        $pool = $this->pool();
        $idle = $this->worker($pool, 'idle');
        $this->environment($organization, 'pooled', $idle);
        $this->put(route('infrastructure.pools.update', $pool), array_diff_key($this->policyInput(), ['mode' => true]))
            ->assertSessionHasErrors('workers');
        $this->assertSame($pool->id, $idle->fresh()->worker_pool_id);
    }

    /**
     * Do not reinterpret an existing pool's isolation mode through model updates.
     *
     * @return void
     */
    public function test_isolation_mode_is_immutable_outside_the_operator_form(): void
    {
        $pool = $this->pool('dedicated-site');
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
        $this->enablePolicies();
        $original = $this->pool();
        $worker = $this->worker($original);
        $target = $this->pool('dedicated-site');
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
        $this->enablePolicies();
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
        $this->enablePolicies();
        $worker = $this->worker($this->pool('dedicated-site'));
        $organization = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $site = $organization->sites()->create(['slug' => 'recovering', 'title' => 'Recovering']);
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
        $this->enablePolicies();
        $pool = $this->pool('dedicated-site');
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
        $this->enablePolicies();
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
        $this->enablePolicies();
        $worker = $this->worker($this->pool('dedicated-site'));
        $organization = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $first = $this->environment($organization, 'first', $worker);
        $first->site->environments()->create(['name' => 'staging', 'worker_site_slug' => 'first-stage',
            'worker_connection_id' => $worker->id, 'status' => 'provisioning']);
        $this->assertDatabaseCount('site_environments', 2);
        $this->expectException(ValidationException::class);
        $this->environment($organization, 'second', $worker);
    }

    /**
     * Allow an organization's additional sites while rejecting another organization.
     *
     * @return void
     */
    public function test_organization_dedicated_workers_enforce_organization_exclusivity(): void
    {
        $this->enablePolicies();
        $worker = $this->worker($this->pool('dedicated-organization'));
        $organization = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $this->environment($organization, 'first', $worker);
        $this->environment($organization, 'second', $worker);
        $this->assertDatabaseCount('site_environments', 2);
        $other = Organization::create(['name' => 'Beta', 'slug' => 'beta']);
        $this->expectException(ValidationException::class);
        $this->environment($other, 'third', $worker);
    }

    /**
     * Reserve exclusivity before a remote hold is confirmed, retaining uncertain releases.
     *
     * @return void
     */
    public function test_unfinished_purchase_claims_protect_dedicated_workers(): void
    {
        $this->enablePolicies();
        $pool = $this->pool('dedicated-site');
        $worker = $this->worker($pool);
        $organization = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $request = PortalSiteRequest::create(['organization_id' => $organization->id, 'slug' => 'first',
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
     * Keep established isolation after disabling policy management.
     *
     * @return void
     */
    public function test_disabling_policies_preserves_existing_sites_and_isolation(): void
    {
        $this->enablePolicies();
        $worker = $this->worker($this->pool('dedicated-site'));
        $organization = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $first = $this->environment($organization, 'first', $worker);
        $this->put(route('infrastructure.settings.update'), ['worker_pools_enabled' => 0])->assertRedirect();
        $first->site->environments()->create(['name' => 'staging', 'worker_site_slug' => 'first-stage',
            'worker_connection_id' => $worker->id, 'status' => 'provisioning']);
        $this->assertDatabaseCount('site_environments', 2);
        $this->expectException(ValidationException::class);
        $this->environment($organization, 'second', $worker);
    }

    /**
     * Bind new plan terms to an enabled pool and retain their snapshot independently of edits.
     *
     * @return void
     */
    public function test_hosting_plan_pool_terms_are_snapshotted_and_unavailable_when_disabled(): void
    {
        $this->enablePolicies();
        $pool = $this->pool('dedicated-organization');
        $plan = PortalPlan::create(['name' => 'Dedicated', 'currency' => 'USD', 'monthly_price' => 1200,
            'environments' => ['production' => 'basic'], 'worker_pool_id' => $pool->id]);
        $terms = $plan->snapshot();
        $this->assertSame(['id' => $pool->id, 'name' => $pool->name, 'mode' => $pool->mode], $terms['worker_pool']);
        $this->assertSame($pool->id, WordPressHosting::validate(Request::create('/', 'POST', [
            'environments' => ['production' => 'basic'], 'worker_pool_id' => $pool->id,
        ]))['worker_pool_id']);
        $pool->update(['name' => 'Renamed', 'enabled' => false]);
        $this->assertSame('Test dedicated-organization', $terms['worker_pool']['name']);
        $this->assertFalse($plan->fresh()->choice(EnvironmentSizes::current())['available']);
        $this->expectException(ValidationException::class);
        $plan->snapshot();
    }

    /**
     * Permit price and size edits to paused plans without silently dropping their pool.
     *
     * @return void
     */
    public function test_plan_edits_can_retain_a_disabled_pool_but_cannot_newly_select_it(): void
    {
        $this->enablePolicies();
        $pool = $this->pool();
        $pool->update(['enabled' => false]);
        $plan = PortalPlan::create(['name' => 'Paused', 'currency' => 'USD',
            'environments' => ['production' => 'basic'], 'worker_pool_id' => $pool->id]);
        $request = Request::create('/', 'PUT', ['environments' => ['production' => 'basic'], 'worker_pool_id' => $pool->id]);
        $route = new Route('PUT', '/customer-plans/{plan}', fn () => null);
        $route->bind(Request::create('/customer-plans/'.$plan->id, 'PUT'));
        $request->setRouteResolver(fn () => $route);
        $this->assertSame($pool->id, WordPressHosting::validate($request)['worker_pool_id']);
        $request->setRouteResolver(fn () => null);
        $this->expectException(ValidationException::class);
        WordPressHosting::validate($request);
    }

    /**
     * Respect the recorded pool when creating or moving an existing site's environments.
     *
     * @return void
     */
    public function test_plan_linked_sites_cannot_move_outside_the_recorded_pool(): void
    {
        $this->enablePolicies();
        $pool = $this->pool();
        $worker = $this->worker($pool);
        $other = $this->worker(null, 'other');
        $organization = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $environment = $this->environment($organization, 'first', $worker);
        PortalSiteRequest::create(['organization_id' => $organization->id, 'site_id' => $environment->site_id,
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
        $this->enablePolicies();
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
     * Opt into policy management for behavior tests.
     *
     * @return void
     */
    private function enablePolicies(): void
    {
        $settings = PortalSetting::current();
        $settings->id = 1;
        $settings->worker_pools_enabled = true;
        $settings->saveOrFail();
    }

    /**
     * Create a policy with minimal valid targets.
     *
     * @param  string  $mode  Hosting isolation.
     * @return WorkerPool
     */
    private function pool(string $mode = 'shared'): WorkerPool
    {
        return WorkerPool::create(array_replace($this->policyInput(), ['name' => 'Test '.$mode, 'mode' => $mode]));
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
            'resource_status' => array_replace($this->workerCapacity(), ['resource_holds_supported' => true,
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
        $site = $organization->sites()->create(['slug' => $slug, 'title' => ucfirst($slug)]);

        return $site->environments()->create(['name' => 'production', 'worker_site_slug' => $slug,
            'worker_connection_id' => $worker->id, 'status' => 'ready', 'worker_claim_confirmed' => true]);
    }
}
