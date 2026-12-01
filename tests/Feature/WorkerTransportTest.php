<?php

namespace Tests\Feature;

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
        $file = tempnam(sys_get_temp_dir(), 'aeris-ca-');
        try {
            config(['services.aeris_worker.ca_cert' => $file, 'services.aeris_worker.client_cert' => $file, 'services.aeris_worker.client_key' => $file]);
            Http::fake(function (Request $request, array $options) use ($file) {
                $this->assertSame($file, $options['verify']);
                $this->assertSame($file, $options['cert']);
                $this->assertSame($file, $options['ssl_key']);
                $this->assertFalse($options['allow_redirects']);

                return Http::response(['service' => 'aeris-worker', 'api_version' => '1']);
            });
            (new AerisWorker('https://worker.example.test', str_repeat('a', 32)))->check();
        } finally {
            unlink($file);
        }
    }

    public function test_missing_tls_material_fails_before_sending_credentials(): void
    {
        Http::fake();
        config(['services.aeris_worker.ca_cert' => '/missing/aeris-ca.pem']);
        $this->expectException(RuntimeException::class);
        try {
            (new AerisWorker('https://worker.example.test', str_repeat('a', 32)))->check();
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_default_worker_token_can_be_read_from_a_mounted_file(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'aeris-token-');
        try {
            file_put_contents($file, str_repeat('a', 32)."\n");
            config(['services.aeris_worker.url' => 'https://worker.example.test', 'services.aeris_worker.token' => null, 'services.aeris_worker.token_file' => $file]);
            Http::fake(['worker.example.test/*' => Http::response(['service' => 'aeris-worker', 'api_version' => '1'])]);
            app(AerisWorker::class)->check();
            Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer '.str_repeat('a', 32)));
        } finally {
            unlink($file);
        }
    }
}
