<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\Jobs\DatabaseJob;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareDeployment;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareWorkerSetup;
use MM\Aeris\Integrations\Models\Integration;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Sites\Jobs\CheckEnvironmentStatus;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Sites\Services\EnvironmentStatusMonitor;
use MM\Aeris\Workers\Jobs\CheckWorkerStatus;
use MM\Aeris\Workers\Jobs\PrepareProvisionedWorker;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Services\WorkerPools;
use MM\Aeris\Workers\Services\WorkerStatusMonitor;
use MM\Aeris\Workers\Services\WorkerUpdates;
use Mockery;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class WorkerMonitoringTest extends TestCase
{
    use RefreshDatabase;
    use UsesPortalAuthentication;

    protected function setUp(): void
    {
        parent::setUp();
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->freezeTime();
        config([
            'services.aeris_worker.local_portal_enabled' => true,
            'aeris.worker_status_enabled' => true,
            'aeris.worker_status_queue_connection' => 'database',
            'aeris.worker_status_queue' => null,
            'aeris.worker_status_batch_size' => 2,
            'aeris.worker_status_max_pending' => 2,
            'queue.default' => 'database',
            'queue.connections.database' => [
                'driver' => 'database', 'connection' => 'testing', 'table' => 'jobs',
                'queue' => 'default', 'retry_after' => 1200, 'after_commit' => false,
            ],
        ]);
        Schema::create('jobs', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
        Http::preventStrayRequests();
    }

    private function worker(string $name = 'East'): WorkerConnection
    {
        return WorkerConnection::create(['name' => $name, 'url' => 'https://worker.example.test:8443', 'token' => str_repeat('secret', 8)]);
    }

    private function processCheck(): void
    {
        $job = Queue::connection('database')->pop('default');
        $this->assertInstanceOf(DatabaseJob::class, $job);
        $this->app->make('queue.worker')->process('database', $job, new WorkerOptions(maxTries: 1, timeout: 180));
        $this->assertTrue($job->isDeleted());
    }

    private function environment(WorkerConnection $worker): SiteEnvironment
    {
        $organization = Organization::create(['name' => 'Example organization', 'slug' => 'example-org']);
        $organization->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        $site = $organization->sites()->create(['application' => 'meros', 'title' => 'Example', 'slug' => 'example']);

        return $site->environments()->create(['name' => 'development', 'worker_site_slug' => 'example',
            'worker_connection_id' => $worker->id, 'worker_claim_confirmed' => true,
            'port' => 18082, 'url' => 'http://localhost:18082', 'status' => 'provisioning']);
    }

    public function test_scheduled_environment_checks_update_provisioning_without_user_action(): void
    {
        $worker = $this->worker();
        $environment = $this->environment($worker);
        $environment->site->environments()->create(['name' => 'staging', 'worker_site_slug' => 'example-stage',
            'worker_connection_id' => $worker->id, 'worker_claim_confirmed' => true,
            'port' => 18083, 'url' => 'http://localhost:18083', 'status' => 'ready', 'worker_action_pending' => 'stop']);
        Http::fake(['worker.example.test:8443/v1/sites/example' => Http::response([
            'application' => 'meros', 'slug' => 'example', 'title' => 'Example', 'port' => 18082,
            'url' => 'http://localhost:18082', 'status' => 'ready', 'error' => null,
            'runtime_version' => 'v1.0.0-beta.3', 'mariadb_series' => '10.11',
            'runtime_reference' => 'ghcr.io/mirror-and-mountain/aeris-worker-release@sha256:'.str_repeat('a', 64),
        ])]);
        $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains($event->command ?? '', 'aeris:environments-monitor'));
        $this->assertNotNull($event);
        $this->assertSame('* * * * *', $event->expression);
        $this->assertSame(15, $event->repeatSeconds);
        $this->assertTrue($event->withoutOverlapping);
        $this->artisan('aeris:environments-monitor')->expectsOutput('Queued 1 environment status checks.')->assertSuccessful();
        $this->assertStringNotContainsString($worker->token, DB::table('jobs')->sole()->payload);
        $this->processCheck();
        $this->assertSame('ready', $environment->fresh()->status);
        $this->assertSame('v1.0.0-beta.3', $environment->fresh()->runtime_version);
        $this->assertNotNull($environment->fresh()->status_checked_at);
        $this->assertNull($environment->fresh()->status_check_lease);
        $this->get("/organizations/{$environment->site->organization_id}/sites/{$environment->site_id}")->assertOk()
            ->assertSee('status-ready')->assertSee('Refresh environment status')
            ->assertSee('Runtime version')->assertSee('v1.0.0-beta.3')
            ->assertSee('data-environment-list', false)->assertSee('setInterval(() => this.check(), 10000)', false);
        Http::assertSentCount(1);
    }

    public function test_provisioning_is_rechecked_promptly_then_returns_to_normal_monitoring(): void
    {
        $environment = $this->environment($this->worker());
        $status = 'provisioning';
        Http::fake(function () use (&$status) {
            return Http::response(['application' => 'meros', 'slug' => 'example', 'title' => 'Example', 'port' => 18082,
                'url' => 'http://localhost:18082', 'status' => $status, 'error' => null]);
        });
        $monitor = app(EnvironmentStatusMonitor::class);
        $this->assertSame(1, $monitor->dispatchDue());
        $this->processCheck();
        $this->assertSame(now()->addSeconds(15)->format('Y-m-d H:i:s'), $environment->fresh()->status_check_due_at->format('Y-m-d H:i:s'));
        $this->travel(14)->seconds();
        $this->assertSame(0, $monitor->dispatchDue());
        $this->travel(1)->seconds();
        $status = 'ready';
        $this->assertSame(1, $monitor->dispatchDue());
        $this->processCheck();
        $this->assertSame('ready', $environment->fresh()->status);
        $this->assertSame(now()->addSeconds(60)->format('Y-m-d H:i:s'), $environment->fresh()->status_check_due_at->format('Y-m-d H:i:s'));
    }

    public function test_environment_check_failure_preserves_last_status_and_recovery_clears_the_error(): void
    {
        $environment = $this->environment($this->worker());
        $environment->update(['status' => 'ready', 'runtime_version' => 'v1.0.0-beta.3']);
        $offline = true;
        Http::fake(function () use (&$offline) {
            if ($offline) {
                throw new ConnectionException('private credentials');
            }

            return Http::response(['application' => 'meros', 'slug' => 'example', 'title' => 'Example', 'port' => 18082,
                'url' => 'http://localhost:18082', 'status' => 'ready', 'error' => null]);
        });
        app(EnvironmentStatusMonitor::class)->dispatchDue();
        $this->processCheck();
        $this->assertSame('ready', $environment->fresh()->status);
        $this->assertSame('v1.0.0-beta.3', $environment->fresh()->runtime_version);
        $this->assertStringContainsString('Could not check', $environment->fresh()->status_check_error);
        $this->get("/organizations/{$environment->site->organization_id}/sites/{$environment->site_id}")->assertSee('The status shown is the last recorded state')
            ->assertDontSee('private credentials')->assertSee('class="status status-unknown"', false)->assertDontSee('class="status status-ready"', false);
        $this->assertSame('unknown', $environment->fresh()->statusLabel());
        $this->assertNull($environment->fresh()->browserUrl());
        $offline = false;
        $this->travel(61)->seconds();
        app(EnvironmentStatusMonitor::class)->dispatchDue();
        $this->processCheck();
        $this->assertNull($environment->fresh()->status_check_error);
        $this->assertNull($environment->fresh()->runtime_version);
    }

    public function test_stale_running_status_is_not_shown_as_confirmed_and_recovers_to_observed_stopped(): void
    {
        $environment = $this->environment($this->worker());
        $environment->update(['status' => 'ready', 'status_checked_at' => now()]);
        $this->assertSame('running', $environment->fresh()->statusLabel());
        $this->travel(301)->seconds();
        $page = $this->get("/organizations/{$environment->site->organization_id}/sites/{$environment->site_id}")->assertOk();
        $page->assertSee('class="status status-unknown"', false)->assertDontSee('class="status status-ready"', false);
        $this->assertNull($environment->fresh()->browserUrl());
        Http::fake(['worker.example.test:8443/v1/sites/example' => Http::response([
            'application' => 'meros', 'slug' => 'example', 'title' => 'Example', 'port' => 18082,
            'url' => 'http://localhost:18082', 'status' => 'stopped', 'error' => null,
        ])]);
        app(EnvironmentStatusMonitor::class)->dispatchDue();
        $this->processCheck();
        $this->assertSame('stopped', $environment->fresh()->status);
        $this->get("/organizations/{$environment->site->organization_id}/sites/{$environment->site_id}")->assertOk()
            ->assertSee('class="status status-stopped"', false)->assertDontSee('class="status status-ready"', false)->assertSee('Start containers');
    }

    public function test_environment_observations_cannot_overwrite_concurrent_actions_or_changed_credentials(): void
    {
        $worker = $this->worker();
        $environment = $this->environment($worker);
        $change = 'action';
        Http::fake(function () use ($environment, $worker, &$change) {
            if ($change === 'action') {
                $environment->update(['worker_action_pending' => 'stop', 'status_revision' => 1]);
            } else {
                $worker->update(['token' => str_repeat('new-token', 6)]);
            }

            return Http::response(['application' => 'meros', 'slug' => 'example', 'title' => 'Example', 'port' => 18082,
                'url' => 'http://localhost:18082', 'status' => 'ready', 'error' => null]);
        });
        app(EnvironmentStatusMonitor::class)->dispatchDue();
        $this->processCheck();
        $this->assertSame('provisioning', $environment->fresh()->status);
        $this->assertNull($environment->fresh()->status_checked_at);
        $environment->update(['worker_action_pending' => null]);
        $change = 'credentials';
        $this->travel(61)->seconds();
        app(EnvironmentStatusMonitor::class)->dispatchDue();
        $this->processCheck();
        $this->assertSame('provisioning', $environment->fresh()->status);
        $this->assertNull($environment->fresh()->status_checked_at);
    }

    public function test_environment_checks_obey_backpressure_and_duplicate_deliveries_do_not_overlap(): void
    {
        $environment = $this->environment($this->worker());
        config(['aeris.worker_status_max_pending' => 1]);
        $monitor = app(EnvironmentStatusMonitor::class);
        $duplicateChecked = false;
        Http::fake(function () use ($environment, &$duplicateChecked) {
            $current = $environment->fresh();
            (new CheckEnvironmentStatus($current->id, $current->status_check_lease))->handle();
            $this->assertSame($current->status_check_lease, $environment->fresh()->status_check_lease);
            $duplicateChecked = true;

            return Http::response(['application' => 'meros', 'slug' => 'example', 'title' => 'Example', 'port' => 18082,
                'url' => 'http://localhost:18082', 'status' => 'ready', 'error' => null]);
        });
        $this->assertSame(1, $monitor->dispatchDue());
        $this->assertSame(0, $monitor->dispatchDue());
        $this->processCheck();
        $this->assertTrue($duplicateChecked);
        Http::assertSentCount(1);
        $this->travel(61)->seconds();
        $this->assertSame(1, $monitor->dispatchDue());
        $this->travel(6)->minutes();
        $this->assertSame(0, $monitor->dispatchDue());
        $this->processCheck();
        Http::assertSentCount(1);
        $this->assertNull($environment->fresh()->status_check_lease);
    }

    public function test_schedule_and_default_database_queue_automatically_check_and_confirm_update_outcomes(): void
    {
        $worker = $this->worker();
        $version = 'v1.0.0';
        $state = 'idle';
        $offline = false;
        Http::fake(function ($request) use (&$version, &$state, &$offline) {
            $this->assertStringStartsWith('https://worker.example.test:8443/v1/worker', $request->url());
            if ($offline) {
                throw new ConnectionException('private error');
            }

            return str_ends_with($request->url(), '/updates')
                ? Http::response(['state' => $state, 'version' => $state === 'idle' ? null : 'v1.1.0', 'error' => null])
                : Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'version' => $version, 'updates_supported' => true]);
        });
        $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains($event->command ?? '', 'aeris:workers-monitor'));
        $this->assertNotNull($event);
        $this->assertSame('* * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->artisan('aeris:workers-monitor')->expectsOutput('Queued 1 worker status checks.')->assertSuccessful();
        $pending = DB::table('jobs')->sole();
        $this->assertSame('default', $pending->queue);
        $this->assertStringNotContainsString($worker->token, $pending->payload);
        $this->assertStringNotContainsString('tls_identity', $pending->payload);
        $this->assertNotNull($worker->fresh()->status_check_lease);
        $this->processCheck();
        $this->assertSame('online', $worker->fresh()->connection_status);
        $this->assertSame('v1.0.0', $worker->fresh()->installed_version);
        $this->assertNull($worker->fresh()->status_check_lease);
        $this->assertDatabaseCount('jobs', 0);
        $this->get('/workers')->assertSee('Online at last check')->assertSee('status status-ready', false);
        Http::assertSentCount(2);
        $this->travel(2)->minutes();
        $this->get('/workers')->assertSee('2 minutes ago');
        Http::assertSentCount(2);

        $worker->refresh()->update(['update_state' => 'accepted', 'update_version' => 'v1.1.0']);
        $offline = true;
        $this->artisan('aeris:workers-monitor')->assertSuccessful();
        $this->processCheck();
        $this->assertSame('uncertain', $worker->fresh()->update_state);
        $this->assertSame('offline', $worker->fresh()->connection_status);
        $this->assertNotNull($worker->fresh()->last_seen_at);
        $this->get('/workers')->assertSee('connection uncertain')->assertSee('status status-provisioning', false);
        $offline = false;
        $state = 'succeeded';
        $this->travel(61)->seconds();
        $this->artisan('aeris:workers-monitor')->assertSuccessful();
        $this->processCheck();
        $this->assertSame('uncertain', $worker->fresh()->update_state);
        $version = 'v1.1.0';
        $this->travel(61)->seconds();
        $this->artisan('aeris:workers-monitor')->assertSuccessful();
        $this->processCheck();
        $this->assertSame('succeeded', $worker->fresh()->update_state);
        $this->assertSame('v1.1.0', $worker->fresh()->installed_version);
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    }

    public function test_bounded_batches_overlap_leases_and_expired_queued_jobs_cannot_accumulate(): void
    {
        Http::fake();
        foreach (['East', 'West', 'North', 'South'] as $name) {
            $this->worker($name);
        }
        config(['aeris.worker_status_batch_size' => 1]);
        $monitor = app(WorkerStatusMonitor::class);
        $this->assertSame(1, $monitor->dispatchDue());
        $this->assertSame(1, $monitor->dispatchDue());
        $this->assertSame(0, $monitor->dispatchDue());
        $this->assertDatabaseCount('jobs', 2);
        $this->assertSame(2, WorkerConnection::whereNotNull('status_check_lease')->count());
        $this->travel(6)->minutes();
        $this->assertSame(0, $monitor->dispatchDue());
        $this->assertDatabaseCount('jobs', 2);
        $this->processCheck();
        $this->processCheck();
        Http::assertNothingSent();
        $this->assertSame(1, $monitor->dispatchDue());
        $this->assertNotNull(WorkerConnection::where('name', 'North')->firstOrFail()->status_check_lease);
        $lock = Cache::lock('aeris.worker-status-dispatch', 55);
        $this->assertTrue($lock->get());
        try {
            $this->assertSame(0, $monitor->dispatchDue());
        } finally {
            $lock->release();
        }
    }

    /**
     * Require a verified pinned runtime and keep all monitoring requests within their budgets.
     *
     * @return void
     */
    public function test_pool_monitoring_records_pinned_runtime_readiness_with_bounded_requests(): void
    {
        $worker = $this->worker();
        $pool = $this->placementPool();
        $worker->forceFill(['worker_pool_id' => $pool->id])->saveOrFail();
        $runtime = $this->workerRuntimeCandidate();
        Http::fake(function ($request, $options) use (&$runtime) {
            $this->assertSame(5, $options['timeout']);
            if (str_ends_with($request->url(), '/runtime-default')) {
                return Http::response(['release' => $runtime]);
            }
            if (str_ends_with($request->url(), '/updates')) {
                return Http::response(['state' => 'idle', 'version' => null, 'error' => null]);
            }

            return Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'version' => 'v1.0.0',
                'updates_supported' => true, 'resources' => $this->poolWorkerCapacity()]);
        });
        $monitor = app(WorkerStatusMonitor::class);
        $monitor->dispatchDue();
        $this->processCheck();
        $this->assertTrue($worker->fresh()->pool_runtime_ready);
        $this->assertSame(now()->format('Y-m-d H:i:s'), $worker->fresh()->pool_runtime_checked_at->format('Y-m-d H:i:s'));
        Http::assertSentCount(3);
        $runtime = null;
        $this->travel(61)->seconds();
        $monitor->dispatchDue();
        $this->processCheck();
        $this->assertFalse($worker->fresh()->pool_runtime_ready);
        $this->assertSame('online', $worker->fresh()->connection_status);
        $runtime = ['reference' => 'invalid', 'manifest' => []];
        $this->travel(61)->seconds();
        $monitor->dispatchDue();
        $this->processCheck();
        $this->assertFalse($worker->fresh()->pool_runtime_ready);
        $this->assertSame(now()->format('Y-m-d H:i:s'), $worker->fresh()->pool_runtime_checked_at->format('Y-m-d H:i:s'));
    }

    /**
     * Discard old pool runtime observations when membership changes during a worker check.
     *
     * @return void
     */
    public function test_pool_membership_changes_fence_background_runtime_observations(): void
    {
        $worker = $this->worker();
        $pool = $this->placementPool();
        $worker->forceFill(['worker_pool_id' => $pool->id])->saveOrFail();
        $changed = false;
        Http::fake(function ($request) use ($worker, &$changed) {
            if (! $changed) {
                $worker->forceFill(['worker_pool_id' => null])->saveOrFail();
                $changed = true;
            }
            if (str_ends_with($request->url(), '/runtime-default')) {
                return Http::response(['release' => $this->workerRuntimeCandidate()]);
            }

            return Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'version' => 'v1.0.0', 'updates_supported' => false]);
        });
        $monitor = app(WorkerStatusMonitor::class);
        $monitor->dispatchDue();
        $this->processCheck();
        $this->assertNull($worker->fresh()->pool_runtime_ready);
        $this->assertNull($worker->fresh()->checked_at);
        $this->travel(61)->seconds();
        $monitor->dispatchDue();
        $this->processCheck();
        $this->assertSame('online', $worker->fresh()->connection_status);
        $this->assertNull($worker->fresh()->pool_runtime_ready);
        Http::assertSentCount(3);
    }

    public function test_shared_default_queue_backlog_applies_backpressure_and_sync_is_refused(): void
    {
        $worker = $this->worker();
        config(['aeris.worker_status_max_pending' => 1]);
        Queue::connection('database')->pushRaw('{"job":"unrelated-default-work"}', 'default');
        $this->assertSame(0, app(WorkerStatusMonitor::class)->dispatchDue());
        $this->assertNull($worker->fresh()->status_check_lease);
        config(['aeris.worker_status_queue_connection' => 'sync', 'queue.connections.sync.driver' => 'sync']);
        $this->artisan('aeris:workers-monitor')->assertFailed();
        $this->assertDatabaseCount('jobs', 1);
    }

    public function test_credential_rotation_during_io_discards_old_result_and_next_job_uses_new_identity(): void
    {
        $worker = $this->worker();
        $worker->update(['tls_identity' => ['ca_cert' => 'old-ca', 'client_cert' => 'old-cert', 'client_key' => 'old-key']]);
        $rotated = false;
        Http::fake(function ($request, $options) use ($worker, &$rotated) {
            if (! $rotated) {
                $this->assertTrue($request->hasHeader('Authorization', 'Bearer '.$worker->token));
                $this->assertSame('old-key', file_get_contents($options['ssl_key']));
                $worker->update(['token' => str_repeat('new-token', 6), 'tls_identity' => ['ca_cert' => 'new-ca', 'client_cert' => 'new-cert', 'client_key' => 'new-key']]);
                $rotated = true;
            } else {
                $this->assertTrue($request->hasHeader('Authorization', 'Bearer '.str_repeat('new-token', 6)));
                $this->assertSame('new-key', file_get_contents($options['ssl_key']));
            }

            return Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'version' => 'v1.0.0', 'updates_supported' => false]);
        });
        $monitor = app(WorkerStatusMonitor::class);
        $monitor->dispatchDue();
        $this->processCheck();
        $this->assertNull($worker->fresh()->checked_at);
        $this->assertNull($worker->fresh()->installed_version);
        $this->assertSame('unknown', $worker->fresh()->connection_status);
        $this->travel(61)->seconds();
        $monitor->dispatchDue();
        $this->processCheck();
        $this->assertSame('online', $worker->fresh()->connection_status);
        $this->assertSame(str_repeat('new-token', 6), $worker->fresh()->token);
    }

    public function test_background_idle_observation_cannot_erase_a_concurrently_accepted_update(): void
    {
        $worker = $this->worker();
        $accepted = false;
        Http::fake(function ($request) use ($worker, &$accepted) {
            if (str_ends_with($request->url(), '/updates')) {
                if (! $accepted) {
                    $worker->update(['update_state' => 'accepted', 'update_version' => 'v1.1.0']);
                    $accepted = true;
                }

                return Http::response(['state' => 'idle', 'version' => null, 'error' => null]);
            }

            return Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'version' => 'v1.0.0', 'updates_supported' => true]);
        });
        $monitor = app(WorkerStatusMonitor::class);
        $monitor->dispatchDue();
        $this->processCheck();
        $this->assertSame('accepted', $worker->fresh()->update_state);
        $this->assertSame('v1.1.0', $worker->fresh()->update_version);
        $this->assertNull($worker->fresh()->checked_at);
        $this->travel(61)->seconds();
        $monitor->dispatchDue();
        $this->processCheck();
        $this->assertSame('uncertain', $worker->fresh()->update_state);
        $this->assertSame('v1.1.0', $worker->fresh()->update_version);
    }

    public function test_duplicate_running_delivery_does_not_overlap_or_release_the_active_lease(): void
    {
        $worker = $this->worker();
        $duplicateChecked = false;
        Http::fake(function () use ($worker, &$duplicateChecked) {
            $current = $worker->fresh();
            $this->assertNotNull($current->status_check_started_at);
            (new CheckWorkerStatus($worker->id, $current->status_check_lease))->handle(app(WorkerUpdates::class));
            $this->assertSame($current->status_check_lease, $worker->fresh()->status_check_lease);
            $duplicateChecked = true;

            return Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'version' => 'v1.0.0', 'updates_supported' => false]);
        });
        app(WorkerStatusMonitor::class)->dispatchDue();
        $this->processCheck();
        $this->assertTrue($duplicateChecked);
        $this->assertSame('online', $worker->fresh()->connection_status);
        $this->assertNull($worker->fresh()->status_check_lease);
        Http::assertSentCount(1);
    }

    public function test_monitoring_validates_persists_and_renders_update_unavailability_reasons_safely(): void
    {
        $worker = $this->worker();
        $reason = 'Git/Go missing from root service PATH. Install them and restart the worker service.';
        $supported = false;
        Http::fake(function ($request) use (&$reason, &$supported) {
            return str_ends_with($request->url(), '/updates') ? Http::response(['state' => 'idle', 'version' => null, 'error' => null])
                : Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'version' => 'v1.0.0',
                    'updates_supported' => $supported, 'updates_unavailable_reason' => $reason]);
        });
        $monitor = app(WorkerStatusMonitor::class);
        $monitor->dispatchDue();
        $this->processCheck();
        $this->assertSame($reason, $worker->fresh()->updates_unavailable_reason);
        $this->get(route('workers.show', $worker))->assertSee($reason);
        $reason = '<script>alert(1)</script> Go missing';
        $this->travel(61)->seconds();
        $monitor->dispatchDue();
        $this->processCheck();
        $this->get(route('workers.show', $worker))->assertSee($reason)->assertDontSee($reason, false);
        foreach ([str_repeat('private-overlong', 30), "Git missing\nprivate control text", ['invalid' => 'type']] as $reason) {
            $this->travel(61)->seconds();
            $monitor->dispatchDue();
            $this->processCheck();
            $saved = $worker->fresh()->updates_unavailable_reason;
            $this->assertIsString($saved);
            $this->assertLessThanOrEqual(300, mb_strlen($saved));
            $this->assertStringNotContainsString('private', $saved);
        }
        $supported = true;
        $reason = 'stale reason';
        $this->travel(61)->seconds();
        $monitor->dispatchDue();
        $this->processCheck();
        $this->assertTrue($worker->fresh()->updates_supported);
        $this->assertNull($worker->fresh()->updates_unavailable_reason);
    }

    /**
     * Register a downloaded provisioning bundle with enabled Cloudflare and Web Hosting pools.
     *
     * @return WorkerConnection Worker awaiting its first runtime and health observations.
     */
    private function provisionedWorker(): WorkerConnection
    {
        $settings = PortalSetting::current();
        $settings->forceFill(['id' => 1, 'customer_portals_enabled' => true])->saveOrFail();
        Integration::create(['provider' => 'cloudflare', 'enabled' => true,
            'credentials' => ['token' => 'read-token', 'write_token' => 'write-token'],
            'settings' => ['connected' => true, 'domains_enabled' => true, 'zone_name' => 'example.test',
                'account_id' => str_repeat('a', 32), 'zone_id' => str_repeat('b', 32)]]);
        $pool = $this->placementPool();
        $worker = $this->worker();
        $worker->forceFill(['worker_pool_id' => $pool->id])->saveOrFail();
        DB::table('infrastructure_runs')->insert([
            'id' => (string) Str::uuid(), 'worker_pool_id' => $pool->id,
            'worker_connection_id' => $worker->id, 'operation' => 'provision', 'bundle_state' => 'consumed',
            'repository' => 'example/connector', 'workflow' => 'provision.yml', 'ref' => '1.x',
            'environment' => 'production', 'profile' => 'test', 'private_address' => '10.42.0.20/24',
            'preflight' => true, 'status' => 'success', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $worker;
    }

    /**
     * Provision and verify a single tunnel after monitoring observes an install-ready worker.
     *
     * @return void
     */
    public function test_monitoring_automatically_prepares_provisioned_worker_routing_once(): void
    {
        $worker = $this->provisionedWorker();
        $id = '12345678-1234-1234-1234-123456789abc';
        $running = false;
        Http::fake(function ($request) use ($id, &$running) {
            if (str_ends_with($request->url(), '/runtime-default')) {
                return Http::response(['release' => $this->workerRuntimeCandidate()]);
            }
            if (str_ends_with($request->url(), '/v1/worker')) {
                return Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'version' => 'v1.0.0',
                    'updates_supported' => false, 'resources' => $this->poolWorkerCapacity() + ['resource_holds_supported' => true]]);
            }
            if (str_ends_with($request->url(), '/cloudflare/connector')) {
                if ($request->method() === 'PUT') {
                    $running = true;
                }

                return Http::response(['available' => true, 'running' => $running, 'enabled' => $running,
                    'tunnel_id' => $running ? $id : null]);
            }
            if (str_ends_with($request->url(), '/token')) {
                return Http::response(['success' => true, 'result' => str_repeat('t', 32)]);
            }

            return Http::response(['success' => true, 'result' => ['id' => $id, 'name' => $request['name'] ?? 'aeris']]);
        });
        app(WorkerStatusMonitor::class)->dispatchDue();
        $this->processCheck();
        $this->assertDatabaseCount('jobs', 1);
        $this->assertStringNotContainsString($worker->token, DB::table('jobs')->sole()->payload);
        PrepareProvisionedWorker::dispatchIfNeeded($worker->fresh());
        $this->assertDatabaseCount('jobs', 1);
        $job = Queue::connection('database')->pop('worker-bundles');
        $this->assertInstanceOf(DatabaseJob::class, $job);
        $this->app->make('queue.worker')->process('database', $job, new WorkerOptions(maxTries: 1, timeout: 900));
        $this->assertTrue($job->isDeleted());
        $this->assertDatabaseHas('cloudflare_deployments', ['worker_connection_id' => $worker->id,
            'state' => 'running', 'tunnel_id' => $id]);
        $this->assertTrue($worker->fresh()->cloudflare_enabled);
        $this->assertTrue(app(WorkerPools::class)->ready($worker->fresh()));
        $this->travel(61)->seconds();
        app(WorkerStatusMonitor::class)->dispatchDue();
        $this->processCheck();
        $this->assertDatabaseCount('jobs', 0);
    }

    /**
     * Do not change manual workers, disabled integrations or unfinished installations.
     *
     * @return void
     */
    public function test_automatic_routing_rechecks_eligibility_and_preserves_unresolved_reservations(): void
    {
        $worker = $this->provisionedWorker();
        $setup = Mockery::mock(CloudflareWorkerSetup::class);
        $setup->shouldNotReceive('prepare');
        $job = new PrepareProvisionedWorker($worker->id);
        $job->handle($setup);
        $worker->forceFill(['connection_status' => 'online', 'checked_at' => now(),
            'pool_runtime_ready' => true, 'pool_runtime_checked_at' => now(),
            'resource_status' => $this->poolWorkerCapacity() + ['resource_holds_supported' => true]])->saveOrFail();
        $integration = Integration::firstOrFail();
        $integration->update(['enabled' => false]);
        $job->handle($setup);
        $integration->update(['enabled' => true]);
        $worker->workerPool->update(['enabled' => false]);
        $job->handle($setup);
        $worker->workerPool->update(['enabled' => true]);
        DB::table('infrastructure_runs')->update(['bundle_state' => 'ready']);
        $job->handle($setup);
        DB::table('infrastructure_runs')->update(['bundle_state' => 'consumed', 'worker_connection_id' => null]);
        $job->handle($setup);
        DB::table('infrastructure_runs')->update(['worker_connection_id' => $worker->id]);
        CloudflareDeployment::create(['worker_key' => 'worker:'.$worker->id, 'worker_connection_id' => $worker->id,
            'account_id' => str_repeat('a', 32), 'zone_id' => str_repeat('b', 32),
            'name' => 'unresolved', 'state' => 'uncertain']);
        $job->handle($setup);
        PrepareProvisionedWorker::dispatchIfNeeded($worker->fresh());
        $this->assertDatabaseCount('jobs', 0);
        Http::assertNothingSent();
    }

    /**
     * Retain a visible safe failure and refuse automatic retries even before reservation creation.
     *
     * @return void
     */
    public function test_failed_automatic_routing_is_visible_and_not_retried(): void
    {
        $worker = $this->provisionedWorker();
        $worker->forceFill(['connection_status' => 'online', 'checked_at' => now(),
            'pool_runtime_ready' => true, 'pool_runtime_checked_at' => now(),
            'resource_status' => $this->poolWorkerCapacity() + ['resource_holds_supported' => true]])->saveOrFail();
        $setup = Mockery::mock(CloudflareWorkerSetup::class);
        $setup->shouldReceive('prepare')->once()->andThrow(new \RuntimeException('private-token-do-not-expose'));
        $this->app->instance(CloudflareWorkerSetup::class, $setup);
        PrepareProvisionedWorker::dispatchIfNeeded($worker->fresh());
        $job = Queue::connection('database')->pop('worker-bundles');
        $this->assertInstanceOf(DatabaseJob::class, $job);
        $this->app->make('queue.worker')->process('database', $job, new WorkerOptions(maxTries: 1, timeout: 900));
        $this->assertNotNull($worker->fresh()->cloudflare_error);
        $this->assertFalse($worker->fresh()->cloudflare_enabled);
        $this->get(route('workers.show', $worker))->assertOk()->assertSee($worker->fresh()->cloudflare_error)
            ->assertDontSee('private-token-do-not-expose');
        PrepareProvisionedWorker::dispatchIfNeeded($worker->fresh());
        $this->assertDatabaseCount('jobs', 0);
    }
}
