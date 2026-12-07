<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use MM\Aeris\Workers\Models\WorkerConnection;
use Tests\TestCase;

class WorkerConnectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_worker_connection_uses_the_configured_token(): void
    {
        config([
            'services.aeris_worker.url' => 'https://worker.example',
            'services.aeris_worker.token' => str_repeat('a', 32),
        ]);
        Http::fake(['worker.example/*' => Http::response([
            'service' => 'aeris-worker',
            'api_version' => '1',
        ])]);

        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('a', 32)]);
        $this->artisan('aeris:worker-check', ['worker' => $worker->id])->assertSuccessful();

        Http::assertSent(fn ($request) => $request->url() === 'https://worker.example/v1/worker'
            && $request->hasHeader('Authorization', 'Bearer '.str_repeat('a', 32)));
    }

    public function test_worker_connection_reports_authentication_failure(): void
    {
        config([
            'services.aeris_worker.url' => 'https://worker.example',
            'services.aeris_worker.token' => str_repeat('a', 32),
        ]);
        Http::fake(['worker.example/*' => Http::response([], 401)]);

        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('a', 32)]);
        $this->artisan('aeris:worker-check', ['worker' => $worker->id])
            ->expectsOutput('Worker authentication failed or the worker returned an unexpected response.')
            ->assertFailed();
    }

    public function test_worker_connection_rejects_unencrypted_remote_url(): void
    {
        config([
            'services.aeris_worker.url' => 'http://worker.example',
            'services.aeris_worker.token' => str_repeat('a', 32),
        ]);
        Http::fake();

        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'http://worker.example', 'token' => str_repeat('a', 32)]);
        $this->artisan('aeris:worker-check', ['worker' => $worker->id])->assertFailed();
        Http::assertNothingSent();
    }
}
