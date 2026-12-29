<?php

namespace Tests\Feature;

use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use MM\Aeris\Portal\Services\OperationAttempts;
use MM\Aeris\Portal\Services\QueueWorkerHealth;
use MM\Aeris\Users\Models\User;
use Mockery;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class QueueWorkerHealthTest extends TestCase
{
    use RefreshDatabase, UsesPortalAuthentication;

    /**
     * Configure the durable connection used by portal background work.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        config(['queue.default' => 'database', 'queue.connections.database.driver' => 'database',
            'queue.connections.database.queue' => 'default']);
    }

    /**
     * Independent consumer events report idleness and graceful shutdown.
     *
     * @return void
     */
    public function test_consumer_events_report_all_subscribed_queues_and_shutdown(): void
    {
        Event::dispatch(new Looping('database', 'default,worker-bundles'));
        $this->assertSame('healthy', app(QueueWorkerHealth::class)->status()['state']);
        $this->assertSame(2, DB::table('queue_worker_heartbeats')->count());
        Event::dispatch(new WorkerStopping);
        $this->assertSame('unavailable', app(QueueWorkerHealth::class)->status()['state']);
    }

    /**
     * Do not confuse a long backup with a stopped consumer.
     *
     * @return void
     */
    public function test_long_job_remains_busy_without_loop_events_and_completion_restores_health(): void
    {
        Event::dispatch(new Looping('database', 'default'));
        $job = Mockery::mock(Job::class);
        $job->shouldReceive('payload')->andReturn([]);
        $job->shouldReceive('timeout')->andReturn(1050);
        Event::dispatch(new JobProcessing('database', $job));
        $this->travel(120)->seconds();
        $this->assertSame('busy', app(QueueWorkerHealth::class)->status()['state']);
        Event::dispatch(new JobProcessed('database', $job));
        $this->assertSame('healthy', app(QueueWorkerHealth::class)->status()['state']);
    }

    /**
     * A same-host dead PID must not hide behind the long-job execution allowance.
     *
     * @return void
     */
    public function test_dead_local_consumer_is_detected_during_a_long_job(): void
    {
        if (! function_exists('posix_kill')) {
            $this->markTestSkipped('Local PID inspection requires POSIX.');
        }
        Event::dispatch(new Looping('database', 'default'));
        DB::table('queue_worker_heartbeats')->update(['pid' => 2147483647, 'busy_until' => now()->addMinutes(18)]);
        $this->assertSame('unavailable', app(QueueWorkerHealth::class)->status()['state']);
    }

    /**
     * A stopped consumer must not mask a second healthy consumer.
     *
     * @return void
     */
    public function test_multiple_consumers_are_independent_and_expire(): void
    {
        $first = new QueueWorkerHealth;
        $first->looping(new Looping('database', 'default'));
        $first->stopped();
        $second = new QueueWorkerHealth;
        $second->looping(new Looping('database', 'default'));
        $this->assertSame('healthy', app(QueueWorkerHealth::class)->status()['state']);
        $this->travel(61)->seconds();
        $this->assertSame('unavailable', app(QueueWorkerHealth::class)->status()['state']);
    }

    /**
     * Uninstrumented queues are explicitly unknown, not assumed stopped.
     *
     * @return void
     */
    public function test_missing_telemetry_is_unknown_and_inline_queues_are_not_monitored(): void
    {
        $this->assertSame('unknown', app(QueueWorkerHealth::class)->status()['state']);
        config(['queue.connections.inline.driver' => 'sync']);
        $job = Mockery::mock(Job::class);
        app(QueueWorkerHealth::class)->processing('inline', $job);
        $this->assertSame(0, DB::table('queue_worker_heartbeats')->count());
    }

    /**
     * An attempt stays unproven while it runs and is proven once it finishes or its consumer moves on.
     *
     * @return void
     */
    public function test_operation_attempts_are_proven_by_completion_idle_heartbeats_or_shutdown(): void
    {
        $health = app(QueueWorkerHealth::class);
        $health->looping(new Looping('database', 'default'));
        $attempts = app(OperationAttempts::class);
        $operation = [['recovery', 'one']];
        $attempts->run('recovery', 'one', fn () => $this->assertCount(1, $attempts->unproven($operation)));
        $this->assertCount(0, $attempts->unproven($operation));

        DB::table('operation_attempts')->insert(['operation_type' => 'sync', 'operation_id' => 'two',
            'worker_id' => $health->workerId(), 'started_at' => now()]);
        $this->assertCount(1, $attempts->unproven([['sync', 'two']]));
        $this->travel(6)->seconds();
        DB::table('queue_worker_heartbeats')->where('worker_id', $health->workerId())->update(['last_seen_at' => now(), 'busy_until' => null]);
        $this->assertCount(0, $attempts->unproven([['sync', 'two']]));

        DB::table('operation_attempts')->insert(['operation_type' => 'backup', 'operation_id' => 'three',
            'worker_id' => $health->workerId(), 'started_at' => now()->addSecond()]);
        $this->assertCount(1, $attempts->unproven([['backup', 'three']]));
        Event::dispatch(new WorkerStopping);
        $this->assertCount(0, $attempts->unproven([['backup', 'three']]));
    }

    /**
     * Attempts without a known consumer need an operator decision, which then closes them.
     *
     * @return void
     */
    public function test_unattributed_attempts_stay_unproven_until_abandoned(): void
    {
        $attempts = app(OperationAttempts::class);
        DB::table('operation_attempts')->insert(['operation_type' => 'backup', 'operation_id' => '7', 'started_at' => now()]);
        $this->assertCount(1, $attempts->unproven([['backup', '7']]));
        $attempts->abandon([['backup', '7']]);
        $this->assertCount(0, $attempts->unproven([['backup', '7']]));
    }

    /**
     * Only SuperAdmins can ask queue workers to restart.
     *
     * @return void
     */
    public function test_queue_restart_is_limited_to_super_admins(): void
    {
        config(['services.aeris_worker.local_portal_enabled' => true]);
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->post('/queue-workers/restart')->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNotNull(Cache::get('illuminate:queue:restart'));
        Cache::forget('illuminate:queue:restart');
        $this->actingAs(User::factory()->create(['role' => 'view_only']), 'web');
        $this->post('/queue-workers/restart')->assertForbidden();
        $this->assertNull(Cache::get('illuminate:queue:restart'));
    }
}
