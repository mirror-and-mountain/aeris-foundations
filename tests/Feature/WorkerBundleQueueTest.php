<?php

namespace Tests\Feature;

use Closure;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Jobs\DatabaseJob;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use MM\Aeris\Workers\Models\WorkerBundleBuild;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Services\WorkerBundle;
use MM\Aeris\Workers\Services\WorkerPrivateFiles;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class WorkerBundleQueueTest extends TestCase
{
    use RefreshDatabase;
    use UsesPortalAuthentication;

    public function test_database_queue_reserves_and_processes_bundle_with_one_time_download(): void
    {
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        config([
            'services.aeris_worker.local_portal_enabled' => true,
            'aeris.worker_bundle_queue_connection' => 'database',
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

        $observedRunning = false;
        $builder = new class(function () use (&$observedRunning): void {
            $build = WorkerBundleBuild::firstOrFail();
            $this->assertSame('building', $build->state);
            $this->assertDatabaseCount('worker_connections', 0);
            $reserved = DB::table('jobs')->sole();
            $this->assertNotNull($reserved->reserved_at);
            $this->assertSame(1, $reserved->attempts);
            $this->get(route('workers.bundle.show', $build))->assertOk()->assertSee('State: building');
            $observedRunning = true;
        }) extends WorkerBundle
        {

            public function __construct(private Closure $onCompile) {}

            protected function compile(string $source, WorkerPrivateFiles $files, array $data): void
            {
                ($this->onCompile)();
                mkdir($source.'/deploy/bundle', 0700, true);
                mkdir($source.'/deploy/shared', 0700);
                mkdir($source.'/deploy/apps/meros', 0700, true);
                mkdir($source.'/internal/cli', 0700, true);
                file_put_contents($source.'/internal/cli/install.go',
                    'CloudflaredRequired bool `json:"cloudflared_required,omitempty"`; if bundle.CloudflaredRequired && !connectors.Available()');
                file_put_contents($source.'/deploy/bundle/install.sh', "#!/bin/sh\nexit 0\n");
                file_put_contents($source.'/deploy/bundle/install-cloudflared.sh', "#!/bin/sh\nexit 0\n");
                file_put_contents($source.'/deploy/shared/compose.yaml', "services: {}\n");
                file_put_contents($source.'/deploy/apps/meros/Dockerfile', "FROM base AS runtime\n");
                $files->write('aeris', 'database queue fixture binary', 0700);
            }
        };
        $this->app->instance(WorkerBundle::class, $builder);

        $this->post(route('workers.bundle.store'), [
            'name' => 'Queued worker', 'url' => 'https://worker.example.test:8443',
            'version' => 'v1.2.3', 'os' => 'linux', 'arch' => 'arm64',
        ])->assertRedirect();
        $build = WorkerBundleBuild::firstOrFail();
        $this->assertSame('queued', $build->state);
        $this->assertDatabaseCount('worker_connections', 0);
        $pending = DB::table('jobs')->sole();
        $this->assertSame('worker-bundles', $pending->queue);
        $this->assertNull($pending->reserved_at);
        $this->assertSame(0, $pending->attempts);
        $this->assertStringContainsString($build->id, $pending->payload);
        $this->get(route('workers.bundle.show', $build))->assertOk()->assertSee('State: queued');

        $job = Queue::connection('database')->pop('worker-bundles');
        $this->assertInstanceOf(DatabaseJob::class, $job);
        $this->assertSame('queued', $build->fresh()->state);
        $this->app->make('queue.worker')->process('database', $job, new WorkerOptions(maxTries: 1, timeout: 900));

        $this->assertTrue($observedRunning);
        $this->assertSame('ready', $build->fresh()->state, $build->fresh()->error ?? '');
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('worker_connections', 1);
        $this->assertSame(WorkerConnection::sole()->id, $build->fresh()->worker_connection_id);
        $this->get(route('workers.bundle.show', $build))->assertOk()->assertSee('Ready');
        $this->get(route('workers.index'))->assertOk()->assertSee(route('workers.bundle.show', $build));
        $this->get(route('workers.show', WorkerConnection::sole()))->assertOk()->assertSee(route('workers.bundle.show', $build));
        $path = storage_path('app/private/worker-bundle-downloads/'.$build->id.'.enc');
        $this->assertFileExists($path);

        $download = $this->post(route('workers.bundle.download', $build))
            ->assertOk()->assertDownload('aeris-worker-v1.2.3-linux-arm64.tar.gz');
        $this->assertStringContainsString('database queue fixture binary', gzdecode($download->streamedContent()));
        $this->assertSame('consumed', $build->fresh()->state);
        $this->assertFileDoesNotExist($path);
        $this->get(route('workers.index'))->assertOk()->assertDontSee(route('workers.bundle.show', $build));
        $this->get(route('workers.show', WorkerConnection::sole()))->assertOk()->assertDontSee(route('workers.bundle.show', $build));
        $this->post(route('workers.bundle.download', $build))
            ->assertRedirect(route('workers.bundle.show', $build))->assertSessionHasErrors('bundle');
    }
}
