<?php

namespace Tests\Feature;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use MM\Aeris\Backups\Jobs\RunSiteBackup;
use MM\Aeris\Backups\Models\SiteBackup;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Portal\Services\OperationTelemetry;
use MM\Aeris\Sites\Jobs\RunRuntimeUpgrade;
use MM\Aeris\Sites\Models\RuntimeUpgradeRun;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Models\SiteRecovery;
use MM\Aeris\Sites\Models\SiteSyncRun;
use MM\Aeris\Sites\Services\SiteEmergencyStop;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Services\AerisWorker;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class OperationTelemetryTest extends TestCase
{
    use RefreshDatabase;
    use UsesPortalAuthentication;

    private string $fixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixture = getcwd().'/tests/.operation-telemetry-'.getmypid();
        (new Filesystem)->ensureDirectoryExists($this->fixture.'/logs');
        $this->app->useStoragePath($this->fixture);
        config(['logging.channels.aeris-operations' => ['driver' => 'daily', 'path' => $this->fixture.'/logs/aeris-operations.log', 'days' => 14],
            'services.aeris_worker.local_portal_enabled' => true]);
        Log::forgetChannel('aeris-operations');
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
    }

    protected function tearDown(): void
    {
        Log::forgetChannel('aeris-operations');
        (new Filesystem)->deleteDirectory($this->fixture);
        parent::tearDown();
    }

    public function test_recorded_transitions_cancellation_and_query_update_failure_are_logged_without_error_text(): void
    {
        $site = Organization::create(['name' => 'Example organization', 'slug' => 'example-org'])->sites()->create(['application' => 'meros', 'slug' => 'example', 'title' => 'Example']);
        $backup = SiteBackup::create(['site_id' => $site->id, 'organization_id' => $site->organization_id, 'worker_site_slug' => 'example',
            'site_slug' => 'example', 'environment' => 'development']);
        $backup->update(['state' => 'running', 'phase' => 'packaging']);
        $backup->update(['state' => 'transferring', 'phase' => 'transferring']);
        $this->post("/organizations/{$site->organization_id}/sites/{$site->id}/backups/{$backup->id}/cancel-transfer", ['confirmation' => 'example'])
            ->assertRedirect()->assertSessionHasNoErrors();

        $sync = SiteSyncRun::create(['site_id' => $site->id, 'source' => 'development', 'destination' => 'staging']);
        $sync->update(['state' => 'running', 'phase' => 'synchronizing']);
        $sync->update(['state' => 'failed', 'phase' => 'failed', 'error' => 'synthetic-secret-error']);
        $recovery = SiteRecovery::create(['site_id' => $site->id, 'kind' => 'migration', 'environments' => [], 'routing' => []]);
        $recovery->update(['state' => 'running', 'phase' => 'backing_up']);
        $recovery->update(['state' => 'ready', 'phase' => 'complete']);
        $fresh = SiteRecovery::create(['site_id' => $site->id, 'kind' => 'fresh', 'environments' => [], 'routing' => []]);
        $fresh->update(['state' => 'running', 'phase' => 'awaiting_credentials']);
        $failedBackup = SiteBackup::create(['site_id' => $site->id, 'worker_site_slug' => 'example',
            'site_slug' => 'example', 'environment' => 'development']);
        (new RunSiteBackup($failedBackup->id))->failed(new \RuntimeException('synthetic-secret-exception'));

        $content = $this->operations();
        foreach (['"event":"requested"', '"event":"started"', '"phase":"packaging"', '"event":"cancellation_requested"',
            '"event":"failed"', '"event":"succeeded"', '"event":"monitoring_failed"', '"state":"unknown"',
            '"operation":"migration"', '"operation":"fresh"', '"phase":"awaiting_credentials"', '"operation":"sync"', '"site_id":"'.$site->id.'"', $backup->id] as $expected) {
            $this->assertStringContainsString($expected, $content);
        }
        $this->assertStringNotContainsString('synthetic-secret', $content);
        $this->get('/logs')->assertOk()->assertSee('Backup — Cancellation requested')
            ->assertSee('Site #'.$site->id)->assertDontSee('synthetic-secret');
    }

    public function test_provisioning_observations_are_logged_without_worker_error_details(): void
    {
        $site = Site::create(['application' => 'meros', 'slug' => 'example', 'title' => 'Example']);
        $environment = $site->environments()->create(['name' => 'development', 'worker_site_slug' => 'example',
            'worker_connection_id' => null, 'status' => 'provisioning', 'worker_claim_confirmed' => false]);
        $environment->update(['worker_claim_confirmed' => true]);
        $environment->update(['status' => 'failed', 'error' => 'synthetic-provisioning-secret']);
        $environment->update(['error' => 'synthetic-changed-secret']);
        $uncertain = $site->environments()->create(['name' => 'staging', 'worker_site_slug' => 'example-stage',
            'status' => 'provisioning', 'worker_claim_confirmed' => false]);
        $uncertain->update(['status' => 'failed']);
        $success = $site->environments()->create(['name' => 'production', 'worker_site_slug' => 'example-prod',
            'status' => 'provisioning', 'worker_claim_confirmed' => false]);
        $success->update(['worker_claim_confirmed' => true, 'status' => 'ready']);

        $content = $this->operations();
        $this->assertSame(3, substr_count($content, '"event":"requested","operation":"provisioning"'));
        $this->assertSame(1, substr_count($content, '"event":"started","operation":"provisioning"'));
        $this->assertSame(1, substr_count($content, '"event":"failed","operation":"provisioning"'));
        $this->assertSame(1, substr_count($content, '"event":"unconfirmed","operation":"provisioning"'));
        $this->assertSame(1, substr_count($content, '"event":"succeeded","operation":"provisioning"'));
        $this->assertStringNotContainsString('synthetic-', $content);
        $this->get('/logs')->assertOk()->assertSee('Environment provisioning — Failed')
            ->assertSee('Environment provisioning — Outcome unconfirmed')->assertDontSee('synthetic-');
    }

    /**
     * Record runtime upgrades and downgrades after commit and show versioned Simple entries.
     *
     * @param  string  $previous  Installed version.
     * @param  string  $target  Approved version.
     * @return void
     */
    #[TestWith(['v1.0.0-beta.3', 'v1.0.0-beta.4'])]
    #[TestWith(['v1.0.0-beta.4', 'v1.0.0-beta.3'])]
    public function test_runtime_changes_are_explicit_in_simple_logs(string $previous, string $target): void
    {
        $run = DB::transaction(function () use ($previous, $target): RuntimeUpgradeRun {
            $run = $this->runtimeChange($previous, $target);
            $this->assertSame([], glob($this->fixture.'/logs/aeris-operations-*.log'));

            return $run;
        });
        $run->update(['state' => 'submitted', 'phase' => 'submitting']);
        $run->update(['state' => 'queued', 'phase' => 'queued']);
        $run->update(['state' => 'running', 'phase' => 'creating safety backup']);
        $run->update(['phase' => 'verifying safety backup']);
        $run->update(['state' => 'succeeded', 'phase' => 'complete', 'outcome' => 'upgraded']);
        $content = $this->operations();
        $run->update(['state' => 'succeeded', 'phase' => 'complete', 'outcome' => 'upgraded']);
        $this->assertSame($content, $this->operations());
        foreach (['"previous_version":"'.$previous.'"', '"version":"'.$target.'"', '"outcome":"upgraded"',
            '"state":"reserved"', '"state":"submitted"', '"site_id":"'.$run->site_id.'"',
            '"environment_id":'.$run->site_environment_id, '"worker_id":'.$run->worker_connection_id, $run->id] as $expected) {
            $this->assertStringContainsString($expected, $content);
        }
        $this->assertStringNotContainsString('synthetic-private', $content);
        $response = $this->get('/logs')->assertOk()
            ->assertSee('Site runtime change — Requested — '.$previous.' to '.$target)
            ->assertSee('Site runtime change — Started — '.$previous.' to '.$target)
            ->assertSee('Site runtime change — Succeeded — '.$previous.' to '.$target)
            ->assertSee('Site #'.$run->site_id)->assertSee('Environment #'.$run->site_environment_id)
            ->assertSee('Worker #'.$run->worker_connection_id);
        $this->assertSame(3, substr_count($response->getContent(), '<td>Site runtime change'));
        $this->get('/logs?view=verbose')->assertOk()->assertSee('runtime — phase — verifying safety backup');
    }

    /**
     * Distinguish runtime preflight failure, uncertainty and recovery without error details.
     *
     * @return void
     */
    public function test_runtime_failures_and_recovery_are_explicit_without_worker_error_text(): void
    {
        $run = $this->runtimeChange('v1.0.0-beta.4', 'v1.0.0-beta.3');
        $run->update(['error' => 'synthetic-private-preflight-error']);
        $this->get('/logs')->assertOk()->assertSee('Site runtime change — Failed');
        $run->update(['state' => 'submitted', 'phase' => 'submitting', 'error' => null]);
        $run->update(['state' => 'unknown', 'phase' => 'unconfirmed', 'error' => 'synthetic-private-worker-response']);
        $run->update(['state' => 'failed', 'phase' => 'failed', 'error' => 'synthetic-private-worker-error']);
        $run->update(['state' => 'submitted', 'phase' => 'submitting recovery', 'recovery_id' => (string) Str::uuid(), 'error' => null]);
        $run->update(['state' => 'running', 'phase' => 'verifying recovery backup']);
        $run->update(['state' => 'succeeded', 'phase' => 'complete', 'outcome' => 'recovered']);
        $this->get('/logs')->assertOk()->assertSee('Site runtime change — Outcome unconfirmed')
            ->assertSee('Site runtime change — Failed')
            ->assertSee('Site runtime change — Recovery requested — v1.0.0-beta.3 to v1.0.0-beta.4')
            ->assertSee('Site runtime change — Recovered — v1.0.0-beta.3 to v1.0.0-beta.4')
            ->assertDontSee('synthetic-private');
        $this->assertStringContainsString('"outcome":"recovered"', $this->operations());
        $this->assertStringNotContainsString('synthetic-private', $this->operations());
    }

    /**
     * Log failed monitoring despite guarded bulk writes, without changing completed operations.
     *
     * @param  string  $state  State before the queue failure callback.
     * @return void
     */
    #[TestWith(['reserved'])]
    #[TestWith(['running'])]
    #[TestWith(['succeeded'])]
    public function test_runtime_monitoring_failure_is_logged_only_for_unfinished_operations(string $state): void
    {
        $run = $this->runtimeChange('v1.0.0-beta.3', 'v1.0.0-beta.4');
        $run->update(['state' => $state]);
        $before = $this->operations();
        (new RunRuntimeUpgrade($run->id, auth('web')->id()))->failed(new \RuntimeException('synthetic-private-queue-error'));
        if ($state === 'succeeded') {
            $this->assertSame('succeeded', $run->fresh()->state);
            $this->assertSame($before, $this->operations());
        } else {
            $this->get('/logs')->assertOk()->assertSee('Site runtime change — Monitoring failed');
            $this->assertSame($state === 'reserved' ? 'reserved' : 'unknown', $run->fresh()->state);
            $this->assertStringNotContainsString('synthetic-private', $this->operations());
        }
    }

    /**
     * Keep emergency cancellation visible even when the approved runtime was never submitted.
     *
     * @return void
     */
    public function test_emergency_stop_logs_cancellation_of_a_reserved_runtime_change(): void
    {
        $run = $this->runtimeChange('v1.0.0-beta.3', 'v1.0.0-beta.4');
        Http::fake([
            '*/v1/worker' => Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'emergency_stop_supported' => true]),
            '*/abort' => Http::response(['stopped' => true, 'inspection_required' => true]),
        ]);
        app(SiteEmergencyStop::class)->stop(Site::findOrFail($run->site_id));
        $this->assertSame('cancelled', $run->fresh()->state);
        $this->get('/logs')->assertOk()->assertSee('Site runtime change — Cancelled')
            ->assertSee('Site #'.$run->site_id);
    }

    /**
     * Do not claim a runtime transition that rolled back.
     *
     * @return void
     */
    public function test_rolled_back_runtime_changes_do_not_write_simple_log_events(): void
    {
        $run = $this->runtimeChange('v1.0.0-beta.3', 'v1.0.0-beta.4');
        $before = $this->operations();
        DB::beginTransaction();
        $run->update(['state' => 'failed', 'phase' => 'failed']);
        DB::rollBack();
        $this->assertSame('reserved', $run->fresh()->state);
        $this->assertSame($before, $this->operations());
    }

    public function test_worker_rpc_records_safe_normalized_metadata_without_request_or_response_secrets(): void
    {
        Log::shareContext(['token' => 'synthetic-shared-context']);
        $worker = WorkerConnection::create(['name' => 'Test', 'url' => 'https://worker.example.test', 'token' => str_repeat('t', 40)]);
        Http::fake(['*' => Http::response(['error' => 'synthetic-response-secret'], 500)]);
        try {
            AerisWorker::forConnection($worker)->operateSite('synthetic-private-slug', 'start');
            $this->fail('Expected worker request to fail.');
        } catch (\RuntimeException) {
            // Expected worker rejection.
        }

        $content = $this->operations();
        $this->assertStringContainsString('"path":"/v1/sites/{environment}/start"', $content);
        $this->assertStringContainsString('"http_status":500', $content);
        $this->assertStringContainsString('"worker_id":'.$worker->id, $content);
        $this->assertStringNotContainsString('synthetic-private-slug', $content);
        $this->assertStringNotContainsString('synthetic-response-secret', $content);
        $this->assertStringNotContainsString('synthetic-shared-context', $content);
        $this->assertStringNotContainsString(str_repeat('t', 40), $content);
    }

    public function test_telemetry_configuration_failure_does_not_change_successful_worker_response(): void
    {
        config(['logging.channels.aeris-operations.driver' => 'invalid']);
        Http::fake(['*' => Http::response(['service' => 'aeris-worker', 'api_version' => '1'])]);
        $worker = new AerisWorker('https://worker.example.test', str_repeat('t', 40));
        $worker->check();
        $this->assertSame([], glob($this->fixture.'/logs/aeris-operations-*.log'));
    }

    public function test_rpc_path_normalization_handles_worker_and_site_operations_without_disclosing_parameters(): void
    {
        foreach ([
            '/v1/worker', '/v1/worker/updates', '/v1/sites', '/v1/sites/private/start', '/v1/sites/private/stop',
            '/v1/sites/private/remove', '/v1/sites/private/abort', '/v1/sites/private/resources',
            '/v1/sites/private/resource-plan', '/v1/sites/private/refresh-wordpress', '/v1/sites/private/wordpress-administrators',
            '/v1/sites/private/ssh/automation', '/v1/sites/private/theme-editor/browser', '/v1/sites/private/theme-editor/desktop',
            '/v1/sites/private/environment-sync/secret/cancel', '/v1/sites/private/tables',
            '/v1/sites/private/environment-config', '/v1/sites/private/address', '/v1/sites/private/ingress',
            '/v1/sites/private/backups/secret/bundle', '/v1/sites/private/restores/secret',
            '/v1/restores/secret/bundle', '/v1/cloudflare/connector', '/v1/sites/private/distributed-sync/seed-export',
            '/v1/restores/secret/seed-cancel',
        ] as $path) {
            OperationTelemetry::rpc('GET', $path, 1, 200, 1);
        }
        $content = $this->operations();
        $this->assertSame(25, substr_count($content, '"event":"succeeded"'));
        $this->assertStringContainsString('"path":"/v1/worker"', $content);
        $this->assertStringContainsString('"path":"/v1/sites/{environment}/backups/{operation}/bundle"', $content);
        $this->assertStringContainsString('"path":"/v1/restores/{operation}/bundle"', $content);
        $this->assertStringContainsString('"path":"/v1/sites/{environment}/distributed-sync/seed-export"', $content);
        $this->assertStringContainsString('"path":"/v1/restores/{operation}/seed-cancel"', $content);
        $this->assertStringNotContainsString('/v1/other', $content);
        $this->assertStringNotContainsString('private', $content);
        $this->assertStringNotContainsString('secret', $content);
    }

    /**
     * Create a runtime reservation with safe identifiers and deliberately private payload fields.
     *
     * @param  string  $previous  Installed version.
     * @param  string  $target  Approved version.
     * @return RuntimeUpgradeRun Persisted operation.
     */
    private function runtimeChange(string $previous, string $target): RuntimeUpgradeRun
    {
        $site = Site::create(['application' => 'meros', 'slug' => 'example', 'title' => 'Example']);
        $worker = WorkerConnection::create(['name' => 'Test', 'url' => 'https://worker.example.test', 'token' => str_repeat('t', 40)]);
        $environment = $site->environments()->create(['name' => 'development', 'worker_site_slug' => 'example',
            'worker_connection_id' => $worker->id, 'status' => 'ready', 'worker_claim_confirmed' => true]);

        return RuntimeUpgradeRun::create([
            'site_id' => $site->id, 'site_environment_id' => $environment->id, 'worker_connection_id' => $worker->id,
            'worker_site_slug' => 'example', 'previous_version' => $previous, 'version' => $target,
            'previous_reference' => 'synthetic-private-old-reference', 'reference' => 'synthetic-private-target-reference',
            'placement' => [['id' => $environment->id, 'worker_connection_id' => $worker->id, 'private' => 'synthetic-private-placement']],
            'state' => 'reserved', 'phase' => 'reserved',
        ]);
    }

    private function operations(): string
    {
        $files = glob($this->fixture.'/logs/aeris-operations-*.log');
        $this->assertNotEmpty($files);

        return file_get_contents($files[0]);
    }
}
