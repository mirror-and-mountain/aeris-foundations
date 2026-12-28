<?php

namespace Tests\Feature;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Users\Models\User;
use MM\Aeris\Workers\Exceptions\WorkerBundleFailure;
use MM\Aeris\Workers\Jobs\BuildWorkerBundle;
use MM\Aeris\Workers\Models\WorkerBundleBuild;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Services\WorkerBundle;
use MM\Aeris\Workers\Services\WorkerBundleArchive;
use MM\Aeris\Workers\Services\WorkerCertificates;
use MM\Aeris\Workers\Services\WorkerPrivateFiles;
use PharData;
use RuntimeException;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class WorkerBundleTest extends TestCase
{
    use RefreshDatabase;
    use UsesPortalAuthentication;

    private array $data = ['name' => 'Bundled', 'url' => 'https://worker.example.test:8443', 'version' => 'v1.2.3-rc.1', 'os' => 'linux', 'arch' => 'arm64'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->signInManager();
        config(['services.aeris_worker.local_portal_enabled' => true]);
        config(['queue.connections.database' => ['driver' => 'database', 'retry_after' => 1200]]);
        Queue::fake();
        $this->withSession(['auth.password_confirmed_at' => time()]);
    }

    private function fixtureBuilder(
        bool $symlink = false,
        bool $supportsSizing = true,
        bool $supportsCloudflared = true,
        bool $supportsCapacityPolicy = true,
        bool $supportsRuntimeDefault = true,
    ): WorkerBundle {
        return new class($symlink, $supportsSizing, $supportsCloudflared, $supportsCapacityPolicy, $supportsRuntimeDefault) extends WorkerBundle
        {
            public function __construct(private bool $symlink, private bool $supportsSizing, private bool $supportsCloudflared, private bool $supportsCapacityPolicy, private bool $supportsRuntimeDefault) {}

            protected function compile(string $source, WorkerPrivateFiles $files, array $data): void
            {
                mkdir($source.'/deploy/bundle', 0700, true);
                mkdir($source.'/deploy/shared', 0700);
                mkdir($source.'/deploy/apps/meros', 0700, true);
                mkdir($source.'/internal/cli', 0700, true);
                file_put_contents($source.'/internal/cli/install.go', implode('; ', array_filter([
                    'const bundleUnattendedInstallVersion = 1',
                    $this->supportsSizing ? 'const bundleResourceSizingVersion = 1' : null,
                    $this->supportsCapacityPolicy ? 'const bundleCapacityPolicyVersion = 1' : null,
                    $this->supportsRuntimeDefault ? 'const bundleRuntimeDefaultVersion = 1' : null,
                    $this->supportsCloudflared ? 'CloudflaredRequired bool `json:"cloudflared_required,omitempty"`; if bundle.CloudflaredRequired && !connectors.Available()' : null,
                ])));
                file_put_contents($source.'/deploy/bundle/install.sh', "#!/bin/sh\nexit 0\n");
                file_put_contents($source.'/deploy/bundle/install-cloudflared.sh', "#!/bin/sh\nexit 0\n");
                file_put_contents($source.'/deploy/shared/compose.yaml', "services: {}\n");
                file_put_contents($source.'/deploy/apps/meros/Dockerfile', "FROM base AS runtime\n");
                if ($this->symlink) {
                    symlink($source.'/deploy/bundle/install.sh', $source.'/deploy/apps/meros/unsafe');
                }
                $files->write('aeris', 'fixture binary', 0700);
            }
        };
    }

    /**
     * Embed calculated defaults and customization guidance only for compatible workers.
     *
     * @return void
     */
    public function test_host_resources_create_a_reviewable_sizing_bundle(): void
    {
        $this->get('/workers/bundle')->assertOk()->assertSee('Container host CPU cores')
            ->assertSee('Estimated number of identical running environments');
        $this->post('/workers/bundle', $this->data + ['host_cpu_cores' => 4])->assertSessionHasErrors('host_memory_mb');
        $this->post('/workers/bundle', $this->data + ['host_cpu_cores' => 4, 'host_memory_mb' => 8192])->assertRedirect();
        $build = WorkerBundleBuild::firstOrFail();
        $this->assertSame(['cpu_millis' => 3600, 'memory_mb' => 7373], $build->parameters['resource_defaults']);
        (new BuildWorkerBundle($build->id))->handle($this->fixtureBuilder(), app(WorkerBundleArchive::class));
        $response = $this->post('/workers/bundle/'.$build->id.'/download')->assertOk();
        $files = new WorkerPrivateFiles;
        try {
            $archive = $files->write('download.tar.gz', $response->streamedContent());
            $tar = new PharData($archive);
            $metadata = json_decode($tar['bundle.json']->getContent(), true);
            $this->assertSame($build->parameters['resource_defaults'], $metadata['resources']);
            $this->assertArrayNotHasKey('size_presets', $metadata);
            $this->assertStringContainsString('Infrastructure', $tar['RESOURCE-SIZING.txt']->getContent());
            $this->assertStringNotContainsString('--max-sites', $tar['RESOURCE-SIZING.txt']->getContent());
        } finally {
            $files->clean();
        }
    }

    /**
     * Do not package defaults for a worker version that cannot consume them.
     *
     * @return void
     */
    public function test_sizing_bundle_rejects_an_older_worker_version(): void
    {
        $builder = new class extends WorkerBundle
        {
            protected function compile(string $source, WorkerPrivateFiles $files, array $data): void {}
        };
        $files = new WorkerPrivateFiles;
        try {
            $this->expectException(WorkerBundleFailure::class);
            $this->expectExceptionMessage('does not support bundle resource defaults');
            $builder->build($this->data + ['resource_defaults' => ['cpu_millis' => 3600, 'memory_mb' => 7373]], $files);
        } finally {
            $files->clean();
        }
    }

    /**
     * Only package capacity limits when the selected installer supports them.
     *
     * @return void
     */
    public function test_bundle_capacity_policies_require_a_compatible_worker_version(): void
    {
        $resources = ['cpu_millis' => 3600, 'memory_mb' => 7373, 'max_environments' => 4,
            'environment_type_limits' => ['development' => 2], 'hosting_size_policy' => (object) []];
        $files = new WorkerPrivateFiles;
        try {
            $result = $this->fixtureBuilder()->build($this->data + ['resource_defaults' => $resources], $files);
            $tar = new PharData($result['archive']);
            $metadata = json_decode($tar['bundle.json']->getContent(), flags: JSON_THROW_ON_ERROR);
            $this->assertSame(4, $metadata->resources->max_environments);
            $this->assertSame(2, $metadata->resources->environment_type_limits->development);
            $this->assertSame([], get_object_vars($metadata->resources->hosting_size_policy));
        } finally {
            $files->clean();
        }

        $files = new WorkerPrivateFiles;
        try {
            $this->expectException(WorkerBundleFailure::class);
            $this->expectExceptionMessage('does not support bundle capacity policies');
            $this->fixtureBuilder(supportsCapacityPolicy: false)->build($this->data + ['resource_defaults' => $resources], $files);
        } finally {
            $files->clean();
        }
    }

    /**
     * Keep older worker bundles compatible without fabricating sizing support.
     *
     * @return void
     */
    public function test_older_bundle_without_host_estimates_remains_compatible(): void
    {
        $files = new WorkerPrivateFiles;
        try {
            $result = $this->fixtureBuilder(supportsSizing: false)->build($this->data, $files);
            $tar = new PharData($result['archive']);
            $metadata = json_decode($tar['bundle.json']->getContent(), true);
            $this->assertArrayNotHasKey('size_presets', $metadata);
            $this->assertFalse(isset($tar['RESOURCE-SIZING.txt']));
        } finally {
            $files->clean();
        }
    }

    public function test_bundle_generation_rejects_worker_releases_without_cloudflared_enforcement(): void
    {
        $files = new WorkerPrivateFiles;
        try {
            $this->expectException(WorkerBundleFailure::class);
            $this->expectExceptionMessage('does not enforce the required cloudflared installation');
            $this->fixtureBuilder(supportsSizing: false, supportsCloudflared: false)->build($this->data, $files);
        } finally {
            $files->clean();
        }
    }

    /**
     * Keep manual bundles working, but refuse unattended provisioning bundles from interactive-only installers.
     *
     * @return void
     */
    public function test_provisioning_bundles_require_unattended_installer_support(): void
    {
        $builder = new class extends WorkerBundle
        {
            protected function compile(string $source, WorkerPrivateFiles $files, array $data): void
            {
                mkdir($source.'/deploy/bundle', 0700, true);
                mkdir($source.'/deploy/shared', 0700);
                mkdir($source.'/deploy/apps/meros', 0700, true);
                mkdir($source.'/internal/cli', 0700, true);
                file_put_contents($source.'/internal/cli/install.go', 'const bundleResourceSizingVersion = 1; const bundleCapacityPolicyVersion = 1; CloudflaredRequired bool `json:"cloudflared_required,omitempty"`; if bundle.CloudflaredRequired && !connectors.Available()');
                file_put_contents($source.'/deploy/bundle/install.sh', "#!/bin/sh\nexit 0\n");
                file_put_contents($source.'/deploy/bundle/install-cloudflared.sh', "#!/bin/sh\nexit 0\n");
                file_put_contents($source.'/deploy/shared/compose.yaml', "services: {}\n");
                file_put_contents($source.'/deploy/apps/meros/Dockerfile', "FROM base AS runtime\n");
                $files->write('aeris', 'fixture binary', 0700);
            }
        };
        $files = new WorkerPrivateFiles;
        try {
            $this->assertNotEmpty($builder->build($this->data, $files)['archive']);
        } finally {
            $files->clean();
        }
        $files = new WorkerPrivateFiles;
        try {
            $this->expectException(WorkerBundleFailure::class);
            $this->expectExceptionMessage('does not support unattended provisioning');
            $builder->build($this->data + ['unattended' => true], $files);
        } finally {
            $files->clean();
        }
    }

    public function test_provisioning_bundle_applies_snapshotted_runtime_default_only_when_supported(): void
    {
        $selection = [
            'runtime_version' => 'v2.3.4',
            'runtime_reference' => 'ghcr.io/mirror-and-mountain/aeris-worker-release@sha256:'.str_repeat('a', 64),
        ];
        $files = new WorkerPrivateFiles;
        try {
            $result = $this->fixtureBuilder()->build($this->data + $selection, $files);
            $tar = new PharData($result['archive']);
            $metadata = json_decode($tar['bundle.json']->getContent(), true);
            $this->assertSame($selection['runtime_version'], $metadata['runtime_version']);
            $this->assertSame($selection['runtime_reference'], $metadata['runtime_reference']);
        } finally {
            $files->clean();
        }

        $files = new WorkerPrivateFiles;
        try {
            $this->expectException(WorkerBundleFailure::class);
            $this->expectExceptionMessage('does not support provisioning runtime defaults');
            $this->fixtureBuilder(supportsRuntimeDefault: false)->build($this->data + $selection, $files);
        } finally {
            $files->clean();
        }
    }

    public function test_bundle_download_registers_encrypted_identity_and_contains_only_worker_secrets(): void
    {
        $this->app->instance(WorkerBundle::class, $this->fixtureBuilder());
        $this->post('/workers/bundle', $this->data)->assertRedirect();
        $build = WorkerBundleBuild::firstOrFail();
        Queue::assertPushed(BuildWorkerBundle::class);
        $this->assertDatabaseCount('worker_connections', 0);
        (new BuildWorkerBundle($build->id))->handle($this->fixtureBuilder(), app(WorkerBundleArchive::class));
        $this->get('/workers/bundle/'.$build->id)->assertOk()->assertSee('Ready')
            ->assertSee('Your download has been requested.');
        $response = $this->post('/workers/bundle/'.$build->id.'/download')->assertOk()->assertDownload('aeris-worker-v1.2.3-rc.1-linux-arm64.tar.gz');
        $this->post('/workers/bundle/'.$build->id.'/download')
            ->assertRedirect('/workers/bundle/'.$build->id)->assertSessionHasErrors('bundle');
        $this->get('/workers/bundle/'.$build->id)->assertOk()
            ->assertSee('This bundle is no longer available to download.');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $worker = WorkerConnection::firstOrFail();
        $this->assertSame('linux/arm64', $worker->bundle_platform);
        $this->assertSame($this->data['version'], $worker->source_version);
        $this->assertEqualsWithDelta(now()->addDays(825)->timestamp, $worker->tls_expires_at->timestamp, 5);
        $identity = $worker->tls_identity;
        $this->assertArrayNotHasKey('tls_identity', $worker->toArray());
        $stored = DB::table('worker_connections')->value('tls_identity');
        $this->assertStringNotContainsString($identity['client_key'], $stored);
        $files = new WorkerPrivateFiles;
        try {
            $archive = $files->write('download.tar.gz', $response->streamedContent());
            $tar = new PharData($archive);
            $this->assertSame('fixture binary', $tar['aeris']->getContent());
            $this->assertSame(0700, $tar['aeris']->getPerms() & 0777);
            $this->assertSame(0700, $tar['install.sh']->getPerms() & 0777);
            $this->assertSame(0700, $tar['install-cloudflared.sh']->getPerms() & 0777);
            $this->assertSame(0600, $tar['credentials/worker.key']->getPerms() & 0777);
            $this->assertSame(['listen' => '0.0.0.0:8443', 'version' => $this->data['version'], 'cloudflared_required' => true], json_decode($tar['bundle.json']->getContent(), true));
            $this->assertTrue(isset($tar['RESOURCE-SIZING.txt']));
            $this->assertTrue(isset($tar['deploy/shared/compose.yaml']));
            $this->assertTrue(isset($tar['deploy/apps/meros/Dockerfile']));
            $this->assertSame($worker->token, $tar['credentials/token']->getContent());
            $this->assertSame($identity['ca_cert'], $tar['credentials/ca.crt']->getContent());
            $this->assertSame(1, openssl_x509_verify($tar['credentials/worker.crt']->getContent(), openssl_pkey_get_public($identity['ca_cert'])));
            $server = openssl_x509_parse($tar['credentials/worker.crt']->getContent());
            $this->assertSame('DNS:worker.example.test', $server['extensions']['subjectAltName']);
            $this->assertStringContainsString('TLS Web Server Authentication', $server['extensions']['extendedKeyUsage']);
            $this->assertStringContainsString('TLS Web Client Authentication', openssl_x509_parse($identity['client_cert'])['extensions']['extendedKeyUsage']);
            $this->assertStringNotContainsString($identity['client_key'], gzdecode(file_get_contents($archive)));
            $this->assertFalse(isset($tar['credentials/ca.key']));
            $this->assertFalse(isset($tar['credentials/portal.key']));
            $this->assertCount(1, glob(storage_path('app/private/worker-bundles/*')));
        } finally {
            $files->clean();
        }
        Http::fake(function ($request, $options) use ($identity) {
            $this->assertSame($identity['ca_cert'], file_get_contents($options['verify']));
            $this->assertSame($identity['client_key'], file_get_contents($options['ssl_key']));

            return Http::response(['service' => 'aeris-worker', 'api_version' => '1']);
        });
        $this->post('/workers/'.$worker->id.'/check')->assertSessionHas('status', 'Worker connection verified.');
        $this->assertSame([], glob(storage_path('app/private/worker-bundles/*')));
        $this->put('/workers/'.$worker->id, ['name' => 'Bundled', 'url' => 'https://changed.test:8443', 'password' => str_repeat('x', 32)])->assertSessionHasErrors('url');
    }

    /**
     * Advertise the full byte length of a large, single-use download.
     *
     * @return void
     */
    public function test_large_bundle_download_advertises_the_exact_streamed_length(): void
    {
        $build = WorkerBundleBuild::create([
            'portal_user_id' => auth('web')->id(), 'parameters' => $this->data,
            'expires_at' => now()->addHour(), 'state' => 'ready',
        ]);
        $files = new WorkerPrivateFiles;
        $archives = app(WorkerBundleArchive::class);
        try {
            $contents = random_bytes(9 * 1024 * 1024);
            $hash = hash('sha256', $contents);
            $archives->store($build->id, $files->write('large.tar.gz', $contents));
            unset($contents);

            $response = $this->post('/workers/bundle/'.$build->id.'/download')->assertOk()
                ->assertHeader('Content-Length', (string) (9 * 1024 * 1024));
            $this->assertSame($hash, hash('sha256', $response->streamedContent()));
            $this->assertSame('consumed', $build->fresh()->state);
            $this->post('/workers/bundle/'.$build->id.'/download')
                ->assertRedirect('/workers/bundle/'.$build->id)->assertSessionHasErrors('bundle');
        } finally {
            $archives->delete($build->id);
            $files->clean();
        }
    }

    public function test_build_failure_and_unsafe_source_leave_no_worker_or_private_files(): void
    {
        foreach ([true, false] as $unsafe) {
            $builder = $unsafe ? $this->fixtureBuilder(true) : new class extends WorkerBundle
            {
                protected function compile(string $source, WorkerPrivateFiles $files, array $data): void
                {
                    $files->write('partial', 'private');
                    throw new RuntimeException('secret diagnostic');
                }
            };
            $this->app->instance(WorkerBundle::class, $builder);
            $this->post('/workers/bundle', $this->data)->assertRedirect();
            $build = WorkerBundleBuild::where('state', 'queued')->firstOrFail();
            (new BuildWorkerBundle($build->id))->handle($builder, app(WorkerBundleArchive::class));
            $this->assertSame('failed', $build->fresh()->state);
            $this->assertDatabaseCount('worker_connections', 0);
            $this->assertSame([], glob(storage_path('app/private/worker-bundles/*')));
            $this->assertStringNotContainsString('secret diagnostic', $build->fresh()->error);
        }
    }

    public function test_invalid_tag_and_endpoint_are_rejected_before_building(): void
    {
        $this->assertFalse(WorkerBundle::validVersion('v1.2.3;touch injected'));
        $this->assertFalse(WorkerBundle::validVersion('--upload-pack=evil'));
        $this->assertFalse(WorkerBundle::validVersion('refs/heads/main'));
        $this->assertFalse(WorkerBundle::validEndpoint('https://worker.test/v1'));
        $this->assertFalse(WorkerBundle::validEndpoint('http://127.0.0.1:8443'));
        $builder = \Mockery::mock(WorkerBundle::class);
        $builder->shouldNotReceive('build');
        $this->app->instance(WorkerBundle::class, $builder);
        $this->post('/workers/bundle', array_replace($this->data, ['version' => 'v1.2.3;touch injected', 'url' => 'https://user:pass@worker.test']))->assertSessionHasErrors(['version', 'url']);
        $this->assertDatabaseCount('worker_connections', 0);
    }

    public function test_ipv4_and_ipv6_certificates_have_ip_sans_and_independent_cas(): void
    {
        $files = new WorkerPrivateFiles;
        try {
            $first = (new WorkerCertificates)->generate('127.0.0.1', $files);
            $second = (new WorkerCertificates)->generate('[::1]', $files);
            $this->assertSame('IP Address:127.0.0.1', openssl_x509_parse($first['server_cert'])['extensions']['subjectAltName']);
            $this->assertSame('IP Address:0:0:0:0:0:0:0:1', openssl_x509_parse($second['server_cert'])['extensions']['subjectAltName']);
            $this->assertNotSame($first['ca_cert'], $second['ca_cert']);
            $this->assertSame(0, openssl_x509_verify($first['server_cert'], openssl_pkey_get_public($second['ca_cert'])));
        } finally {
            $files->clean();
        }
    }

    public function test_bundle_routes_require_authorized_management_password_and_mfa(): void
    {
        $this->get('/workers/bundle')->assertOk()->assertHeader('Pragma', 'no-cache');
        session()->forget('auth.password_confirmed_at');
        $this->get('/workers/bundle')->assertRedirect('/confirm-password');
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->requireManagementMfa(true);
        $this->get('/workers/bundle')->assertRedirect('/security');
        $this->requireManagementMfa(false);
        $manager = auth('web')->user();
        $manager->role = PortalRole::ViewOnly;
        $manager->save();
        $this->post('/workers/bundle', $this->data)->assertForbidden();
        $this->assertDatabaseCount('worker_connections', 0);
    }

    public function test_cleanup_removes_read_only_go_cache_directories_without_following_symlinks(): void
    {
        $files = new WorkerPrivateFiles;
        $external = new WorkerPrivateFiles;
        try {
            mkdir($files->path.'/go-mod');
            $files->write('go-mod/module', 'cache');
            chmod($files->path.'/go-mod', 0555);
            $external->write('preserved', 'private');
            symlink($external->path, $files->path.'/external');
            $files->clean();
            $this->assertDirectoryDoesNotExist($files->path);
            $this->assertFileExists($external->path.'/preserved');
            $this->assertSame(0700, fileperms($external->path) & 0777);
        } finally {
            $files->clean();
            $external->clean();
        }
    }

    public function test_queue_configuration_refuses_inline_builds(): void
    {
        config(['aeris.worker_bundle_queue_connection' => 'sync', 'queue.connections.sync.driver' => 'sync']);
        $this->post('/workers/bundle', $this->data)->assertSessionHasErrors('bundle');
        Queue::assertNothingPushed();
        $this->assertDatabaseCount('worker_bundle_builds', 0);
        config(['aeris.worker_bundle_queue_connection' => 'database', 'queue.connections.database.retry_after' => 90]);
        $this->post('/workers/bundle', $this->data)->assertSessionHasErrors('bundle');
        $this->assertDatabaseCount('worker_bundle_builds', 0);
    }

    public function test_failures_are_reported_without_original_secret_diagnostics(): void
    {
        $reported = [];
        $this->app->make(ExceptionHandler::class)->reportable(function (WorkerBundleFailure $exception) use (&$reported) {
            $reported[] = $exception->getMessage();

            return false;
        });
        $this->post('/workers/bundle', $this->data)->assertRedirect();
        $build = WorkerBundleBuild::firstOrFail();
        $builder = new class extends WorkerBundle
        {
            public function build(array $data, WorkerPrivateFiles $files): array
            {
                throw new RuntimeException('secret-token private-key');
            }
        };
        (new BuildWorkerBundle($build->id))->handle($builder, app(WorkerBundleArchive::class));
        $this->assertCount(1, $reported);
        $this->assertStringContainsString('RuntimeException', $reported[0]);
        $this->assertStringNotContainsString('secret-token', $reported[0]);
        $this->assertSame($reported[0], $build->fresh()->error);
        $this->assertDatabaseCount('worker_connections', 0);
    }

    public function test_expired_downloads_and_killed_job_workspaces_are_removed(): void
    {
        $this->post('/workers/bundle', $this->data)->assertRedirect();
        $build = WorkerBundleBuild::firstOrFail();
        (new BuildWorkerBundle($build->id))->handle($this->fixtureBuilder(), app(WorkerBundleArchive::class));
        $path = storage_path('app/private/worker-bundle-downloads/'.$build->id.'.enc');
        $this->assertFileExists($path);
        $this->assertStringNotContainsString(WorkerConnection::firstOrFail()->token, file_get_contents($path));
        $this->assertSame(0600, fileperms($path) & 0777);
        $build->update(['expires_at' => now()->subMinute()]);
        $this->post('/workers/bundle/'.$build->id.'/download')
            ->assertRedirect('/workers/bundle/'.$build->id)->assertSessionHasErrors('bundle');
        $files = new WorkerPrivateFiles;
        $files->write('stale-key', 'secret');
        touch($files->path, now()->subHours(3)->timestamp);
        $this->artisan('aeris:worker-bundles-clean')->assertSuccessful();
        $this->assertFileDoesNotExist($path);
        $this->assertDirectoryDoesNotExist($files->path);
        $this->assertSame('expired', $build->fresh()->state);
        $this->assertDatabaseCount('worker_connections', 1);
    }

    public function test_only_requesting_operator_can_poll_or_claim_and_corrupt_results_fail_closed(): void
    {
        $this->post('/workers/bundle', $this->data)->assertRedirect();
        $build = WorkerBundleBuild::firstOrFail();
        (new BuildWorkerBundle($build->id))->handle($this->fixtureBuilder(), app(WorkerBundleArchive::class));
        $original = auth('web')->user();
        $other = User::create(['name' => 'Other', 'email' => 'other@example.test', 'password' => 'example-password', 'role' => 'super_admin']);
        $this->actingAs($other, 'web');
        $this->get('/workers/bundle/'.$build->id)->assertNotFound();
        $this->post('/workers/bundle/'.$build->id.'/download')->assertNotFound();
        $this->actingAs($original, 'web');
        $path = storage_path('app/private/worker-bundle-downloads/'.$build->id.'.enc');
        file_put_contents($path, 'corrupted');
        $this->post('/workers/bundle/'.$build->id.'/download')
            ->assertRedirect('/workers/bundle/'.$build->id)
            ->assertSessionHasErrors(['bundle' => 'Private bundle unavailable. Remove the unused connection and rebuild.']);
        $this->get('/workers/bundle/'.$build->id)->assertOk()
            ->assertSee('Private bundle unavailable. Remove the unused connection and rebuild.');
        $this->assertFileDoesNotExist($path);
        $this->post('/workers/bundle/'.$build->id.'/download')
            ->assertRedirect('/workers/bundle/'.$build->id)->assertSessionHasErrors('bundle');
    }

    public function test_subprocess_diagnostics_are_actionable_bounded_and_never_echo_secrets(): void
    {
        $builder = new class extends WorkerBundle
        {
            public function execute(array $command, string $directory): void
            {
                $this->run($command, $directory);
            }
        };
        $files = new WorkerPrivateFiles;
        try {
            $builder->execute([PHP_BINARY, '-r', 'fwrite(STDERR, "secret-token private-key could not resolve host"); exit(3);'], $files->path);
            $this->fail('Expected build failure.');
        } catch (WorkerBundleFailure $exception) {
            $this->assertStringContainsString('exit 3', $exception->getMessage());
            $this->assertStringContainsString('outbound GitHub', $exception->getMessage());
            $this->assertStringNotContainsString('secret-token', $exception->getMessage());
            $this->assertStringNotContainsString('private-key', $exception->getMessage());
        } finally {
            $files->clean();
        }
    }

    public function test_build_budget_timeout_is_reported_without_process_arguments(): void
    {
        $builder = new class extends WorkerBundle
        {
            public function execute(string $directory): void
            {
                (new \ReflectionProperty(WorkerBundle::class, 'deadline'))->setValue($this, microtime(true) + 0.05);
                $this->run([PHP_BINARY, '-r', 'usleep(300000); /* secret-key */'], $directory);
            }
        };
        $files = new WorkerPrivateFiles;
        try {
            $builder->execute($files->path);
            $this->fail('Expected timeout.');
        } catch (WorkerBundleFailure $exception) {
            $this->assertStringContainsString('timed out', $exception->getMessage());
            $this->assertStringNotContainsString('secret-key', $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        } finally {
            $files->clean();
        }
    }
}
