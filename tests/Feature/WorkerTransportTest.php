<?php

namespace Tests\Feature;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use MM\Aeris\Services\AerisWorker;
use RuntimeException;
use Tests\TestCase;

class WorkerTransportTest extends TestCase
{
    public function test_hosted_worker_requests_refuse_plaintext_even_on_loopback(): void
    {
        config(['aeris.access_mode' => 'hosted']);
        Http::fake();
        $this->assertFalse(AerisWorker::validUrl('http://127.0.0.1:8081'));
        $this->expectException(RuntimeException::class);
        try {
            (new AerisWorker('http://127.0.0.1:8081', str_repeat('a', 32)))->check();
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_worker_tls_options_apply_to_saved_connections_without_disabling_verification(): void
    {
        $paths = [];
        Http::fake(function (Request $request, array $options) use (&$paths) {
            foreach (['verify' => 'ca', 'cert' => 'cert', 'ssl_key' => 'key'] as $option => $contents) {
                $paths[] = $options[$option];
                $this->assertSame($contents, file_get_contents($options[$option]));
                $this->assertSame(0600, fileperms($options[$option]) & 0777);
            }
            $this->assertFalse($options['allow_redirects']);

            return Http::response(['service' => 'aeris-worker', 'api_version' => '1']);
        });
        (new AerisWorker('https://worker.example.test', str_repeat('a', 32), ['ca_cert' => 'ca', 'client_cert' => 'cert', 'client_key' => 'key']))->check();
        foreach ($paths as $path) {
            $this->assertFileDoesNotExist($path);
        }
    }

    public function test_separate_workers_ignore_global_tls_settings_and_use_system_trust(): void
    {
        config(['services.aeris_worker.ca_cert' => '/missing/ca', 'services.aeris_worker.client_cert' => '/missing/client', 'services.aeris_worker.client_key' => '/missing/key']);
        Http::fake(function (Request $request, array $options) {
            $this->assertTrue($options['verify']);
            $this->assertArrayNotHasKey('cert', $options);
            $this->assertArrayNotHasKey('ssl_key', $options);

            return Http::response(['service' => 'aeris-worker', 'api_version' => '1']);
        });
        (new AerisWorker('https://worker.example.test', str_repeat('a', 32)))->check();
    }

    public function test_private_tls_files_are_removed_after_failed_requests(): void
    {
        $paths = [];
        Http::fake(function (Request $request, array $options) use (&$paths) {
            $paths = [$options['verify'], $options['cert'], $options['ssl_key']];
            throw new ConnectionException('private error');
        });
        try {
            (new AerisWorker('https://worker.example.test', str_repeat('a', 32), ['ca_cert' => 'ca', 'client_cert' => 'cert', 'client_key' => 'key']))->check();
            $this->fail('Expected connection failure.');
        } catch (RuntimeException $exception) {
            $this->assertStringNotContainsString('private error', $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }
        foreach ($paths as $path) {
            $this->assertFileDoesNotExist($path);
        }
    }

    public function test_missing_tls_material_fails_before_sending_credentials(): void
    {
        Http::fake();
        $this->expectException(RuntimeException::class);
        try {
            (new AerisWorker('https://worker.example.test', str_repeat('a', 32), ['ca_cert' => 'ca']))->check();
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_registered_worker_does_not_use_default_worker_credentials(): void
    {
        config(['services.aeris_worker.url' => 'https://other.example.test', 'services.aeris_worker.token' => str_repeat('b', 32)]);
        Http::fake(['worker.example.test/*' => Http::response(['service' => 'aeris-worker', 'api_version' => '1'])]);
        (new AerisWorker('https://worker.example.test', str_repeat('a', 32)))->check();
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer '.str_repeat('a', 32)));
    }
}
