<?php

namespace Tests\Feature;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use MM\Aeris\Backups\Services\SiteBackups;
use MM\Aeris\Sites\Services\ResourceAllocations;
use MM\Aeris\Workers\Services\AerisWorker;
use RuntimeException;
use Tests\TestCase;

class WorkerTransportTest extends TestCase
{
    /**
     * Site creation must name a registered application and the worker must confirm it.
     *
     * @return void
     */
    public function test_site_creation_requires_a_confirmed_registered_application(): void
    {
        $returned = 'meros';
        Http::fake(function () use (&$returned) {
            return Http::response(['application' => $returned, 'slug' => 'example', 'title' => 'Example', 'port' => 45678,
                'url' => 'http://localhost:45678', 'status' => 'provisioning'], 202);
        });
        $worker = new AerisWorker('https://worker.example.test', str_repeat('a', 32));
        $payload = ['slug' => 'example', 'application' => 'meros', 'title' => 'Example', 'port' => 45678];
        $this->assertSame('meros', $worker->createSite($payload)['application']);
        foreach ([[['application' => 'unknown'] + $payload, 'meros'], [$payload, 'unknown'], [array_diff_key($payload, ['application' => true]), 'meros']] as [$request, $response]) {
            $returned = $response;
            try {
                $worker->createSite($request);
                $this->fail('Site creation must reject an unregistered or unconfirmed application.');
            } catch (RuntimeException) {
            }
        }
        Http::assertSentCount(2);
    }

    /**
     * Resource holds must match exact requested environment slugs and allocations.
     *
     * @return void
     */
    public function test_resource_hold_round_trip_and_mismatched_response(): void
    {
        $id = str_repeat('a', 32);
        $environments = ['production' => ['slug' => 'example', 'resources' => ResourceAllocations::defaults('production')]];
        $changed = false;
        Http::fake(function (Request $request) use ($id, $environments, &$changed) {
            if ($request->method() === 'DELETE') {
                return Http::response(null, 204);
            }
            $result = ['id' => $id, 'root_slug' => 'example', 'expires_at' => now()->addHour()->toIso8601String(), 'environments' => $environments];
            if ($changed) {
                $result['root_slug'] = 'another';
            }

            return Http::response($result, $request->method() === 'POST' ? 201 : 200);
        });
        $worker = new AerisWorker('https://worker.example.test', str_repeat('a', 32));
        $this->assertSame($environments, $worker->createResourceHold($id, 'example', $environments)['environments']);
        $this->assertSame($id, $worker->resourceHold($id)['id']);
        $worker->releaseResourceHold($id);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request['id'] === $id && $request['expires_in_seconds'] === 3600 && $request['environments'] === $environments);
        $changed = true;
        $this->expectException(RuntimeException::class);
        $worker->createResourceHold($id, 'example', $environments);
    }

    /**
     * Renewal preserves the observed expiry and confirms the complete held allocation.
     *
     * @return void
     */
    public function test_resource_hold_renewal_confirms_identity_and_deadline(): void
    {
        $id = str_repeat('b', 32);
        $hold = ['id' => $id, 'root_slug' => 'example', 'expires_at' => '2026-12-17T17:00:00.123456789Z',
            'environments' => ['production' => ['slug' => 'example', 'resources' => ResourceAllocations::defaults('production')]]];
        $deadline = '2026-12-17T17:30:00Z';
        $mismatch = false;
        Http::fake(function (Request $request) use ($hold, &$mismatch) {
            $this->assertSame($hold['expires_at'], $request['expected_expires_at']);
            $response = $hold;
            $response['expires_at'] = $request['expires_at'];
            if ($mismatch) {
                $response['environments']['production']['slug'] = 'another';
            }

            return Http::response($response);
        });
        $worker = new AerisWorker('https://worker.example.test', str_repeat('a', 32));
        $this->assertSame($deadline, $worker->renewResourceHold($hold, $deadline)['expires_at']);
        $this->assertSame($deadline, $worker->renewResourceHold($hold, $deadline)['expires_at']);
        $mismatch = true;
        $this->expectException(RuntimeException::class);
        $worker->renewResourceHold($hold, $deadline);
    }

    /**
     * Invalid deadlines must not be sent to a worker.
     *
     * @return void
     */
    public function test_resource_hold_renewal_rejects_invalid_deadline(): void
    {
        Http::fake();
        $hold = ['id' => str_repeat('b', 32), 'root_slug' => 'example', 'expires_at' => '2026-12-17T17:00:00Z',
            'environments' => ['production' => ['slug' => 'example', 'resources' => ResourceAllocations::defaults('production')]]];
        try {
            (new AerisWorker('https://worker.example.test', str_repeat('a', 32)))->renewResourceHold($hold, '2026-02-30T17:30:00Z');
            $this->fail('Invalid expiry must not be sent.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('deadline', $exception->getMessage());
        }
        Http::assertNothingSent();
    }

    /**
     * A safe migration hold requires both worker capabilities.
     *
     * @return void
     */
    public function test_restore_holds_require_both_capabilities(): void
    {
        $response = ['service' => 'aeris-worker', 'api_version' => '1'];
        Http::fake(function () use (&$response) {
            return Http::response($response);
        });
        $worker = new AerisWorker('https://worker.example.test', str_repeat('a', 32));
        $this->assertFalse($worker->supportsRestoreResourceHolds());
        $response['restore_resource_holds_supported'] = true;
        $this->assertFalse($worker->supportsRestoreResourceHolds());
        $response['resource_hold_renewal_supported'] = true;
        $this->assertTrue($worker->supportsRestoreResourceHolds());
        $response['resource_hold_renewal_supported'] = 'true';
        $this->expectException(RuntimeException::class);
        $worker->supportsRestoreResourceHolds();
    }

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

    /**
     * Demo restore transport checks capability and does not return credentials.
     *
     * @return void
     */
    public function test_demo_restore_requires_capability_and_keeps_credentials_out_of_status(): void
    {
        $id = '12345678-1234-4234-8234-123456789abc';
        $supported = false;
        Http::fake(function (Request $request) use ($id, &$supported) {
            if (str_ends_with($request->url(), '/v1/worker')) {
                return Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'demo_restore_supported' => $supported]);
            }

            return Http::response(['operation_id' => $id, 'site_slug' => 'demo', 'state' => 'queued',
                'phase' => 'queued', 'error' => null, 'password' => 'unexpected-secret']);
        });
        $worker = new AerisWorker('https://worker.example.test', str_repeat('a', 32));
        $create = ['environment' => 'development'];
        $source = ['site_slug' => 'source', 'environment' => 'development'];
        $options = ['lifetime_seconds' => 3600, 'reset_tables' => []];
        $administrator = ['username' => 'demo', 'email' => 'demo@example.test', 'password' => 'private-password'];
        try {
            $worker->startDemoRestore('demo', $id, 100, str_repeat('a', 64), $create, $source, $options, $administrator);
            $this->fail('A worker without demo restore support must be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertNotEmpty($exception->getMessage());
        }
        Http::assertSentCount(1);
        $supported = true;
        $status = $worker->startDemoRestore('demo', $id, 100, str_repeat('a', 64), $create, $source, $options, $administrator);
        $this->assertSame('queued', $status['state']);
        $this->assertArrayNotHasKey('password', $status);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/demo-restores')
            && $request['restore']['operation_id'] === $id && $request['administrator']['password'] === 'private-password');
    }

    /**
     * Ambiguous demo submission failures must not replay administrator credentials.
     *
     * @return void
     */
    public function test_demo_restore_connection_failure_is_not_retried(): void
    {
        $attempts = 0;
        Http::fake(function (Request $request) use (&$attempts) {
            if (str_ends_with($request->url(), '/v1/worker')) {
                return Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'demo_restore_supported' => true]);
            }
            $attempts++;
            throw new ConnectionException('private request details');
        });
        $worker = new AerisWorker('https://worker.example.test', str_repeat('a', 32));
        try {
            $worker->startDemoRestore('demo', '12345678-1234-4234-8234-123456789abc', 100, str_repeat('a', 64),
                ['environment' => 'development'], ['site_slug' => 'source', 'environment' => 'development'],
                ['lifetime_seconds' => 3600, 'reset_tables' => []],
                ['username' => 'demo', 'email' => 'demo@example.test', 'password' => 'private-password']);
            $this->fail('Expected an ambiguous connection failure.');
        } catch (RuntimeException $exception) {
            $this->assertStringNotContainsString('private', $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }
        $this->assertSame(1, $attempts);
    }

    /**
     * Preserve validated demo deadlines and reject incomplete worker metadata.
     *
     * @return void
     */
    public function test_worker_demo_deadlines_are_validated_and_preserved(): void
    {
        $site = ['application' => 'meros', 'slug' => 'demo', 'title' => 'Demo', 'port' => 8080, 'url' => 'https://demo.example.test', 'status' => 'ready',
            'is_demo' => true, 'demo_provision_by' => '2026-12-07T17:00:00Z', 'demo_expires_at' => '2026-12-07T18:00:00.123456789Z'];
        Http::fake(function () use (&$site) {
            return Http::response($site);
        });
        $worker = new AerisWorker('https://worker.example.test', str_repeat('a', 32));
        $this->assertSame($site['demo_expires_at'], $worker->getSite('demo')['demo_expires_at']);
        foreach ([
            ['is_demo' => true, 'demo_provision_by' => '2026-02-31T17:00:00Z'],
            ['is_demo' => false, 'demo_provision_by' => '2026-12-07T17:00:00Z'],
            ['is_demo' => true, 'demo_provision_by' => null],
        ] as $invalid) {
            $site = array_merge($site, $invalid);
            try {
                $worker->getSite('demo');
                $this->fail('Invalid demo metadata must be rejected.');
            } catch (RuntimeException $exception) {
                $this->assertNotEmpty($exception->getMessage());
            }
        }
    }

    /**
     * A cancellation that must retain its fence requires an explicitly capable worker.
     *
     * @return void
     */
    public function test_retained_sync_cancellation_requires_worker_capability(): void
    {
        $id = '12345678-1234-4234-8234-123456789abc';
        $worker = new AerisWorker('https://worker.example.test', str_repeat('a', 32));
        $supported = false;
        Http::fake(function (Request $request) use ($id, &$supported) {
            if (str_ends_with($request->url(), '/v1/worker')) {
                return Http::response(['service' => 'aeris-worker', 'api_version' => '1',
                    'selective_sync_supported' => true, 'retained_sync_cancellation_supported' => $supported]);
            }

            return Http::response(['operation_id' => $id, 'state' => 'failed', 'error' => 'Inspect the destination.']);
        });
        try {
            $worker->cancelEnvironmentSync('root', $id, 'development', 'staging', retainFence: true);
            $this->fail('A legacy worker must not receive retained cancellation.');
        } catch (RuntimeException $exception) {
            $this->assertNotEmpty($exception->getMessage());
        }
        Http::assertSentCount(1);

        $supported = true;
        $this->assertSame(['operation_id' => $id, 'state' => 'failed', 'error' => 'Inspect the destination.'],
            $worker->cancelEnvironmentSync('root', $id, 'development', 'staging', retainFence: true));
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/cancel')
            && $request['retain_fence'] === true && $request['source'] === 'development' && $request['destination'] === 'staging');
    }

    /**
     * Native sync status must include a valid state and explicit error.
     *
     * @return void
     */
    public function test_native_sync_status_rejects_missing_error(): void
    {
        $id = '12345678-1234-4234-8234-123456789abc';
        Http::fake(fn () => Http::response(['operation_id' => $id, 'state' => 'succeeded']));
        $worker = new AerisWorker('https://worker.example.test', str_repeat('a', 32));

        $this->expectException(RuntimeException::class);
        $worker->environmentSyncStatus('root', $id);
    }

    public function test_distributed_sync_transport_validates_worker_identity_and_receipts(): void
    {
        $id = '12345678-1234-4234-8234-123456789abc';
        $fence = ['operation_id' => $id, 'role' => 'source', 'source' => 'staging', 'destination' => 'production',
            'source_slug' => 'stage', 'destination_slug' => 'production', 'selection' => ['theme' => true]];
        Http::fake(function (Request $request) use ($id) {
            if (str_ends_with($request->url(), '/fence')) {
                return Http::response(['operation_id' => $id, 'state' => 'held', 'safety_backup_id' => '', 'safety_backup_missing' => false]);
            }

            return Http::response(['operation_id' => $id, 'state' => 'running', 'phase' => 'exported', 'size' => 42,
                'sha256' => str_repeat('a', 64), 'error' => null, 'cancel_requested' => false, 'resolved' => false]);
        });
        $worker = new AerisWorker('https://worker.example.test', str_repeat('a', 32));
        $this->assertSame('held', $worker->distributedSyncFence('stage', $fence, 'fence')['state']);
        $this->assertSame(42, $worker->distributedSyncProgress('stage', $fence, 'status')['size']);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/fence')
            && $request['operation_id'] === $id && $request['source_slug'] === 'stage');
    }

    public function test_distributed_sync_transport_rejects_unconfirmed_bundle_receipts(): void
    {
        $id = '12345678-1234-4234-8234-123456789abc';
        $fence = ['operation_id' => $id, 'role' => 'source', 'source' => 'staging', 'destination' => 'production',
            'source_slug' => 'stage', 'destination_slug' => 'production', 'selection' => ['theme' => true]];
        Http::fake(['worker.example.test/*' => Http::response(['operation_id' => $id, 'state' => 'running',
            'phase' => 'exported', 'size' => 0, 'error' => null, 'cancel_requested' => false, 'resolved' => false])]);
        $this->expectException(RuntimeException::class);
        (new AerisWorker('https://worker.example.test', str_repeat('a', 32)))->distributedSyncProgress('stage', $fence, 'status');
    }

    public function test_theme_seed_transport_requires_both_capabilities_and_uses_seed_export(): void
    {
        $id = '12345678-1234-4234-8234-123456789abc';
        $fence = ['operation_id' => $id, 'role' => 'source', 'source' => 'staging', 'destination' => 'production',
            'source_slug' => 'stage', 'destination_slug' => 'production', 'selection' => ['theme' => true]];
        $supported = false;
        Http::fake(function (Request $request) use (&$supported, $id) {
            if (str_ends_with($request->url(), '/v1/worker')) {
                return Http::response(['service' => 'aeris-worker', 'api_version' => '1',
                    'distributed_sync_supported' => true, 'theme_seed_supported' => $supported]);
            }

            return Http::response(['operation_id' => $id, 'state' => 'running', 'phase' => 'exported', 'size' => 42,
                'sha256' => str_repeat('a', 64), 'error' => null, 'cancel_requested' => false, 'resolved' => false]);
        });
        $worker = new AerisWorker('https://worker.example.test', str_repeat('a', 32));
        try {
            $worker->checkThemeSeedSupport();
            $this->fail('A worker without seed support must be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertNotEmpty($exception->getMessage());
        }
        $supported = true;
        $worker->checkThemeSeedSupport();
        $this->assertSame('exported', $worker->distributedSyncProgress('stage', $fence, 'seed-export')['phase']);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/distributed-sync/seed-export')
            && $request['operation_id'] === $id && $request['selection']['theme'] === true);
    }

    public function test_distributed_sync_transfers_only_after_private_staging_integrity_check(): void
    {
        $id = '12345678-1234-4234-8234-123456789abc';
        $body = 'selected bundle';
        Http::fake(function (Request $request, array $options) use ($id, $body) {
            if ($request->method() === 'GET') {
                fwrite($options['sink'], $body);

                return Http::response('', 200);
            }
            $request->toPsrRequest()->getBody()->close();

            return Http::response(['operation_id' => $id, 'state' => 'running', 'phase' => 'received',
                'size' => strlen($body), 'sha256' => hash('sha256', $body), 'resolved' => false, 'cancel_requested' => false]);
        });
        $worker = new AerisWorker('https://worker.example.test', str_repeat('a', 32));
        $checks = 0;
        $result = app(SiteBackups::class)->transferDistributedSync($worker, $worker, 'stage', 'production', $id, strlen($body), hash('sha256', $body),
            function () use (&$checks): void {
                $checks++;
            });
        $this->assertSame('received', $result['phase']);
        $this->assertGreaterThanOrEqual(4, $checks);
        Http::assertSent(fn (Request $request) => $request->method() === 'PUT'
            && $request->hasHeader('X-Backup-SHA256', hash('sha256', $body)));

        Http::fake(function (Request $request, array $options) {
            fwrite($options['sink'], 'corrupt');

            return Http::response('', 200);
        });
        try {
            app(SiteBackups::class)->transferDistributedSync($worker, $worker, 'stage', 'production', $id, strlen($body), hash('sha256', $body), fn () => null);
            $this->fail('Corrupt bundle was accepted.');
        } catch (RuntimeException) {
            Http::assertNotSent(fn (Request $request) => $request->method() === 'PUT');
        }
    }

    public function test_theme_seed_transfer_verifies_bytes_before_restore_upload_and_checks_progress(): void
    {
        $id = '12345678-1234-4234-8234-123456789abc';
        $body = 'theme seed';
        Http::fake(function (Request $request, array $options) use ($id, $body) {
            if ($request->method() === 'GET') {
                fwrite($options['sink'], $body);

                return Http::response('', 200);
            }
            $options['progress']();
            $request->toPsrRequest()->getBody()->close();

            return Http::response(['operation_id' => $id, 'size' => strlen($body), 'sha256' => hash('sha256', $body)]);
        });
        $worker = new AerisWorker('https://worker.example.test', str_repeat('a', 32));
        $checks = 0;
        app(SiteBackups::class)->transferThemeSeed($worker, $worker, 'stage', $id, strlen($body), hash('sha256', $body),
            function () use (&$checks): void {
                $checks++;
            });
        $this->assertGreaterThanOrEqual(5, $checks);
        Http::assertSent(fn (Request $request) => $request->method() === 'PUT'
            && str_ends_with($request->url(), '/v1/restores/'.$id.'/bundle')
            && $request->hasHeader('X-Backup-SHA256', hash('sha256', $body)));

        Http::fake(function (Request $request, array $options) {
            fwrite($options['sink'], 'corrupt');

            return Http::response('', 200);
        });
        try {
            app(SiteBackups::class)->transferThemeSeed($worker, $worker, 'stage', $id, strlen($body), hash('sha256', $body), fn () => null);
            $this->fail('Corrupt seed was accepted.');
        } catch (RuntimeException) {
            Http::assertNotSent(fn (Request $request) => $request->method() === 'PUT');
        }
    }

    public function test_closed_upload_stream_does_not_hide_the_worker_failure(): void
    {
        $id = '12345678-1234-4234-8234-123456789abc';
        $body = 'theme seed';
        Http::fake(function (Request $request, array $options) use ($body) {
            if ($request->method() === 'GET') {
                fwrite($options['sink'], $body);

                return Http::response('', 200);
            }
            $request->toPsrRequest()->getBody()->close();

            return Http::response([], 503);
        });
        $worker = new AerisWorker('https://worker.example.test', str_repeat('a', 32));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(config('aeris-copy.messages.workers.transport.the-worker-operation-failed-inspect-the-worker'));
        app(SiteBackups::class)->transferThemeSeed($worker, $worker, 'stage', $id, strlen($body), hash('sha256', $body), fn () => null);
    }

    public function test_theme_seed_cancellation_requires_a_valid_worker_receipt(): void
    {
        $id = '12345678-1234-4234-8234-123456789abc';
        $active = true;
        Http::fake(function (Request $request) use ($id, &$active) {
            $this->assertSame($id, $request['operation_id']);
            $this->assertSame(42, $request['size']);
            $this->assertSame(str_repeat('a', 64), $request['sha256']);

            return Http::response(['operation_id' => $id, 'active' => $active]);
        });
        $worker = new AerisWorker('https://worker.example.test', str_repeat('a', 32));
        $this->assertTrue($worker->cancelThemeSeedUpload($id, 42, str_repeat('a', 64)));
        $active = false;
        $this->assertFalse($worker->cancelThemeSeedUpload($id, 42, str_repeat('a', 64)));
        $active = 'false';
        $this->expectException(RuntimeException::class);
        $worker->cancelThemeSeedUpload($id, 42, str_repeat('a', 64));
    }
}
