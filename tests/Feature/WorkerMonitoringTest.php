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
use MM\Aeris\Jobs\CheckWorkerStatus;
use MM\Aeris\Models\WorkerConnection;
use MM\Aeris\Services\WorkerStatusMonitor;
use MM\Aeris\Services\WorkerUpdates;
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
        $this->get('/management/workers')->assertSee('Online at last check')->assertSee('status status-ready', false);
        Http::assertSentCount(2);
        $this->travel(2)->minutes();
        $this->get('/management/workers')->assertSee('2 minutes ago');
        Http::assertSentCount(2);

        $worker->refresh()->update(['update_state' => 'accepted', 'update_version' => 'v1.1.0']);
        $offline = true;
        $this->artisan('aeris:workers-monitor')->assertSuccessful();
        $this->processCheck();
        $this->assertSame('uncertain', $worker->fresh()->update_state);
        $this->assertSame('offline', $worker->fresh()->connection_status);
        $this->assertNotNull($worker->fresh()->last_seen_at);
        $this->get('/management/workers')->assertSee('connection uncertain')->assertSee('status status-provisioning', false);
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
}
