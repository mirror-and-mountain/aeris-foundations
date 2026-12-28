<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Api\Models\ApiToken;
use MM\Aeris\Backups\Models\SiteBackup;
use MM\Aeris\Backups\Services\SiteBackups;
use MM\Aeris\Demos\Jobs\RunDemoProvision;
use MM\Aeris\Demos\Models\DemoCredential;
use MM\Aeris\Demos\Models\DemoRequest;
use MM\Aeris\Demos\Services\DemoFeature;
use MM\Aeris\Demos\Services\DemoRequests;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareRouting;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Services\ResourceAllocations;
use MM\Aeris\Sites\Services\ResourcePlans;
use MM\Aeris\Workers\Models\WorkerConnection;
use Mockery;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class DemoRequestsTest extends TestCase
{
    use RefreshDatabase;
    use UsesPortalAuthentication;

    /**
     * Prepare a ready standalone development source and compatible worker.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Queue::fake();
        config(['queue.default' => 'database', 'queue.connections.database.retry_after' => 1100,
            'services.aeris_worker.local_portal_enabled' => true]);
        $worker = WorkerConnection::create(['name' => 'Demo worker', 'url' => 'http://127.0.0.1:8081', 'token' => str_repeat('a', 32)]);
        $allocation = ResourceAllocations::defaults('development');
        $site = Organization::create(['slug' => 'demo-org', 'name' => 'Demo organization'])->sites()->create(['application' => 'meros', 'slug' => 'source', 'title' => 'Source', 'resource_plan' => ResourcePlans::fromAllocation($allocation, 'development')]);
        $site->environments()->create(['name' => 'development', 'worker_site_slug' => 'source', 'worker_connection_id' => $worker->id,
            'status' => 'ready', 'worker_claim_confirmed' => true, 'port' => 8082, 'url' => 'https://source.example.test',
            'resource_allocation' => $allocation]);
        PortalSetting::current()->fill(['demo_site_enabled' => true, 'demo_source_site_id' => $site->id])->saveOrFail();
        $feature = Mockery::mock(DemoFeature::class);
        $feature->shouldReceive('assertCloudflareReady')->zeroOrMoreTimes();
        $this->app->instance(DemoFeature::class, $feature);
        $routing = Mockery::mock(CloudflareRouting::class);
        $routing->shouldReceive('siteUrl')->zeroOrMoreTimes()->andReturnUsing(
            fn (string $slug) => 'https://'.$slug.'.example.test',
        );
        $this->app->instance(CloudflareRouting::class, $routing);
        Http::fake(['127.0.0.1:8081/v1/worker' => Http::response([
            'service' => 'aeris-worker', 'api_version' => '1', 'demo_restore_supported' => true,
            'resources' => $this->workerCapacity(),
        ])]);
    }

    /**
     * Atomically reserve a source backup, destination and encrypted credentials.
     *
     * @return void
     */
    public function test_request_is_durable_and_idempotent_for_its_token(): void
    {
        $token = ApiToken::issue('Demo', ['demos:write'])['token'];
        $service = app(DemoRequests::class);
        $demo = $service->reserve($token, 'client-request-123');
        $this->assertSame($demo->id, $service->reserve($token, 'client-request-123')->id);
        $this->assertDatabaseCount('demo_requests', 1);
        $this->assertSame('backup', $demo->phase);
        $this->assertSame('queued', SiteBackup::findOrFail($demo->backup_id)->state);
        $this->assertSame('backup', Site::where('slug', 'source')->firstOrFail()->rootEnvironment->worker_action_pending);
        $destination = Site::findOrFail($demo->site_id)->rootEnvironment;
        $this->assertSame('demo:'.$demo->id, $destination->worker_action_pending);
        $this->assertSame($demo->url, $destination->pending_url);
        $credential = DemoCredential::findOrFail($demo->id);
        $this->assertStringNotContainsString('demo_admin', $credential->ciphertext);
        $this->assertNull($credential->available_at);
        $this->assertArrayNotHasKey('idempotency_hash', $demo->toArray());
    }

    /**
     * Reject missing, full, or inconsistent size identities before reserving a demo.
     *
     * @return void
     */
    public function test_request_rejects_unavailable_or_inconsistent_hosting_sizes(): void
    {
        $source = Site::where('slug', 'source')->firstOrFail()->rootEnvironment;
        $allocation = $source->resource_allocation;
        $used = 1;
        $sourceSize = 'basic';
        Http::swap(new Factory);
        Http::fake(function ($request) use ($allocation, &$used, &$sourceSize) {
            if (str_ends_with($request->url(), '/v1/worker')) {
                return Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'demo_restore_supported' => true,
                    'resources' => $this->workerCapacity() + ['hosting_size_policy_supported' => true,
                        'hosting_size_policy' => ['development' => ['basic' => ['max_environments' => 2, 'resources' => $allocation]]],
                        'hosting_size_slots_used' => ['development' => ['basic' => $used]]]]);
            }

            return Http::response(['application' => 'meros', 'slug' => 'source', 'title' => 'Source', 'port' => 8082, 'url' => 'https://source.example.test',
                'status' => 'ready', 'environment' => 'development', 'size_id' => $sourceSize, 'resources' => $allocation]);
        });
        $token = ApiToken::issue('Demo', ['demos:write'])['token'];
        foreach (['missing', 'full', 'mismatch'] as $case) {
            $source->update(['size_snapshot' => $case === 'missing' ? null : ['id' => 'basic', 'name' => 'Basic', 'allocation' => $allocation]]);
            $used = $case === 'full' ? 2 : 1;
            $sourceSize = $case === 'mismatch' ? 'other' : 'basic';
            try {
                app(DemoRequests::class)->reserve($token, $case);
                $this->fail("Invalid demo size must not be reserved: {$case}.");
            } catch (ValidationException $exception) {
                $this->assertNotEmpty($exception->errors());
            }
        }
        $this->assertDatabaseCount('site_backups', 0);
        $this->assertDatabaseCount('demo_requests', 0);
    }

    /**
     * The destination needs room for worker services as well as demo resources.
     *
     * @return void
     */
    public function test_request_rejects_capacity_without_room_for_environment_overhead(): void
    {
        $allocation = Site::where('slug', 'source')->firstOrFail()->rootEnvironment->resource_allocation;
        $total = ResourcePlans::total(['development' => $allocation]);
        $status = $this->workerCapacity() + ['new_environment_overhead' => ['cpu_millis' => 100, 'memory_mb' => 64]];
        $status['remaining'] = ['cpu_millis' => $total['cpu_millis'] + 100, 'memory_mb' => $total['memory_mb'] + 63];
        Http::swap(new Factory);
        Http::fake(['127.0.0.1:8081/v1/worker' => Http::response([
            'service' => 'aeris-worker', 'api_version' => '1', 'demo_restore_supported' => true, 'resources' => $status,
        ])]);
        $token = ApiToken::issue('Demo', ['demos:write'])['token'];
        try {
            app(DemoRequests::class)->reserve($token, 'overhead');
            $this->fail('A demo without sufficient service overhead must not be reserved.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('resources', $exception->errors());
        }
        $this->assertDatabaseCount('site_backups', 0);
        $this->assertDatabaseCount('demo_requests', 0);
    }

    /**
     * Browser tests reserve the same token-owned operation and jobs as API clients.
     *
     * @return void
     */
    public function test_browser_can_request_an_idempotent_expiring_clone_without_a_token_secret(): void
    {
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $issued = ApiToken::issue('Demo testing', ['demos:write']);
        $this->get('/settings/demo')->assertOk()->assertSee('persistent development site')
            ->assertSee('Provision test clone')->assertSee('Demo testing')->assertDontSee($issued['secret']);
        $input = ['api_token_id' => $issued['token']->id, 'idempotency_key' => (string) Str::uuid()];
        $this->post('/settings/demo/tests', $input)->assertRedirect('/settings/demo')->assertSessionHasNoErrors();
        $demo = DemoRequest::firstOrFail();
        $this->assertSame($issued['token']->id, $demo->api_token_id);
        $this->assertSame(PortalSetting::current()->demo_lifetime_seconds, $demo->lifetime_seconds);
        $this->assertSame('demo:'.$demo->id, Site::findOrFail($demo->site_id)->rootEnvironment->worker_action_pending);
        Queue::assertPushed(RunDemoProvision::class, fn ($job) => $job->demoId === $demo->id);
        $this->post('/settings/demo/tests', $input)->assertRedirect('/settings/demo')->assertSessionHasNoErrors();
        $this->assertDatabaseCount('demo_requests', 1);
        $this->assertDatabaseCount('site_backups', 1);
        $this->get('/settings/demo')->assertOk()->assertSee($demo->slug)->assertSee('Queued')
            ->assertDontSee('Reveal credentials once')->assertDontSee($issued['secret']);
        $this->post("/settings/demo/tests/{$demo->id}/credentials")->assertStatus(409);
    }

    /**
     * Restrict browser clone controls to enabled, password-confirmed super administrators.
     *
     * @return void
     */
    public function test_browser_clone_requests_keep_feature_role_and_token_permission_guards(): void
    {
        $user = $this->signInManager();
        $token = ApiToken::issue('Read only', ['demos:read'])['token'];
        $input = ['api_token_id' => $token->id, 'idempotency_key' => (string) Str::uuid()];
        $this->post('/settings/demo/tests', $input)->assertRedirect('/confirm-password');
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->post('/settings/demo/tests', $input)->assertForbidden();
        foreach ([PortalRole::OrganizationManager, PortalRole::ViewOnly] as $role) {
            $user->update(['role' => $role]);
            $this->get('/settings/demo')->assertForbidden();
            $this->post('/settings/demo/tests', $input)->assertForbidden();
        }
        $user->update(['role' => PortalRole::SuperAdmin]);
        PortalSetting::current()->update(['demo_site_enabled' => false]);
        $this->post('/settings/demo/tests', $input)->assertNotFound();
        $this->assertDatabaseCount('demo_requests', 0);
        $this->assertDatabaseCount('site_backups', 0);
    }

    /**
     * Invalid keys cannot reserve a backup or destination.
     *
     * @return void
     */
    public function test_invalid_idempotency_key_has_no_side_effects(): void
    {
        $token = ApiToken::issue('Demo', ['demos:write'])['token'];
        try {
            app(DemoRequests::class)->reserve($token, 'bad key');
            $this->fail('Invalid retry identities must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('idempotency_key', $exception->errors());
        }
        $this->assertDatabaseCount('site_backups', 0);
        $this->assertDatabaseCount('demo_requests', 0);
    }

    /**
     * Backup cleanup must not remove bytes while a demo request references them.
     *
     * @return void
     */
    public function test_demo_backup_cannot_be_deleted_while_referenced(): void
    {
        $token = ApiToken::issue('Demo', ['demos:write'])['token'];
        $demo = app(DemoRequests::class)->reserve($token, 'client-request-123');
        $backup = SiteBackup::findOrFail($demo->backup_id);
        $backup->update(['state' => 'ready']);
        $path = 'site-backups/'.$backup->id.'.tar.gz';
        Storage::disk('local')->put($path, 'backup');
        try {
            app(SiteBackups::class)->delete($backup);
            $this->fail('A referenced demo backup must not be deleted.');
        } catch (\RuntimeException $exception) {
            $this->assertNotEmpty($exception->getMessage());
        }
        Storage::disk('local')->assertExists($path);
        $this->assertDatabaseHas('site_backups', ['id' => $backup->id]);
    }
}
