<?php

namespace Tests\Feature;

use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use MM\Aeris\Portal\Services\QueueWorkerHealth;
use Mockery;
use Tests\TestCase;

class QueueWorkerHealthTest extends TestCase
{
    use RefreshDatabase;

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
}
