<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use MM\Aeris\Backups\Models\SiteBackup;
use MM\Aeris\Backups\Services\ScheduledSiteBackups;
use MM\Aeris\Backups\Services\SiteBackups;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Sites\Models\SiteRecovery;
use MM\Aeris\Sites\Services\SiteEnvironmentOperations;
use MM\Aeris\Users\Models\User;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Services\AerisWorker;
use Mockery;
use RuntimeException;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class ScheduledSiteBackupsTest extends TestCase
{
    use RefreshDatabase;
    use UsesPortalAuthentication;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        Storage::fake('local');
        config(['queue.default' => 'database', 'queue.connections.database.retry_after' => 1200,
            'services.aeris_worker.local_portal_enabled' => true]);
    }

    public function test_defaults_validation_and_environment_settings(): void
    {
        $this->signInManager();
        $this->get('/settings/backups')->assertOk()->assertSee('0 = off')->assertSee('UTC')->assertSee('downtime');
        $policies = ScheduledSiteBackups::policies();
        $this->assertSame(0, $policies['development']['frequency_hours']);
        $policies['production']['frequency_hours'] = 24;
        $this->put('/settings/backups', ['policies' => $policies])->assertSessionHasNoErrors();
        $this->assertSame(24, ScheduledSiteBackups::policies()['production']['frequency_hours']);
        $policies['production']['max_count'] = 0;
        $this->put('/settings/backups', ['policies' => $policies])->assertSessionHasErrors('policies.production.max_count');
        $this->assertSame(10, ScheduledSiteBackups::policies()['production']['max_count']);
    }

    public function test_non_admin_operators_cannot_change_backup_policy(): void
    {
        $this->requireManagementMfa(false);
        $this->actingAs(User::create(['name' => 'Viewer', 'email' => 'viewer@example.test',
            'password' => 'example-password', 'role' => 'view_only']), 'web');
        $this->get('/settings/backups')->assertForbidden();
        $this->put('/settings/backups', ['policies' => ScheduledSiteBackups::policies()])->assertForbidden();
        $this->assertDatabaseCount('portal_settings', 0);
    }

    public function test_due_claim_is_per_environment_and_failure_does_not_retry_or_burst(): void
    {
        $site = Site::create(['application' => 'meros', 'slug' => 'one', 'title' => 'One']);
        $development = $this->environment($site, 'development');
        $production = $this->environment($site, 'production');
        $policies = ScheduledSiteBackups::policies();
        $policies['production']['frequency_hours'] = 24;
        $this->savePolicies($policies);
        $gateway = Mockery::mock(SiteBackups::class);
        $gateway->shouldReceive('queue')->once()->withArgs(fn ($environment, $scheduled) => $environment->id === $production->id && $scheduled)
            ->andThrow(new RuntimeException('Queue unavailable'));
        $this->app->instance(SiteBackups::class, $gateway);

        $service = app(ScheduledSiteBackups::class);
        $this->assertSame(0, $service->dispatchDue());
        $this->assertSame(0, $service->dispatchDue());
        $this->assertNull($development->fresh()->scheduled_backup_attempted_at);
        $this->assertStringContainsString('not queued', $production->fresh()->scheduled_backup_error);
    }

    public function test_busy_site_records_a_skipped_attempt(): void
    {
        $site = Site::create(['application' => 'meros', 'slug' => 'busy', 'title' => 'Busy']);
        $environment = $this->environment($site, 'development');
        $environment->forceFill(['worker_action_pending' => 'restore'])->saveOrFail();
        $policies = ScheduledSiteBackups::policies();
        $policies['development']['frequency_hours'] = 1;
        $this->savePolicies($policies);

        $this->assertSame(0, app(ScheduledSiteBackups::class)->dispatchDue());
        $this->assertStringContainsString('other site operations', $environment->fresh()->scheduled_backup_error);
        $this->assertDatabaseCount('site_backups', 0);
    }

    public function test_due_tick_queues_once_and_does_not_replay_missed_intervals(): void
    {
        $site = Site::create(['application' => 'meros', 'slug' => 'due', 'title' => 'Due']);
        $environment = $this->environment($site, 'production');
        $environment->forceFill(['scheduled_backup_attempted_at' => now()->subDays(30)])->saveOrFail();
        $policies = ScheduledSiteBackups::policies();
        $policies['production']['frequency_hours'] = 1;
        $this->savePolicies($policies);
        $gateway = Mockery::mock(SiteBackups::class);
        $gateway->shouldReceive('queue')->once()->andReturnUsing(
            fn ($current, $scheduled) => $this->backup($current, $scheduled ? 'scheduled' : 'manual', 0)
        );
        $this->app->instance(SiteBackups::class, $gateway);

        $service = app(ScheduledSiteBackups::class);
        $this->assertSame(1, $service->dispatchDue());
        $this->assertSame(0, $service->dispatchDue());
        $this->assertDatabaseCount('site_backups', 1);
        $this->assertDatabaseHas('site_backups', ['provenance' => 'scheduled']);
    }

    public function test_queue_dispatch_failure_keeps_the_backup_and_environment_fenced(): void
    {
        $site = Site::create(['application' => 'meros', 'slug' => 'dispatch', 'title' => 'Dispatch']);
        $environment = $this->environment($site, 'development');
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example.test', 'token' => str_repeat('w', 32)]);
        $environment->forceFill(['worker_connection_id' => $worker->id, 'worker_claim_confirmed' => true])->saveOrFail();
        $operations = Mockery::mock(SiteEnvironmentOperations::class);
        $operations->shouldReceive('assertSnapshot', 'assertSyncIdle', 'assertIdle', 'assertThemeEditingClosed')->andReturnNull();
        $operations->shouldReceive('workerForIndividual')->andReturn(Mockery::mock(AerisWorker::class));
        $this->app->instance(SiteEnvironmentOperations::class, $operations);
        Queue::shouldReceive('connection')->andReturnSelf();
        Queue::shouldReceive('push')->andThrow(new RuntimeException('Queue unavailable'));
        $policies = ScheduledSiteBackups::policies();
        $policies['development']['frequency_hours'] = 1;
        $this->savePolicies($policies);

        app(ScheduledSiteBackups::class)->dispatchDue();
        $backup = SiteBackup::firstOrFail();
        $this->assertSame('scheduled', $backup->provenance);
        $this->assertSame('unknown', $backup->state);
        $this->assertSame('backup', $environment->fresh()->worker_action_pending);
        $this->assertStringContainsString('could not be confirmed', $environment->fresh()->scheduled_backup_error);
        app(ScheduledSiteBackups::class)->dispatchDue();
        $this->assertDatabaseCount('site_backups', 1);
    }

    public function test_retention_protects_manual_safety_last_good_cleanup_and_recovery(): void
    {
        $site = Site::create(['application' => 'meros', 'slug' => 'retain', 'title' => 'Retain']);
        $environment = $this->environment($site, 'development');
        $policies = ScheduledSiteBackups::policies();
        $policies['development']['max_count'] = 2;
        $policies['development']['max_age_days'] = 5;
        $this->savePolicies($policies);
        $latest = $this->backup($environment, 'scheduled', 10);
        $old = $this->backup($environment, 'scheduled', 11);
        $cleanup = $this->backup($environment, 'scheduled', 12, true);
        $needed = $this->backup($environment, 'scheduled', 13);
        $manual = $this->backup($environment, 'manual', 14);
        $safety = $this->backup($environment, 'recovery', 15);
        $sync = $this->backup($environment, 'sync', 16);
        SiteRecovery::create(['site_id' => $site->id, 'kind' => 'restore', 'state' => 'running',
            'environments' => [['backup_id' => $needed->id]], 'routing' => []]);
        Storage::disk('local')->put('site-backups/'.$old->id.'.tar.gz', 'test');
        $this->assertSame(1, app(ScheduledSiteBackups::class)->prune());
        $this->assertDatabaseMissing('site_backups', ['id' => $old->id]);
        foreach ([$latest, $cleanup, $needed, $manual, $safety, $sync] as $protected) {
            $this->assertDatabaseHas('site_backups', ['id' => $protected->id]);
        }
    }

    public function test_count_cap_deletes_older_scheduled_backups_even_before_age_cap(): void
    {
        $site = Site::create(['application' => 'meros', 'slug' => 'count', 'title' => 'Count']);
        $environment = $this->environment($site, 'staging');
        $policies = ScheduledSiteBackups::policies();
        $policies['staging']['max_count'] = 1;
        $this->savePolicies($policies);
        $new = $this->backup($environment, 'scheduled', 1);
        $old = $this->backup($environment, 'scheduled', 2);
        $this->assertSame(1, app(ScheduledSiteBackups::class)->prune());
        $this->assertDatabaseHas('site_backups', ['id' => $new->id]);
        $this->assertDatabaseMissing('site_backups', ['id' => $old->id]);
    }

    public function test_retention_rechecks_current_policy_and_uses_recorded_disk(): void
    {
        $site = Site::create(['application' => 'meros', 'slug' => 'disk', 'title' => 'Disk']);
        $environment = $this->environment($site, 'staging');
        $new = $this->backup($environment, 'scheduled', 1);
        $old = $this->backup($environment, 'scheduled', 2);
        $path = 'site-backups/'.$old->id.'.tar.gz';
        Storage::disk('local')->put($path, 'old');
        Storage::fake('other')->put($path, 'other');
        config(['aeris.backup_disk' => 'other']);
        $policies = ScheduledSiteBackups::policies();
        $policies['staging']['max_count'] = 1;
        $this->savePolicies($policies);
        $service = app(ScheduledSiteBackups::class);
        $this->assertTrue($service->eligibleForDeletion($old));
        $policies['staging']['max_count'] = 2;
        $this->savePolicies($policies);
        app(SiteBackups::class)->delete($old, retention: true);
        $this->assertDatabaseHas('site_backups', ['id' => $old->id]);
        $policies['staging']['max_count'] = 1;
        $this->savePolicies($policies);
        $service->prune();
        Storage::disk('local')->assertMissing($path);
        Storage::disk('other')->assertExists($path);
        $this->assertDatabaseHas('site_backups', ['id' => $new->id]);
    }

    private function savePolicies(array $policies): void
    {
        $settings = PortalSetting::current();
        $settings->id = 1;
        $settings->backup_policies = $policies;
        $settings->saveOrFail();
    }

    private function environment(Site $site, string $name): SiteEnvironment
    {
        return $site->environments()->create(['name' => $name, 'title' => $name, 'worker_site_slug' => $site->slug.'-'.$name,
            'port' => 18082, 'url' => 'http://localhost:18082', 'status' => 'ready']);
    }

    private function backup(SiteEnvironment $environment, string $provenance, int $days, bool $cleanup = false): SiteBackup
    {
        return SiteBackup::create(['site_id' => $environment->site_id, 'site_environment_id' => $environment->id,
            'worker_site_slug' => $environment->worker_site_slug, 'site_slug' => $environment->site->slug,
            'environment' => $environment->name, 'provenance' => $provenance, 'state' => 'ready', 'storage_disk' => 'local',
            'worker_cleanup_pending' => $cleanup, 'finished_at' => now()->subDays($days)]);
    }
}
