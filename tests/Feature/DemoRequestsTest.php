<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Api\Models\ApiToken;
use MM\Aeris\Backups\Models\SiteBackup;
use MM\Aeris\Backups\Services\SiteBackups;
use MM\Aeris\Demos\Models\DemoCredential;
use MM\Aeris\Demos\Services\DemoFeature;
use MM\Aeris\Demos\Services\DemoRequests;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareRouting;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Services\ResourceAllocations;
use MM\Aeris\Sites\Services\ResourcePlans;
use MM\Aeris\Workers\Models\WorkerConnection;
use Mockery;
use Tests\TestCase;

class DemoRequestsTest extends TestCase
{
    use RefreshDatabase;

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
        config(['queue.default' => 'database', 'queue.connections.database.retry_after' => 1100]);
        $worker = WorkerConnection::create(['name' => 'Demo worker', 'url' => 'http://127.0.0.1:8081', 'token' => str_repeat('a', 32)]);
        $allocation = ResourceAllocations::defaults('development');
        $site = Site::create(['slug' => 'source', 'title' => 'Source', 'resource_plan' => ResourcePlans::fromAllocation($allocation, 'development')]);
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
