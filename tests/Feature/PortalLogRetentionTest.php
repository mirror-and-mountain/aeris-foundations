<?php

namespace Tests\Feature;

use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use MM\Aeris\Backups\Models\SiteBackup;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Portal\Services\PortalLogRetention;
use MM\Aeris\Sites\Models\Site;
use RuntimeException;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class PortalLogRetentionTest extends TestCase
{
    use RefreshDatabase;
    use UsesPortalAuthentication;

    private string $fixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixture = getcwd().'/tests/.portal-log-retention-'.getmypid();
        (new Filesystem)->ensureDirectoryExists($this->fixture.'/logs');
        $this->app->useStoragePath($this->fixture);
        Carbon::setTestNow('2026-12-05 12:00:00');
        config(['services.aeris_worker.local_portal_enabled' => true]);
        config(['logging.channels' => [
            'portal' => ['driver' => 'single', 'path' => $this->fixture.'/logs/portal.log', 'level' => 'debug'],
            'daily' => ['driver' => 'daily', 'path' => $this->fixture.'/logs/other.log', 'max_files' => 3],
            'aeris-operations' => ['driver' => 'daily', 'path' => $this->fixture.'/logs/aeris-operations.log', 'days' => 14],
            'aeris-mail' => ['driver' => 'daily', 'path' => $this->fixture.'/logs/aeris-mail.log', 'days' => 30],
            'custom' => ['driver' => 'single', 'path' => $this->fixture.'/logs/custom.log', 'tap' => ['custom']],
            'external' => ['driver' => 'daily', 'path' => $this->fixture.'/external.log'],
            'remote' => ['driver' => 'syslog'],
            'deprecations' => ['driver' => 'null'],
        ]]);
        PortalLogRetention::configureChannels();
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
    }

    protected function tearDown(): void
    {
        Log::forgetChannel('portal');
        Carbon::setTestNow();
        (new Filesystem)->deleteDirectory($this->fixture);
        parent::tearDown();
    }

    public function test_default_retention_prunes_only_old_inactive_configured_daily_files(): void
    {
        $this->assertSame('daily', config('logging.channels.portal.driver'));
        $this->assertSame(0, config('logging.channels.portal.max_files'));
        $this->assertTrue(config('logging.channels.portal.locking'));
        $this->assertSame('debug', config('logging.channels.portal.level'));
        $this->assertSame('single', config('logging.channels.custom.driver'));
        $this->assertSame(0, config('logging.channels.daily.max_files'));

        foreach (['portal-2026-11-04.log', 'portal-2026-11-05.log', 'other-2026-11-04.log',
            'aeris-operations-2026-11-04.log', 'aeris-mail-2026-11-04.log', 'aeris-mail-2026-11-05.log',
            'portal-2026-10-01.log', 'portal-2026-10-02.log',
            'portal-2026-02-31.log', 'portal-2026-11-04.log.1',
            'custom-2026-11-04.log', 'unrelated-2026-11-04.log', 'portal.log'] as $name) {
            $this->file($name, '2026-10-01 00:00:00');
        }
        touch($this->fixture.'/logs/portal-2026-10-01.log', strtotime('2026-12-04 00:00:00'));
        $locked = fopen($this->fixture.'/logs/portal-2026-10-02.log', 'rb');
        $this->assertTrue(flock($locked, LOCK_EX | LOCK_NB));
        $site = Site::create(['application' => 'meros', 'slug' => 'example', 'title' => 'Example']);
        $backup = SiteBackup::create(['site_id' => $site->id, 'worker_site_slug' => 'example', 'site_slug' => 'example', 'environment' => 'development']);
        try {
            $result = app(PortalLogRetention::class)->prune();
        } finally {
            fclose($locked);
        }
        $this->assertSame(['removed' => 4, 'busy' => 2], $result);
        foreach (['portal-2026-11-04.log', 'other-2026-11-04.log', 'aeris-operations-2026-11-04.log', 'aeris-mail-2026-11-04.log'] as $name) {
            $this->assertFileDoesNotExist($this->fixture.'/logs/'.$name);
        }
        foreach (['portal-2026-11-05.log', 'aeris-mail-2026-11-05.log', 'portal-2026-10-01.log', 'portal-2026-10-02.log',
            'portal-2026-02-31.log', 'portal-2026-11-04.log.1',
            'custom-2026-11-04.log', 'unrelated-2026-11-04.log', 'portal.log'] as $name) {
            $this->assertFileExists($this->fixture.'/logs/'.$name);
        }
        $this->assertDatabaseHas('site_backups', ['id' => $backup->id]);
    }

    public function test_log_setting_changes_scheduled_cleanup_and_rejects_invalid_values(): void
    {
        $this->get('/settings/features')->assertOk()->assertDontSee('name="log_retention_days"', false);
        $this->get('/settings/logs')->assertOk()->assertSee('name="log_retention_days" type="number" min="1" max="3650" required value="30"', false)
            ->assertSee('Local Aeris log retention')->assertSee('Aeris operation logs (aeris-operations)')
            ->assertSee('dedicated mail log (aeris-mail)')->assertSee('supported local application logs')
            ->assertSee('Existing undated files, remote worker logs, Docker output')
            ->assertSee('custom, tapped or external channels are not automatically removed');
        $this->file('portal-2026-10-25.log', '2026-10-01 00:00:00');
        $this->file('portal-2026-11-27.log', '2026-10-01 00:00:00');
        $this->file('portal-2026-11-28.log', '2026-10-01 00:00:00');
        $this->put('/settings/logs', ['log_retention_days' => 60])->assertSessionHasNoErrors();
        $this->artisan('aeris:logs-prune')->assertSuccessful();
        $this->assertFileExists($this->fixture.'/logs/portal-2026-10-25.log');
        $this->put('/settings/logs', ['log_retention_days' => 7])->assertSessionHasNoErrors();
        $this->assertSame(7, PortalSetting::current()->log_retention_days);
        $this->put('/settings/logs', ['log_retention_days' => 0])->assertSessionHasErrors('log_retention_days');
        $this->assertSame(7, PortalSetting::current()->log_retention_days);
        $this->put('/settings/features', ['demo_site_enabled' => 'disabled'])->assertSessionHasNoErrors();
        $this->assertSame(7, PortalSetting::current()->log_retention_days);
        $this->artisan('aeris:logs-prune')->assertSuccessful();
        $this->assertFileDoesNotExist($this->fixture.'/logs/portal-2026-10-25.log');
        $this->assertFileDoesNotExist($this->fixture.'/logs/portal-2026-11-27.log');
        $this->assertFileExists($this->fixture.'/logs/portal-2026-11-28.log');
        $scheduled = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains($event->command ?? '', 'aeris:logs-prune'));
        $this->assertNotNull($scheduled);
        $this->assertSame('0 0 * * *', $scheduled->expression);
        $this->assertTrue($scheduled->withoutOverlapping);
    }

    public function test_undated_single_file_is_preserved_and_new_writes_are_daily(): void
    {
        $this->file('portal.log', '2026-01-01 00:00:00');
        Log::forgetChannel('portal');
        Log::channel('portal')->info('Synthetic event');
        $this->assertFileExists($this->fixture.'/logs/portal.log');
        $this->assertFileExists($this->fixture.'/logs/portal-'.date('Y-m-d').'.log');
        app(PortalLogRetention::class)->prune();
        $this->assertFileExists($this->fixture.'/logs/portal.log');
    }

    public function test_organization_users_cannot_change_retention(): void
    {
        auth('web')->user()->update(['role' => PortalRole::ViewOnly]);
        $this->put('/settings/logs', ['log_retention_days' => 7])->assertForbidden();
        $this->assertSame(30, PortalSetting::current()->log_retention_days ?? 30);
    }

    public function test_symlink_and_unreadable_matching_files_fail_without_deleting_targets(): void
    {
        file_put_contents($this->fixture.'/outside.log', 'synthetic');
        touch($this->fixture.'/outside.log', strtotime('2026-01-01 00:00:00'));
        symlink($this->fixture.'/outside.log', $this->fixture.'/logs/portal-2026-01-01.log');
        try {
            app(PortalLogRetention::class)->prune();
            $this->fail('A symlink must not be pruned.');
        } catch (RuntimeException) {
            $this->assertFileExists($this->fixture.'/outside.log');
        }

        unlink($this->fixture.'/logs/portal-2026-01-01.log');
        $this->file('portal-2026-01-01.log', '2026-01-01 00:00:00');
        chmod($this->fixture.'/logs/portal-2026-01-01.log', 0000);
        try {
            app(PortalLogRetention::class)->prune();
            $this->fail('An unreadable log must not be pruned.');
        } catch (RuntimeException) {
            $this->assertFileExists($this->fixture.'/logs/portal-2026-01-01.log');
        } finally {
            chmod($this->fixture.'/logs/portal-2026-01-01.log', 0600);
        }
    }

    public function test_symlinked_channel_directory_is_not_followed(): void
    {
        file_put_contents($this->fixture.'/outside-2026-01-01.log', 'synthetic');
        symlink($this->fixture, $this->fixture.'/logs/link');
        config(['logging.channels' => ['escape' => ['driver' => 'daily', 'path' => $this->fixture.'/logs/link/outside.log']]]);
        try {
            app(PortalLogRetention::class)->prune();
            $this->fail('A symlinked channel directory must not be used.');
        } catch (RuntimeException) {
            $this->assertFileExists($this->fixture.'/outside-2026-01-01.log');
        }
    }

    private function file(string $name, string $time): void
    {
        file_put_contents($this->fixture.'/logs/'.$name, 'synthetic');
        touch($this->fixture.'/logs/'.$name, strtotime($time));
    }
}
