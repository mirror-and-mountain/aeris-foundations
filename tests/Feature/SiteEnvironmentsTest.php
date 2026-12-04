<?php

namespace Tests\Feature;

use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Jobs\ReconcileSiteEnvironment;
use MM\Aeris\Jobs\RotateSiteSshKey;
use MM\Aeris\Jobs\RunSiteEnvironmentSync;
use MM\Aeris\Livewire\SiteList;
use MM\Aeris\Models\CloudflareDeployment;
use MM\Aeris\Models\CloudflareRoute;
use MM\Aeris\Models\Integration;
use MM\Aeris\Models\Organization;
use MM\Aeris\Models\PortalUser;
use MM\Aeris\Models\Site;
use MM\Aeris\Models\SiteAddressClaim;
use MM\Aeris\Models\SiteBackup;
use MM\Aeris\Models\SiteEnvironment;
use MM\Aeris\Models\SiteRecovery;
use MM\Aeris\Models\SiteSshCredential;
use MM\Aeris\Models\SiteSyncRun;
use MM\Aeris\Models\User;
use MM\Aeris\Models\WorkerConnection;
use MM\Aeris\Services\AerisWorker;
use MM\Aeris\Services\CloudflareOperationException;
use MM\Aeris\Services\CloudflareRouting;
use MM\Aeris\Services\DomainDns;
use MM\Aeris\Services\EnvironmentDeletionCleanup;
use MM\Aeris\Services\SiteBackups;
use MM\Aeris\Services\SiteEnvironmentOperations;
use MM\Aeris\Services\SiteEnvironmentSync;
use MM\Aeris\Services\SiteRecoveries;
use MM\Aeris\Services\SiteSshKeys;
use MM\Aeris\Support\LegacyMessage;
use Mockery;
use RuntimeException;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class SiteEnvironmentsTest extends TestCase
{
    use RefreshDatabase;
    use UsesPortalAuthentication;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortalAuthentication();
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        config([
            'services.aeris_worker.local_portal_enabled' => true,
            'services.aeris_worker.url' => 'http://127.0.0.1:8081',
            'services.aeris_worker.token' => str_repeat('w', 32),
            'aeris.organizations_enabled' => true,
            'aeris.users_enabled' => true,
        ]);
        Http::preventStrayRequests();
        Queue::fake();
        WorkerConnection::create(['name' => 'Local', 'url' => 'http://127.0.0.1:8081', 'token' => str_repeat('w', 32)]);
    }

    /**
     * Show sync controls and tabular history before backups.
     *
     * @return void
     */
    public function test_sync_history_is_a_table_above_backups_with_the_action_below_its_heading(): void
    {
        $site = $this->site();
        $run = SiteSyncRun::create(['site_id' => $site->id, 'source' => 'development', 'destination' => 'staging',
            'state' => 'succeeded', 'selection' => ['theme' => true, 'tables' => ['wp_options']], 'finished_at' => now()]);

        $this->get("/management/sites/{$site->id}")->assertOk()
            ->assertSeeInOrder(['id="environment-sync"', '<h2>Environment sync', '>Sync environments</button>',
                'Sync history', 'Clear log', 'aria-label="Environment sync history"', 'id="sync-'.$run->id.'"',
                '<td>Development</td>', '<td>Staging</td>', 'Theme', '1 selected tables', 'Complete', '<h2>Backups'], false);
    }

    /**
     * Clear only confirmed terminal entries in the authorized site.
     *
     * @return void
     */
    public function test_clearing_sync_history_requires_confirmation_and_preserves_unresolved_runs_and_backups(): void
    {
        $site = $this->site();
        $backup = SiteBackup::create(['site_id' => $site->id, 'site_environment_id' => $site->developmentEnvironment->id,
            'worker_site_slug' => 'example-stage', 'site_slug' => 'example', 'environment' => 'staging', 'state' => 'ready']);
        $runs = collect(['succeeded', 'cancelled', 'queued', 'running', 'unknown', 'failed'])->mapWithKeys(fn ($state) => [
            $state => SiteSyncRun::create(['site_id' => $site->id, 'source' => 'development', 'destination' => 'staging',
                'state' => $state, 'safety_backup_id' => $backup->id]),
        ]);
        $site->developmentEnvironment->update(['worker_action_pending' => 'sync:'.$runs['failed']->id]);
        $other = Site::create(['title' => 'Other', 'slug' => 'other']);
        $foreign = SiteSyncRun::create(['site_id' => $other->id, 'source' => 'development', 'destination' => 'staging', 'state' => 'succeeded']);
        $path = "/management/sites/{$site->id}/environments/sync/history";

        $this->delete($path)->assertSessionHasErrors('confirmation');
        $this->assertDatabaseCount('site_sync_runs', 7);
        $this->delete($path, ['confirmation' => 'clear'])->assertRedirect("/management/sites/{$site->id}#environment-sync")
            ->assertSessionHasNoErrors();
        foreach (['succeeded', 'cancelled'] as $state) {
            $this->assertModelMissing($runs[$state]);
        }
        foreach (['queued', 'running', 'unknown', 'failed'] as $state) {
            $this->assertModelExists($runs[$state]);
        }
        $this->assertModelExists($foreign);
        $this->assertModelExists($backup);
        $this->assertSame('sync:'.$runs['failed']->id, $site->developmentEnvironment->fresh()->worker_action_pending);
        Http::assertNothingSent();
    }

    /**
     * Apply organisation membership and role checks to history clearing.
     *
     * @return void
     */
    public function test_customer_sync_history_clearing_is_scoped_to_owners_and_administrators(): void
    {
        [$site, $user] = $this->organizationSite();
        $run = SiteSyncRun::create(['site_id' => $site->id, 'source' => 'development', 'destination' => 'staging', 'state' => 'succeeded']);
        $path = "/user/organizations/{$site->organization_id}/sites/{$site->id}/environments/sync/history";
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $user->organizations()->updateExistingPivot($site->organization_id, ['role' => 'member']);
        $this->delete($path, ['confirmation' => 'clear'])->assertForbidden();
        $this->assertModelExists($run);
        $user->organizations()->updateExistingPivot($site->organization_id, ['role' => 'admin']);
        $this->delete("/user/organizations/{$site->organization_id}/sites/999999/environments/sync/history", ['confirmation' => 'clear'])
            ->assertNotFound();
        $this->delete($path, ['confirmation' => 'clear'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertModelMissing($run);
        Http::assertNothingSent();
    }

    /**
     * Offer editing only in development without opening a service during page reads.
     *
     * @return void
     */
    public function test_theme_editor_page_is_development_only_and_does_not_start_editing_on_get(): void
    {
        $site = $this->site();
        $stage = $this->stage($site);
        $environment = $site->developmentEnvironment;
        Http::fake(['*/theme-editor' => Http::response($this->themeEditorStatus())]);
        $this->get("/management/sites/{$site->id}")->assertOk()
            ->assertSee('aria-label="Edit theme: Development"', false)
            ->assertDontSee('aria-label="Edit theme: Staging"', false);
        $this->get("/management/sites/{$site->id}/environments/{$stage->id}/theme")->assertNotFound();
        $this->get("/management/sites/{$site->id}/environments/{$environment->id}/theme")->assertOk()
            ->assertSee('Edit your development theme')->assertSee('Open browser editor')->assertSee('Connect this computer');
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    }

    /**
     * Expose idle warnings without treating portal status polling as activity.
     *
     * @return void
     */
    public function test_theme_editor_displays_and_polls_the_worker_idle_deadline_without_opening_a_session(): void
    {
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        $path = "/management/sites/{$site->id}/environments/{$environment->id}/theme";
        $idle = ['idle_timeout_seconds' => 1800, 'idle_warning_seconds' => 300, 'idle_expires_at' => '2026-12-03T12:30:00Z'];
        $status = $this->themeEditorStatus('ready') + $idle + ['private_value' => 'not-for-browser'];
        Http::fake(['*/theme-editor' => Http::sequence()->push($status)->push($status)
            ->push(array_replace($status, ['idle_expires_at' => 'next Friday']))]);
        $this->get($path)->assertOk()->assertSee('Automatic closing')
            ->assertSee('30 minutes without activity in either editor')->assertSee('themeEditorIdle(');
        $this->getJson($path.'/status')->assertOk()->assertJson($idle + ['state' => 'ready', 'error' => null])
            ->assertJsonMissingPath('private_value')->assertJsonMissingPath('ssh')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->getJson($path.'/status')->assertStatus(502)->assertJsonMissingPath('idle_expires_at')
            ->assertJsonMissingPath('private_value');
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    }

    /**
     * Prepare in a new tab and deliver only an uncached one-use browser ticket.
     *
     * @return void
     */
    public function test_browser_theme_editor_prepares_then_hands_off_without_worker_credentials(): void
    {
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        $path = "/management/sites/{$site->id}/environments/{$environment->id}/theme";
        $state = 'stopped';
        Http::fake(function ($request) use (&$state) {
            if (str_ends_with($request->url(), '/browser')) {
                return Http::response(['url' => 'http://localhost:18083/session', 'ticket' => str_repeat('t', 48)]);
            }
            if ($request->method() === 'POST' && $state === 'stopped') {
                $state = 'starting';
            }

            return Http::response($this->themeEditorStatus($state));
        });
        $this->post($path.'/browser')->assertOk()->assertSee('Getting your theme ready')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->getJson($path.'/status')->assertOk()->assertJson(['state' => 'starting', 'error' => null]);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/browser'));
        $state = 'ready';
        $this->post($path.'/browser')->assertOk()->assertSee('name="ticket"', false)->assertSee(str_repeat('t', 48))
            ->assertSee('action="http://localhost:18083/session"', false)->assertDontSee(str_repeat('w', 32))
            ->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('Cache-Control', 'no-store, private');
    }

    /**
     * Prepare the browser transport even when a desktop workspace is already ready.
     *
     * @return void
     */
    public function test_browser_editing_prepares_an_existing_desktop_workspace(): void
    {
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        $path = "/management/sites/{$site->id}/environments/{$environment->id}/theme";
        $preparing = false;
        Http::fake(function ($request) use (&$preparing) {
            if ($request->method() === 'POST') {
                $preparing = true;
            }

            return Http::response($this->themeEditorStatus($preparing ? 'starting' : 'ready', true));
        });
        $this->post($path.'/browser')->assertOk()->assertSee('Getting your theme ready');
        $this->assertTrue($preparing);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/browser'));
    }

    /**
     * Reject queued data operations before leaving reservations for an open editor.
     *
     * @return void
     */
    public function test_open_theme_editors_block_data_operations_before_reserving_them(): void
    {
        config(['queue.default' => 'database', 'queue.connections.database.retry_after' => 1200]);
        $site = $this->site();
        $this->stage($site);
        $state = 'starting';
        Http::fake(function ($request) use (&$state) {
            return Http::response(str_ends_with($request->url(), '/v1/worker')
                ? ['service' => 'aeris-worker', 'api_version' => '1', 'theme_editor_supported' => true]
                : $this->themeEditorStatus($state));
        });
        foreach (['starting', 'ready', 'failed'] as $state) {
            foreach ([
                fn () => app(SiteBackups::class)->queue($site->developmentEnvironment),
                fn () => app(SiteEnvironmentSync::class)->queue($site, 'development', 'staging',
                    ['theme' => true, 'plugins' => false, 'uploads' => false, 'database' => false, 'tables' => []]),
                fn () => app(SiteRecoveries::class)->clone($site, 'development', 'staging'),
            ] as $operation) {
                try {
                    $operation();
                    $this->fail('Open editing must block queued data operations.');
                } catch (RuntimeException $exception) {
                    $this->assertStringContainsString('Close theme editing', $exception->getMessage());
                }
            }
        }
        foreach (['site_backups', 'site_sync_runs', 'site_recoveries'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->assertFalse($site->environments()->whereNotNull('worker_action_pending')->exists());
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    }

    /**
     * Preserve private keys locally and pin the server identity in connection files.
     *
     * @return void
     */
    public function test_desktop_theme_editing_accepts_only_public_keys_and_downloads_pinned_settings(): void
    {
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        $path = "/management/sites/{$site->id}/environments/{$environment->id}/theme";
        $public = 'ssh-ed25519 '.base64_encode(str_repeat('a', 51));
        Http::fake(['*/theme-editor*' => Http::response($this->themeEditorStatus('ready', true))]);
        $this->post($path.'/desktop', ['public_key' => "-----BEGIN OPENSSH PRIVATE KEY-----\nprivate"])
            ->assertSessionHasErrors('public_key')->assertSessionMissing('_old_input.public_key');
        Http::assertNothingSent();
        $this->from($path)->post($path.'/desktop', ['public_key' => $public])->assertRedirect($path)->assertSessionHasNoErrors();
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/desktop') && $request['public_key'] === $public);
        $this->get($path.'/connection/config')->assertOk()
            ->assertSee('StrictHostKeyChecking yes')->assertSee('ForwardAgent no')->assertSee('UserKnownHostsFile ~/.ssh/aeris-')
            ->assertDontSee('StrictHostKeyChecking no')->assertHeader('Content-Type', 'text/plain; charset=UTF-8');
        $this->get($path.'/connection/known-hosts')->assertOk()
            ->assertSee('[localhost]:18090 ssh-ed25519')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->get($path)->assertOk()->assertSee('vscode://vscode-remote/ssh-remote+aeris-', false)
            ->assertSee('<template x-if="connectionInstalled">', false)
            ->assertSee('I have installed the connection settings and trusted server key on this computer.')
            ->assertSee('/var/www/html/public/wp-content/themes/example', false);
    }

    /**
     * Restrict customer editing to the site's owners and administrators.
     *
     * @return void
     */
    public function test_theme_editing_checks_organization_scope_and_retains_a_way_to_close_pending_editors(): void
    {
        [$site, $user] = $this->organizationSite();
        $environment = $site->developmentEnvironment;
        $path = "/user/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/theme";
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $user->organizations()->updateExistingPivot($site->organization_id, ['role' => 'member']);
        $this->post($path.'/browser')->assertForbidden();
        $this->getJson($path.'/status')->assertForbidden();
        Http::assertNothingSent();
        $user->organizations()->updateExistingPivot($site->organization_id, ['role' => 'admin']);
        $environment->update(['worker_action_pending' => 'sync:pending']);
        $this->post($path.'/browser')->assertConflict();
        Http::fake(['*/theme-editor' => Http::response($this->themeEditorStatus())]);
        $this->from($path)->delete($path)->assertRedirect($path)->assertSessionHasNoErrors();
        Http::assertSent(fn ($request) => $request->method() === 'DELETE' && str_ends_with($request->url(), '/theme-editor'));
        $foreign = $this->stage($site);
        $this->post(str_replace("/{$environment->id}/theme", "/{$foreign->id}/theme", $path).'/desktop', ['public_key' => 'unused'])->assertNotFound();
    }

    /**
     * Reject unsafe worker paths and browser destinations before presenting links.
     *
     * @return void
     */
    public function test_theme_editor_rejects_untrusted_paths_and_insecure_remote_handoffs(): void
    {
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        $path = "/management/sites/{$site->id}/environments/{$environment->id}/theme";
        Http::fake(['*/theme-editor' => Http::response(array_replace($this->themeEditorStatus(), ['theme_path' => "/tmp/theme\nHost unsafe"]))]);
        $this->get($path)->assertOk()->assertSee('invalid theme editor details')->assertDontSee('Open browser editor');
        Http::fake([
            '*/theme-editor/browser' => Http::response(['url' => 'http://remote.example/session', 'ticket' => str_repeat('t', 48)]),
            '*/theme-editor' => Http::response($this->themeEditorStatus('ready')),
        ]);
        $this->post($path.'/browser')->assertRedirect($path)->assertSessionHasErrors('theme_editor');
    }

    /**
     * Build public worker editor responses without any runtime credentials.
     *
     * @param  string  $state  Preparation state.
     * @param  bool  $sshEnabled  Whether a human desktop connection is enabled.
     * @return array<string, mixed> Public workspace metadata.
     */
    private function themeEditorStatus(string $state = 'stopped', bool $sshEnabled = false): array
    {
        return ['state' => $state, 'theme_path' => '/var/www/html/public/wp-content/themes/example',
            'browser_available' => true, 'desktop_available' => true,
            'browser_unavailable_reason' => null, 'desktop_unavailable_reason' => null,
            'ssh_host' => 'localhost', 'error' => null,
            'ssh' => ['enabled' => $sshEnabled, 'port' => 18090, 'username' => 'www-data',
                'host_key' => 'ssh-ed25519 '.base64_encode(str_repeat('b', 51)), 'path' => '/var/www/html/public', 'fingerprints' => []]];
    }

    public function test_backup_requires_downtime_confirmation_and_transfers_verified_worker_bundle(): void
    {
        Http::fake(['*/v1/worker' => Http::response(['service' => 'aeris-worker', 'api_version' => '1'])]);
        Storage::fake('local');
        config(['queue.default' => 'database', 'queue.connections.database.retry_after' => 1200]);
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        $page = $this->get("/management/sites/{$site->id}")->assertOk();
        $document = new \DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $this->assertTrue($document->loadHTML($page->getContent()));
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $xpath = new \DOMXPath($document);
        $this->assertSame(1, $xpath->query('//div[contains(@class, "environment-actions")]//button[@title="Create backup"]')->length);
        $this->assertSame(0, $xpath->query('//div[contains(@class, "environment-actions")]//details')->length);
        $this->assertSame(1, $xpath->query('//div[@x-data="environmentActions()"]//button[@title="More actions" and @aria-controls="environment-actions-'.$environment->id.'"]')->length);
        $this->assertSame(1, $xpath->query('//div[@id="environment-actions-'.$environment->id.'" and @x-ref="menu" and @role="group"]')->length);
        $this->assertSame(1, $xpath->query('//dialog[@x-ref="confirmBackup"]//input[@name="downtime" and @value="1"]')->length);
        Livewire::test(SiteList::class)->assertSee('href="'.route('sites.show', $site).'#environment-'.$environment->id.'"', false)
            ->assertSee('href="'.route('workers.show', $environment->worker_connection_id).'"', false);
        $path = "/management/sites/{$site->id}/environments/{$environment->id}/backup";
        $this->post($path)->assertSessionHasErrors('downtime');
        $this->assertDatabaseCount('site_backups', 0);
        $this->post($path, ['downtime' => '1'])->assertSessionHasNoErrors();
        $backup = SiteBackup::firstOrFail();
        $this->assertSame('backup', $environment->fresh()->worker_action_pending);
        $this->get("/management/sites/{$site->id}")->assertOk()->assertSee('Site activity')->assertSee('Backing up Development')->assertSee('Site task in progress');
        $body = 'example archive bytes';
        Http::fake(function ($request, $options) use ($backup, $body) {
            if ($request->method() === 'POST') {
                return Http::response(['operation_id' => $backup->id, 'site_slug' => 'example', 'state' => 'succeeded',
                    'phase' => 'complete', 'size' => strlen($body), 'sha256' => hash('sha256', $body), 'error' => null]);
            }
            if ($request->method() === 'DELETE') {
                return Http::response('', 204);
            }
            if (str_ends_with($request->url(), '/bundle')) {
                fwrite($options['sink'], $body);

                return Http::response('', 200);
            }

            return Http::response($this->workerSite());
        });
        app(SiteBackups::class)->reconcile($backup);
        $this->assertSame('ready', $backup->fresh()->state);
        $this->assertNull($environment->fresh()->worker_action_pending);
        $this->assertFalse($backup->fresh()->worker_cleanup_pending);
        $this->assertSame($body, Storage::disk('local')->get('site-backups/'.$backup->id.'.tar.gz'));
        $this->get("/management/sites/{$site->id}")->assertOk()->assertDontSee('Backup complete.')
            ->assertDontSee('Backup in progress')->assertDontSee('Backup queued.');
    }

    public function test_backup_integrity_failure_keeps_environment_fenced(): void
    {
        Http::fake(['*/v1/worker' => Http::response(['service' => 'aeris-worker', 'api_version' => '1'])]);
        Storage::fake('local');
        config(['queue.default' => 'database', 'queue.connections.database.retry_after' => 1200]);
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        $this->post("/management/sites/{$site->id}/environments/{$environment->id}/backup", ['downtime' => '1'])->assertSessionHasNoErrors();
        $backup = SiteBackup::firstOrFail();
        Http::fake(function ($request, $options) use ($backup) {
            if ($request->method() === 'POST') {
                return Http::response(['operation_id' => $backup->id, 'site_slug' => 'example', 'state' => 'succeeded',
                    'phase' => 'complete', 'size' => 5, 'sha256' => hash('sha256', 'right'), 'error' => null]);
            }
            fwrite($options['sink'], 'wrong');

            return Http::response('', 200);
        });
        try {
            app(SiteBackups::class)->reconcile($backup);
            $this->fail('A corrupt transfer must fail.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('integrity validation', $exception->getMessage());
        }
        $this->assertSame('backup', $environment->fresh()->worker_action_pending);
        $this->assertSame('transferring', $backup->fresh()->state);
        Storage::disk('local')->assertMissing('site-backups/'.$backup->id.'.tar.gz');
    }

    public function test_backup_rejects_an_inline_or_short_retry_queue_without_reserving_the_environment(): void
    {
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        $path = "/management/sites/{$site->id}/environments/{$environment->id}/backup";
        $this->post($path, ['downtime' => '1'])->assertSessionHasErrors('backup');
        config(['queue.default' => 'database', 'queue.connections.database.retry_after' => 1050]);
        $this->post($path, ['downtime' => '1'])->assertSessionHasErrors('backup');
        $this->assertNull($environment->fresh()->worker_action_pending);
        $this->assertDatabaseCount('site_backups', 0);
    }

    /**
     * Reject an unknown backup disk without silently reserving or using local storage.
     *
     * @return void
     */
    public function test_backup_rejects_an_unconfigured_disk_before_reserving(): void
    {
        config(['queue.default' => 'database', 'queue.connections.database.retry_after' => 1200,
            'aeris.backup_disk' => 'missing-archives']);
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        $this->post("/management/sites/{$site->id}/environments/{$environment->id}/backup", ['downtime' => '1'])
            ->assertSessionHasErrors('backup');
        $this->assertNull($environment->fresh()->worker_action_pending);
        $this->assertDatabaseCount('site_backups', 0);
        Http::assertNothingSent();
        config(['aeris.backup_disk' => 'archives', 'filesystems.disks.archives' => ['driver' => 's3']]);
        $this->post("/management/sites/{$site->id}/environments/{$environment->id}/backup", ['downtime' => '1'])
            ->assertSessionHasErrors('backup');
        $this->assertNull($environment->fresh()->worker_action_pending);
        $this->assertDatabaseCount('site_backups', 0);
    }

    /**
     * Reject a disk advertising public visibility before starting a backup.
     *
     * @return void
     */
    public function test_backup_rejects_a_public_disk(): void
    {
        Storage::fake('archives');
        config(['queue.default' => 'database', 'queue.connections.database.retry_after' => 1200,
            'aeris.backup_disk' => 'archives', 'filesystems.disks.archives' => ['driver' => 'local', 'visibility' => 'public']]);
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        $this->post("/management/sites/{$site->id}/environments/{$environment->id}/backup", ['downtime' => '1'])
            ->assertSessionHasErrors('backup');
        $this->assertNull($environment->fresh()->worker_action_pending);
        $this->assertDatabaseCount('site_backups', 0);
    }

    /**
     * Remove unsupported private ACL headers only for Aeris S3 archive uploads.
     *
     * @return void
     */
    public function test_r2_compatibility_removes_only_backup_upload_acls(): void
    {
        Http::fake(['*/v1/worker' => Http::response(['service' => 'aeris-worker', 'api_version' => '1'])]);
        $middleware = null;
        $handlers = Mockery::mock();
        $handlers->shouldReceive('hasMiddleware')->with('aeris-private-backup-no-acl')->andReturn(false);
        $handlers->shouldReceive('appendInit')->once()->andReturnUsing(function ($callback) use (&$middleware): void {
            $middleware = $callback;
        });
        $client = Mockery::mock();
        $client->shouldReceive('getHandlerList')->andReturn($handlers);
        $disk = Mockery::mock(AwsS3V3Adapter::class);
        $disk->shouldReceive('getClient')->andReturn($client);
        Storage::set('archives', $disk);
        config(['queue.default' => 'database', 'queue.connections.database.retry_after' => 1200,
            'aeris.backup_disk' => 'archives',
            'filesystems.disks.archives' => ['driver' => 's3', 'stream_reads' => true, 'aeris_s3_without_acl' => true]]);
        $site = $this->site();
        app(SiteBackups::class)->queue($site->developmentEnvironment);
        $next = $middleware(fn ($command) => $command);
        foreach (['PutObject', 'CreateMultipartUpload'] as $name) {
            $command = new class(['ACL' => 'private', 'Key' => 'prefix/site-backups/1234-abcd.tar.gz'], $name) extends \ArrayObject
            {
                /**
                 * Create an SDK-like command.
                 *
                 * @param  array  $values  Command parameters.
                 * @param  string  $name  Operation name.
                 * @return void
                 */
                public function __construct(array $values, private string $name)
                {
                    parent::__construct($values);
                }

                /**
                 * Return the operation name.
                 *
                 * @return string Operation name.
                 */
                public function getName(): string
                {
                    return $this->name;
                }
            };
            $this->assertFalse(isset($next($command)['ACL']));
        }
        $other = new class(['ACL' => 'private', 'Key' => 'other/file'], 'PutObject') extends \ArrayObject
        {
            /**
             * Create an SDK-like command.
             *
             * @param  array  $values  Command parameters.
             * @param  string  $name  Operation name.
             * @return void
             */
            public function __construct(array $values, private string $name)
            {
                parent::__construct($values);
            }

            /**
             * Return the operation name.
             *
             * @return string Operation name.
             */
            public function getName(): string
            {
                return $this->name;
            }
        };
        $this->assertSame('private', $next($other)['ACL']);
    }

    /**
     * Verify stored remote bytes rather than trusting a successful stream write.
     *
     * @return void
     */
    public function test_backup_rejects_corruption_after_remote_write(): void
    {
        Http::fake(['*/v1/worker' => Http::response(['service' => 'aeris-worker', 'api_version' => '1'])]);
        $remote = Storage::fake('archives');
        config(['queue.default' => 'database', 'queue.connections.database.retry_after' => 1200,
            'aeris.backup_disk' => 'archives', 'filesystems.disks.archives' => ['driver' => 'remote-test']]);
        $proxy = Mockery::mock($remote);
        $proxy->shouldReceive('path')->never();
        $proxy->shouldReceive('writeStream')->once()->andReturnUsing(function ($path, $stream, $options) use ($remote) {
            return $remote->put($path, 'wrong bytes', $options);
        });
        Storage::set('archives', $proxy);
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        $this->post("/management/sites/{$site->id}/environments/{$environment->id}/backup", ['downtime' => '1'])->assertSessionHasNoErrors();
        $backup = SiteBackup::firstOrFail();
        $body = 'right bytes';
        Http::fake(function ($request, $options) use ($backup, $body) {
            if ($request->method() === 'POST') {
                return Http::response(['operation_id' => $backup->id, 'site_slug' => 'example', 'state' => 'succeeded',
                    'phase' => 'complete', 'size' => strlen($body), 'sha256' => hash('sha256', $body), 'error' => null]);
            }
            fwrite($options['sink'], $body);

            return Http::response('', 200);
        });
        try {
            app(SiteBackups::class)->reconcile($backup);
            $this->fail('Corrupt stored bytes must not be published.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('integrity validation', $exception->getMessage());
        }
        $this->assertSame('transferring', $backup->fresh()->state);
        $this->assertSame('backup', $environment->fresh()->worker_action_pending);
    }

    public function test_site_backup_card_lists_all_environments_and_allows_organization_admin_deletion(): void
    {
        Storage::fake('local');
        [$site, $user] = $this->organizationSite();
        $user->organizations()->updateExistingPivot($site->organization_id, ['role' => 'admin']);
        $production = $site->environments()->create(['name' => 'production', 'status' => 'ready', 'worker_site_slug' => 'example-production']);
        $backups = [];
        foreach ([$site->developmentEnvironment, $production] as $environment) {
            $backups[] = SiteBackup::create(['organization_id' => $site->organization_id, 'site_id' => $site->id,
                'site_environment_id' => $environment->id, 'worker_site_slug' => $environment->worker_site_slug,
                'site_slug' => $site->slug, 'environment' => $environment->name, 'state' => 'ready']);
        }
        $otherSite = $site->organization->sites()->create(['slug' => 'other-site', 'title' => 'Other']);
        $other = SiteBackup::create(['organization_id' => $site->organization_id, 'site_id' => $otherSite->id,
            'worker_site_slug' => 'other-site', 'site_slug' => 'other-site', 'environment' => 'development', 'state' => 'ready']);
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $page = route('user.organizations.sites.show', [$site->organization_id, $site->id]);
        $delete = $page.'/backups/'.$backups[1]->id;
        $this->get($page)->assertOk()->assertSee('id="backups"', false)
            ->assertSee('Search backups')->assertSee($backups[0]->id)->assertSee($backups[1]->id)
            ->assertDontSee($other->id)->assertSee('action="'.$delete.'"', false);
        $this->delete($page.'/backups/'.$other->id, ['confirmation' => 'delete'])->assertNotFound();
        $production->delete();
        Storage::disk('local')->put('site-backups/'.$backups[1]->id.'.tar.gz', 'private');
        $this->delete($delete, ['confirmation' => 'delete'])->assertRedirect($page.'#backups');
        $this->assertDatabaseMissing('site_backups', ['id' => $backups[1]->id]);
        Storage::disk('local')->assertMissing('site-backups/'.$backups[1]->id.'.tar.gz');
        $this->assertDatabaseHas('site_backups', ['id' => $other->id]);
    }

    public function test_site_backup_deletion_is_denied_to_members_and_unassigned_portal_managers(): void
    {
        [$site, $user] = $this->organizationSite();
        $backup = SiteBackup::create(['organization_id' => $site->organization_id, 'site_id' => $site->id,
            'site_environment_id' => $site->developmentEnvironment->id, 'worker_site_slug' => 'example',
            'site_slug' => $site->slug, 'environment' => 'development', 'state' => 'ready']);
        $user->organizations()->updateExistingPivot($site->organization_id, ['role' => 'member']);
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $page = route('user.organizations.sites.show', [$site->organization_id, $site->id]);
        $this->get($page)->assertOk()->assertDontSee('x-ref="confirmDeletion"', false);
        $this->delete($page.'/backups/'.$backup->id, ['confirmation' => 'delete'])->assertForbidden();
        $manager = PortalUser::firstOrFail();
        $manager->update(['role' => PortalRole::OrganizationManager]);
        $this->actingAs($manager, 'management');
        $portalPage = route('organizations.sites.show', [$site->organization_id, $site->id]);
        $this->delete($portalPage.'/backups/'.$backup->id, ['confirmation' => 'delete'])->assertNotFound();
        $manager->organizationAssignments()->create(['organization_id' => $site->organization_id]);
        $this->get($portalPage)->assertOk()->assertSee('action="'.$portalPage.'/backups/'.$backup->id.'"', false);
        $manager->update(['role' => PortalRole::ViewOnly]);
        $this->delete($portalPage.'/backups/'.$backup->id, ['confirmation' => 'delete'])->assertForbidden();
        $this->assertDatabaseHas('site_backups', ['id' => $backup->id]);
    }

    public function test_new_environment_copies_only_the_theme_on_the_existing_worker_and_is_not_imported_as_a_separate_site(): void
    {
        $site = $this->site();
        $childResult = null;
        Http::fake(function ($request) use (&$childResult) {
            if ($request->method() === 'POST') {
                $this->assertSame('site', $request['theme_source']);
                $this->assertSame('example', $request['source_site_slug']);
                $this->assertSame('example', $request['theme_slug']);
                $this->assertTrue($request['auto_port']);
                $childResult = [
                    'slug' => $request['slug'], 'theme_slug' => 'example', 'source_site_slug' => 'example',
                    'environment' => 'staging', 'title' => 'Example', 'port' => 45679,
                    'url' => 'http://localhost:45679', 'status' => 'provisioning', 'error' => null,
                ];

                return Http::response($childResult, 202);
            }

            return Http::response([$this->workerSite(), $childResult]);
        });
        $this->post("/management/sites/{$site->id}/environments", [
            'name' => 'staging', 'admin_user' => 'admin', 'admin_email' => 'admin@example.test',
            'password' => 'example-password', 'password_confirmation' => 'example-password',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $child = $site->environments()->where('name', 'staging')->firstOrFail();
        $this->assertTrue($child->worker_claim_confirmed);
        $this->assertSame(WorkerConnection::where('name', 'Local')->value('id'), $child->worker_connection_id);
        $this->assertSame(45679, $child->port);
        Queue::assertPushed(ReconcileSiteEnvironment::class, fn ($job) => $job->siteId === $site->id && $job->environmentId === $child->id);

        Livewire::test(SiteList::class)->assertHasNoErrors();
        $this->assertDatabaseCount('sites', 1);
        $this->assertDatabaseCount('site_environments', 2);
    }

    public function test_organization_environment_can_use_worker_localhost_without_cloudflare(): void
    {
        [$site, $user] = $this->organizationSite();
        Http::fake(['worker.example/v1/sites' => fn ($request) => Http::response([
            'slug' => $request['slug'], 'title' => 'Example', 'port' => 45679,
            'url' => 'http://localhost:45679', 'status' => 'provisioning',
        ], 202)]);
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $this->post("/user/organizations/{$site->organization_id}/sites/{$site->id}/environments", [
            'name' => 'staging', 'admin_user' => 'admin', 'admin_email' => 'admin@example.test',
            'password' => 'example-password', 'password_confirmation' => 'example-password',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $child = $site->environments()->where('name', 'staging')->firstOrFail();
        $this->assertSame('http://localhost:45679', $child->url);
        $this->assertFalse(SiteAddressClaim::where('site_environment_id', $child->id)->exists());
        Http::assertSent(fn ($request) => ! isset($request['public_url']) && $request['managed_ingress'] === false);
    }

    public function test_environment_creation_shows_a_localhost_label_without_automatic_domains(): void
    {
        [$site, $user] = $this->organizationSite();
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $this->get("/user/organizations/{$site->organization_id}/sites/{$site->id}/environments/create")->assertOk()
            ->assertSee('http://localhost (port assigned when created)')
            ->assertDontSee('name="public_url"', false)->assertDontSee('https://user.example');
        Http::assertNothingSent();
    }

    public function test_environment_creation_shows_vanity_as_a_label_when_no_custom_domain_is_available(): void
    {
        $site = $this->site();
        $this->enableDomainRouting($site);
        $path = "/management/sites/{$site->id}/environments/create";
        $this->get($path)->assertOk()->assertSee('https://example-stage.vanity.example</span>', false)
            ->assertDontSee('name="public_url"', false);
        $this->stage($site);
        $this->get($path)->assertOk()->assertSee('https://example.vanity.example</span>', false)
            ->assertDontSee('name="public_url"', false);
        Http::assertNothingSent();
    }

    public function test_environment_address_dropdown_only_offers_unused_verified_organization_domains(): void
    {
        [$site, $user, $available] = $this->organizationSite();
        $this->enableDomainRouting($site);
        foreach (['unverified', 'changed', 'claimed', 'reserved', 'assigned', 'pending'] as $name) {
            $domain = $site->organization->domains()->create(['hostname' => $name.'.example', 'verification_token' => str_repeat('v', 64)]);
            if ($name !== 'unverified') {
                $domain->forceFill(['verified_at' => now(), 'verified_hostname' => $name === 'changed' ? 'old.example' : $domain->hostname])->saveOrFail();
            }
            if ($name === 'claimed') {
                SiteAddressClaim::create(['hostname' => $domain->hostname, 'site_environment_id' => $site->developmentEnvironment->id]);
            } elseif ($name === 'reserved') {
                $domain->cloudflareHostname()->create(['zone_id' => str_repeat('b', 32), 'request_key' => '11111111-1111-4111-8111-111111111111', 'state' => 'creating']);
            } elseif ($name === 'assigned' || $name === 'pending') {
                $other = $site->organization->sites()->create(['slug' => $name, 'title' => $name]);
                $other->environments()->create(['name' => 'development', 'worker_site_slug' => $name, 'status' => 'provisioning',
                    $name === 'assigned' ? 'url' : 'pending_url' => 'https://'.$domain->hostname]);
            }
        }
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $domain = $other->domains()->create(['hostname' => 'foreign.example', 'verification_token' => str_repeat('v', 64)]);
        $domain->forceFill(['verified_at' => now(), 'verified_hostname' => $domain->hostname])->saveOrFail();
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $page = $this->get("/user/organizations/{$site->organization_id}/sites/{$site->id}/environments/create")->assertOk()
            ->assertSee('select name="public_url"', false)->assertDontSee('input name="public_url"', false)
            ->assertSee('value="https://'.$available->hostname.'"', false)
            ->assertSee('https://example-stage.vanity.example</option>', false);
        foreach (['unverified', 'changed', 'claimed', 'reserved', 'assigned', 'pending', 'foreign'] as $name) {
            $page->assertDontSee('https://'.$name.'.example');
        }
        Http::assertNothingSent();
    }

    public function test_environment_creation_rejects_forged_custom_addresses_before_provisioning(): void
    {
        [$site, $user] = $this->organizationSite();
        Integration::create(['provider' => 'cloudflare', 'enabled' => true,
            'settings' => ['automatic_domains' => true, 'base_domain' => 'vanity.example']]);
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $path = "/user/organizations/{$site->organization_id}/sites/{$site->id}/environments";
        foreach (['https://unverified.example', 'https://user.example/path', 'https://elsewhere.example'] as $url) {
            $this->post($path, ['name' => 'staging', 'public_url' => $url,
                'admin_user' => 'admin', 'admin_email' => 'admin@example.test',
                'password' => 'example-password', 'password_confirmation' => 'example-password'])
                ->assertSessionHasErrors('public_url');
        }
        $this->assertDatabaseCount('site_environments', 1);
        Http::assertNothingSent();
    }

    public function test_environment_creation_uses_the_selected_verified_custom_address(): void
    {
        [$site, $user, $domain] = $this->organizationSite();
        $this->enableDomainRouting($site);
        $this->dns($domain);
        Http::fake(['worker.example/v1/sites' => fn ($request) => Http::response([
            'slug' => $request['slug'], 'title' => 'Example', 'port' => 45679,
            'url' => $request['public_url'], 'status' => 'provisioning',
        ], 202)]);
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $this->post("/user/organizations/{$site->organization_id}/sites/{$site->id}/environments", [
            'name' => 'staging', 'public_url' => 'https://'.$domain->hostname,
            'admin_user' => 'admin', 'admin_email' => 'admin@example.test',
            'password' => 'example-password', 'password_confirmation' => 'example-password',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $child = $site->environments()->where('name', 'staging')->firstOrFail();
        $this->assertSame('https://'.$domain->hostname, $child->url);
        $this->assertDatabaseHas('site_address_claims', ['hostname' => $domain->hostname, 'site_environment_id' => $child->id]);
        Http::assertSent(fn ($request) => $request['public_url'] === 'https://'.$domain->hostname && $request['managed_ingress'] === false);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'api.cloudflare.com'));
    }

    public function test_environment_creation_defaults_to_the_selected_environments_vanity_address(): void
    {
        $site = $this->site();
        $workerId = $site->developmentEnvironment->worker_connection_id;
        $routing = Mockery::mock(CloudflareRouting::class);
        $routing->shouldReceive('siteUrl')->with('example', 'staging', $workerId)->andReturn('https://stage-example.vanity.example');
        $routing->shouldReceive('siteUrl')->with('example', 'production', $workerId)->andReturn('https://example.vanity.example');
        $routing->shouldReceive('ensureWorkerTunnel')->once()->with($workerId);
        $routing->shouldReceive('publishSite')->once()->withArgs(fn ($environment) => $environment->name === 'production'
            && $environment->url === 'https://example.vanity.example' && $environment->worker_claim_confirmed);
        $this->app->instance(CloudflareRouting::class, $routing);
        Http::fake(['127.0.0.1:8081/v1/sites' => fn ($request) => Http::response([
            'slug' => $request['slug'], 'title' => 'Example', 'port' => 45679,
            'url' => $request['public_url'], 'status' => 'provisioning',
        ], 202)]);
        $this->post("/management/sites/{$site->id}/environments", [
            'name' => 'production', 'admin_user' => 'admin', 'admin_email' => 'admin@example.test',
            'password' => 'example-password', 'password_confirmation' => 'example-password',
        ])->assertRedirect()->assertSessionHasNoErrors();
        Http::assertSent(fn ($request) => $request['public_url'] === 'https://example.vanity.example' && $request['managed_ingress'] === true);
    }

    public function test_invalid_vanity_configuration_disables_creation_instead_of_showing_localhost(): void
    {
        $site = $this->site();
        $this->enableDomainRouting($site, 'invalid_domain');
        $this->get("/management/sites/{$site->id}/environments/create")->assertOk()
            ->assertSee('Site address: unavailable')->assertSee('<fieldset disabled>', false)
            ->assertDontSee('Start development')->assertDontSee('http://localhost (port assigned when created)</span>', false);
        Http::assertNothingSent();
    }

    public function test_environment_removal_controls_only_offer_confirmed_permanent_deletion(): void
    {
        [$site, $user] = $this->organizationSite();
        config(['aeris.user_site_provisioning_enabled' => true]);
        $managementPath = "/management/organizations/{$site->organization_id}/sites/{$site->id}";
        $this->get($managementPath)->assertOk()
            ->assertSee('x-ref="confirmDelete"', false)
            ->assertSee('Type example to confirm')->assertSee('name="confirmation" required', false)
            ->assertSee('Permanently delete site')->assertDontSee('Remove containers (keep data)');

        $site->environments()->create([
            'name' => 'staging', 'worker_site_slug' => 'example-stage', 'worker_claim_confirmed' => true,
            'worker_connection_id' => $site->developmentEnvironment->worker_connection_id,
            'status' => 'ready', 'port' => 18083, 'url' => 'https://staging.example.test',
        ]);
        $response = $this->get($managementPath)->assertOk()
            ->assertSee('Type example-stage to confirm')->assertSee('Delete environment')
            ->assertSee('not the other environments or site record')->assertDontSee('Remove containers (keep data)');
        $this->assertSame(1, substr_count($response->getContent(), 'x-ref="confirmDelete"'));
        $document = new \DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $this->assertTrue($document->loadHTML($response->getContent()));
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $xpath = new \DOMXPath($document);
        $rootDelete = $xpath->query("//section[@id='environment-{$site->developmentEnvironment->id}']//div[contains(@class, 'environment-actions')]/button[@aria-label='Delete site: Development']");
        $childDelete = $xpath->query("//div[contains(@class, 'environment-actions')]/button[@aria-label='Delete environment: Staging']");
        $this->assertCount(1, $rootDelete);
        $this->assertCount(1, $childDelete);
        $this->assertTrue($rootDelete->item(0)->hasAttribute('disabled'));
        $this->assertSame('Remove other environments first.', $rootDelete->item(0)->getAttribute('title'));
        $this->assertFalse($childDelete->item(0)->hasAttribute('disabled'));
        $response->assertDontSee('>Remove environment</button>', false);

        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()])
            ->get("/user/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk()
            ->assertSee('Type example to confirm')->assertSee('Delete environment')
            ->assertDontSee('Remove containers (keep data)');
    }

    public function test_local_portal_can_rotate_automation_key_without_enabling_ssh(): void
    {
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        Http::fake(['127.0.0.1:8081/v1/sites/example/ssh/automation' => function ($request) {
            $this->assertFalse($request['enable']);

            return Http::response($this->sshStatus() + ['automation_fingerprint' => SiteSshCredential::firstOrFail()->fingerprint]);
        }]);
        $path = "/management/sites/{$site->id}/environments/{$environment->id}/ssh";
        $this->get("/management/sites/{$site->id}")->assertOk()
            ->assertSee('Rotate automation key')->assertDontSee('SSH settings')->assertDontSee('name="public_keys"', false);
        $this->get($path)->assertNotFound();
        $this->put($path, ['public_keys' => 'ssh-ed25519 example'])->assertNotFound();
        $this->delete($path)->assertNotFound();
        $this->post($path.'/rotate')->assertRedirect()->assertSessionHasNoErrors();
        Http::assertSentCount(1);
        $this->assertSame('ready', SiteSshCredential::firstOrFail()->state);
        SiteSyncRun::create(['site_id' => $site->id, 'source' => 'development', 'destination' => 'staging', 'state' => 'queued']);
        $this->get("/management/sites/{$site->id}")->assertSee('disabled>Rotate automation key', false);
        $this->post($path.'/rotate')->assertRedirect()->assertSessionHasErrors('ssh');
        Http::assertSentCount(1);
    }

    public function test_organization_owner_can_create_an_administrator_only_in_the_selected_environment(): void
    {
        [$site, $user] = $this->organizationSite();
        $child = $this->stage($site);
        $path = "/user/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$child->id}/wordpress-administrators";
        $credentials = ['username' => 'new-admin', 'email' => 'new@example.test',
            'password' => 'secure-password-123', 'password_confirmation' => 'secure-password-123'];
        Http::fake(['worker.example/v1/sites/example-stage/wordpress-administrators' => Http::response(['status' => 'created'], 201)]);
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $this->get("/user/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk()
            ->assertSee('aria-label="Add WordPress administrator: Staging"', false);
        $this->get("$path/create")->assertOk()->assertSee('Example / Staging')->assertSee('full control')
            ->assertSee('name="password_confirmation"', false);
        $this->post($path, $credentials)->assertRedirect("/user/organizations/{$site->organization_id}/sites/{$site->id}#environment-{$child->id}")
            ->assertSessionHas('status')->assertSessionHasNoErrors();
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && str_ends_with($request->url(), '/v1/sites/example-stage/wordpress-administrators')
            && $request['username'] === $credentials['username'] && $request['email'] === $credentials['email']
            && $request['password'] === $credentials['password'] && ! isset($request['password_confirmation']));
        $this->assertStringNotContainsString($credentials['password'], $child->fresh()->toJson());
    }

    public function test_administrator_creation_checks_access_status_and_feature_flag(): void
    {
        [$site, $user] = $this->organizationSite();
        $environment = $site->developmentEnvironment;
        $path = "/user/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/wordpress-administrators";
        $credentials = ['username' => 'new-admin', 'email' => 'new@example.test',
            'password' => 'secure-password-123', 'password_confirmation' => 'secure-password-123'];
        Http::fake();
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $user->organizations()->updateExistingPivot($site->organization_id, ['role' => 'viewer']);
        $this->get("$path/create")->assertForbidden();
        $this->post($path, $credentials)->assertForbidden();
        $user->organizations()->updateExistingPivot($site->organization_id, ['role' => 'admin']);
        config(['aeris.user_site_provisioning_enabled' => false]);
        $this->get("$path/create")->assertNotFound();
        $this->post($path, $credentials)->assertNotFound();
        config(['aeris.user_site_provisioning_enabled' => true]);
        $other = Site::create(['title' => 'Other', 'slug' => 'other']);
        $otherEnvironment = $other->environments()->create(['name' => 'development', 'worker_site_slug' => 'other', 'status' => 'ready']);
        $this->post("/user/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$otherEnvironment->id}/wordpress-administrators", $credentials)->assertNotFound();
        $environment->update(['status' => 'stopped']);
        $this->get("$path/create")->assertSee('Start this environment');
        $this->post($path, $credentials)->assertStatus(409);
        $environment->update(['status' => 'ready', 'worker_action_pending' => 'stop']);
        $this->post($path, $credentials)->assertStatus(409);
        $environment->update(['worker_action_pending' => null]);
        SiteSyncRun::create(['site_id' => $site->id, 'source' => 'development', 'destination' => 'staging', 'state' => 'running']);
        $this->get("$path/create")->assertSee('synchronization to finish');
        $this->post($path, $credentials)->assertStatus(409);
        Http::assertNothingSent();
    }

    public function test_administrator_creation_never_repopulates_passwords_and_reports_uncertain_or_duplicate_results(): void
    {
        [$site, $user] = $this->organizationSite();
        $environment = $site->developmentEnvironment;
        $path = "/user/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/wordpress-administrators";
        $credentials = ['username' => 'new-admin', 'email' => 'new@example.test',
            'password' => 'secure-password-123', 'password_confirmation' => 'secure-password-123'];
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $calls = 0;
        Http::fake(function () use (&$calls) {
            return match ($calls++) {
                0 => Http::response(['error' => 'wordpress_user_exists'], 409),
                1 => Http::response('invalid details', 400),
                2 => Http::response(['status' => 'unexpected'], 201),
                default => throw new ConnectionException('timeout'),
            };
        });
        $this->from("$path/create")->post($path, $credentials)->assertRedirect()
            ->assertSessionHasErrors(['wordpress_admin' => 'That username or email is already in use in this environment. Existing accounts were not changed.'])
            ->assertSessionMissing('_old_input.password')->assertSessionMissing('_old_input.password_confirmation');
        $this->from("$path/create")->post($path, $credentials)->assertRedirect()
            ->assertSessionHasErrors(['wordpress_admin' => 'WordPress did not accept the username or email address. Check the details and try again.']);
        $this->from("$path/create")->post($path, $credentials)->assertRedirect()
            ->assertSessionHasErrors(['wordpress_admin' => LegacyMessage::text('We could not confirm whether the administrator was created. Check WordPress before trying again, or contact your portal administrator for help.')]);
        $this->from("$path/create")->post($path, $credentials)->assertRedirect()
            ->assertSessionHasErrors(['wordpress_admin' => LegacyMessage::text('We could not confirm whether the administrator was created. Check WordPress before trying again, or contact your portal administrator for help.')])
            ->assertSessionMissing('_old_input.password')->assertSessionMissing('_old_input.password_confirmation');
        $this->from("$path/create")->post($path, array_replace($credentials, ['password_confirmation' => 'different']))->assertSessionHasErrors('password')
            ->assertSessionMissing('_old_input.password')->assertSessionMissing('_old_input.password_confirmation');
    }

    public function test_portal_site_managers_are_scoped_for_wordpress_administrator_creation(): void
    {
        [$site] = $this->organizationSite();
        $environment = $site->developmentEnvironment;
        $path = "/management/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/wordpress-administrators";
        $credentials = ['username' => 'new-admin', 'email' => 'new@example.test',
            'password' => 'secure-password-123', 'password_confirmation' => 'secure-password-123'];
        $manager = PortalUser::create(['name' => 'Assigned', 'email' => 'assigned@example.test',
            'password' => 'example-password', 'role' => PortalRole::OrganizationManager]);
        $manager->organizationAssignments()->create(['organization_id' => $site->organization_id]);
        Http::fake(['worker.example/*' => Http::response(['status' => 'created'], 201)]);
        $this->actingAs($manager, 'management')->withSession(['auth.password_confirmed_at' => time()]);
        $this->get("$path/create")->assertOk();
        $this->post($path, $credentials)->assertRedirect()->assertSessionHasNoErrors();
        $manager->organizationAssignments()->delete();
        $this->get("$path/create")->assertNotFound();
        $this->post($path, $credentials)->assertNotFound();
        $manager->update(['role' => PortalRole::ViewOnly]);
        $this->actingAs($manager->fresh(), 'management');
        $this->get("$path/create")->assertForbidden();
        $this->post($path, $credentials)->assertForbidden();
        Http::assertSentCount(1);
    }

    public function test_super_admin_can_add_an_administrator_to_a_local_environment(): void
    {
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        $path = "/management/sites/{$site->id}/environments/{$environment->id}/wordpress-administrators";
        Http::fake(['127.0.0.1:8081/*' => Http::response(['status' => 'created'], 201)]);
        $this->get("$path/create")->assertOk()->assertSee('Example / Development');
        $this->post($path, ['username' => 'new-admin', 'email' => 'new@example.test',
            'password' => 'secure-password-123', 'password_confirmation' => 'secure-password-123'])
            ->assertRedirect()->assertSessionHasNoErrors();
        Http::assertSentCount(1);
    }

    public function test_local_site_hosting_card_and_repair_are_available_to_portal_admins(): void
    {
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        $deployment = CloudflareDeployment::create([
            'worker_key' => 'default', 'account_id' => str_repeat('a', 32), 'zone_id' => str_repeat('b', 32),
            'name' => 'test', 'tunnel_id' => '12345678-1234-1234-1234-123456789abc', 'state' => 'running',
        ]);
        $route = $deployment->routes()->create([
            'site_environment_id' => $environment->id, 'kind' => 'site', 'hostname' => 'dev.example.vanity.example',
            'origin' => 'http://localhost:18082', 'state' => 'configured',
        ]);
        $routing = Mockery::mock(CloudflareRouting::class);
        $routing->shouldReceive('reconcile')->once()->withArgs(fn ($argument) => $argument->id === $route->id);
        $this->app->instance(CloudflareRouting::class, $routing);
        $this->get("/management/sites/{$site->id}")->assertOk()
            ->assertDontSee('Repair site routing')->assertDontSee('Remove vanity route');
        $this->post("/management/sites/{$site->id}/environments/{$environment->id}/routes/reconcile")
            ->assertRedirect()->assertSessionHasNoErrors();
    }

    /**
     * Delete an authorized child environment and its owned route.
     *
     * @return void
     */
    public function test_customer_confirms_child_deletion_and_cleans_owned_routing(): void
    {
        [$site, $user] = $this->organizationSite();
        $child = $this->stage($site);
        [$deployment, $route] = $this->deletionRouting($child);
        config(['aeris.user_site_provisioning_enabled' => true]);
        $this->fakeDeletionRouting($route);
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $sitePath = "/user/organizations/{$site->organization_id}/sites/{$site->id}";
        $deletePath = "$sitePath/environments/{$child->id}";
        $this->get($sitePath)->assertOk()->assertSee('Type example to confirm')
            ->assertDontSee('example-stage');
        $this->delete($deletePath, ['confirmation' => 'wrong'])->assertSessionHasErrors('confirmation');
        $this->from($deletePath)->delete($deletePath, ['confirmation' => $site->slug])->assertRedirect($sitePath)->assertSessionHasNoErrors();
        Http::assertSent(fn ($request) => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/v1/sites/example-stage') && $request['confirmation'] === 'example-stage');
        $this->assertModelMissing($child);
        $this->assertModelMissing($route);
        $this->assertModelExists($deployment);
    }

    /**
     * Remove a local site's current vanity route before deleting worker data.
     *
     * @return void
     */
    public function test_local_site_deletion_cleans_owned_vanity_route_and_preserves_tunnel(): void
    {
        $site = $this->site();
        [$deployment, $route] = $this->deletionRouting($site->developmentEnvironment);
        $this->fakeDeletionRouting($route);
        $path = "/management/sites/{$site->id}";
        $this->delete($path, ['confirmation' => 'wrong'])->assertSessionHasErrors('confirmation');
        Http::assertNothingSent();
        $this->delete($path, ['confirmation' => 'example'])->assertSessionHasNoErrors();
        $this->assertModelMissing($site);
        $this->assertModelMissing($route);
        $this->assertModelExists($deployment);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/v1/sites/example/ingress')
            && $request->method() === 'DELETE' && $request['hostname'] === $route->hostname);
        Http::assertSent(fn ($request) => $request->method() === 'PUT' && str_contains($request->url(), '/configurations')
            && in_array(['hostname' => 'unrelated.example', 'service' => 'http://localhost:9999'], $request['config']['ingress'], true));
    }

    /**
     * Refuse to delete a DNS record whose ownership marker changed.
     *
     * @return void
     */
    public function test_local_site_deletion_retains_foreign_dns_and_site(): void
    {
        $site = $this->site();
        [, $route] = $this->deletionRouting($site->developmentEnvironment);
        Http::fake(['api.cloudflare.com/*' => Http::response(['success' => true, 'result' => [[
            'id' => str_repeat('c', 32), 'name' => $route->hostname, 'type' => 'CNAME',
            'content' => $route->deployment->tunnel_id.'.cfargotunnel.com', 'comment' => 'customer-owned',
        ]]])]);
        $this->delete("/management/sites/{$site->id}", ['confirmation' => 'example'])->assertSessionHasErrors('worker');
        $this->assertModelExists($site);
        $this->assertSame('cleanup_deleting', $route->fresh()->state);
        $this->assertNull($site->developmentEnvironment->fresh()->worker_action_pending);
        Http::assertNotSent(fn ($request) => $request->method() === 'DELETE');
    }

    /**
     * Do not race a separately started route deletion.
     *
     * @return void
     */
    public function test_site_deletion_does_not_overlap_a_manual_route_deletion(): void
    {
        $site = $this->site();
        [, $route] = $this->deletionRouting($site->developmentEnvironment);
        $route->update(['state' => 'deleting']);
        Http::fake();
        $this->delete("/management/sites/{$site->id}", ['confirmation' => 'example'])->assertSessionHasErrors('worker');
        $this->assertModelExists($site);
        $this->assertSame('deleting', $route->fresh()->state);
        $this->assertNull($site->developmentEnvironment->fresh()->worker_action_pending);
        Http::assertNothingSent();
    }

    /**
     * Retain the site when custom hostname creation has an unknown outcome.
     *
     * @return void
     */
    public function test_organization_site_deletion_retains_unknown_custom_hostname(): void
    {
        [$site, $user, $domain] = $this->organizationSite();
        $environment = $site->developmentEnvironment;
        [$deployment, $route] = $this->deletionRouting($environment);
        $domain->cloudflareHostname()->create([
            'zone_id' => $deployment->zone_id, 'request_key' => '22222222-2222-4222-8222-222222222222',
            'state' => 'creating', 'site_environment_id' => $environment->id, 'target_hostname' => $route->hostname,
        ]);
        $this->fakeDeletionRouting($route);
        config(['aeris.user_site_provisioning_enabled' => true]);
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $this->delete("/user/organizations/{$site->organization_id}/sites/{$site->id}", ['confirmation' => 'example'])
            ->assertSessionHasErrors('worker');
        $this->assertModelExists($site);
        $this->assertModelExists($route);
        $this->assertFalse($environment->fresh()->worker_deletion_pending);
        $this->assertNull($environment->fresh()->worker_action_pending);
        Http::assertNotSent(fn ($request) => $request->method() === 'DELETE');
    }

    /**
     * Retry an uncertain provider deletion without repeating a worker deletion.
     *
     * @return void
     */
    public function test_organization_site_deletion_retries_prepared_hostname_cleanup_after_timeout(): void
    {
        [$site, $user, $domain] = $this->organizationSite();
        $environment = $site->developmentEnvironment;
        [$deployment, $route] = $this->deletionRouting($environment);
        $customRoute = $deployment->routes()->create([
            'site_environment_id' => $environment->id, 'kind' => 'custom', 'hostname' => $domain->hostname,
            'origin' => $route->origin, 'state' => 'configured',
        ]);
        $resource = $domain->cloudflareHostname()->create([
            'zone_id' => $deployment->zone_id, 'request_key' => '22222222-2222-4222-8222-222222222222',
            'state' => 'recorded', 'site_environment_id' => $environment->id, 'target_hostname' => $route->hostname,
        ]);
        $resource->forceFill(['remote_id' => '11111111-1111-4111-8111-111111111111'])->saveOrFail();
        $environment->update(['url' => 'https://'.$domain->hostname]);
        $this->fakeDeletionRouting($route, $domain->hostname, true);
        config(['aeris.user_site_provisioning_enabled' => true]);
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $path = "/user/organizations/{$site->organization_id}/sites/{$site->id}";
        $this->delete($path, ['confirmation' => 'example'])->assertSessionHasErrors('worker');
        $this->assertSame('cleanup_deleting', $resource->fresh()->state);
        $this->assertFalse($environment->fresh()->worker_deletion_pending);
        $this->assertNull($environment->fresh()->worker_action_pending);
        $this->assertModelExists($site);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/v1/sites/example'));
        $this->delete($path, ['confirmation' => 'example'])->assertSessionHasNoErrors();
        $this->assertModelMissing($site);
        $this->assertModelMissing($route);
        $this->assertModelMissing($customRoute);
        $this->assertModelMissing($resource);
        $this->assertModelExists($domain);
        $this->assertNotNull($domain->fresh()->verified_at);
        $this->assertModelExists($deployment);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/dns_records') && ($request['name'] ?? null) === $domain->hostname);
    }

    /**
     * Resume an uncertain approved migration cleanup without deleting source data.
     *
     * @return void
     */
    public function test_local_migration_cleanup_retries_custom_timeout_and_preserves_source_fence(): void
    {
        [$site, $environment, $domain, $deployment, $route, $customRoute, $hostname, $recovery] = $this->migrationCleanupFixture();
        $this->fakeDeletionRouting($route, $domain->hostname, true);
        $cleanup = app(EnvironmentDeletionCleanup::class);
        try {
            $cleanup->removeForMigration($recovery);
            $this->fail('An uncertain custom-hostname deletion was accepted.');
        } catch (CloudflareOperationException $exception) {
            $this->assertSame('recorded', $hostname->fresh()->state);
        }
        $this->assertSame('recovery:'.$recovery->id, $environment->fresh()->worker_action_pending);
        $this->assertFalse($environment->fresh()->worker_deletion_pending);
        $this->assertModelExists($route);
        $cleanup->removeForMigration($recovery);
        $cleanup->removeForMigration($recovery);
        $this->assertTrue($recovery->fresh()->routing['local_cleanup_complete']);
        $this->assertModelMissing($route);
        $this->assertModelMissing($customRoute);
        $this->assertModelMissing($hostname);
        $this->assertModelExists($deployment);
        $this->assertModelExists($domain);
        $this->assertNotNull($domain->fresh()->verified_at);
        $this->assertModelExists($site);
        $this->assertSame($environment->worker_connection_id, $environment->fresh()->worker_connection_id);
        $this->assertSame('recovery:'.$recovery->id, $environment->fresh()->worker_action_pending);
        $this->assertFalse($environment->fresh()->worker_deletion_pending);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/v1/sites/example'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/dns_records')
            && ($request['name'] ?? null) === $domain->hostname);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/v1/sites/example/ingress'));
        Http::assertSent(fn ($request) => $request->method() === 'PUT' && str_contains($request->url(), '/configurations')
            && in_array(['hostname' => 'unrelated.example', 'service' => 'http://localhost:9999'], $request['config']['ingress'], true));
    }

    /**
     * Recover remote partial cleanup when a later owned DNS deletion times out.
     *
     * @return void
     */
    public function test_local_migration_cleanup_retries_after_partial_dns_deletion(): void
    {
        [$site, $environment, $domain, $deployment, $route, $customRoute, $hostname, $recovery] = $this->migrationCleanupFixture();
        $this->fakeDeletionRouting($route, $domain->hostname, false, true);
        $cleanup = app(EnvironmentDeletionCleanup::class);
        try {
            $cleanup->removeForMigration($recovery);
            $this->fail('An uncertain DNS deletion was accepted.');
        } catch (CloudflareOperationException $exception) {
            $this->assertModelExists($route);
            $this->assertModelExists($customRoute);
            $this->assertModelExists($hostname);
        }
        $this->assertSame('recovery:'.$recovery->id, $environment->fresh()->worker_action_pending);
        $this->assertFalse($environment->fresh()->worker_deletion_pending);
        $cleanup->removeForMigration($recovery);
        $this->assertModelMissing($route);
        $this->assertModelMissing($customRoute);
        $this->assertModelMissing($hostname);
        $this->assertTrue($recovery->fresh()->routing['local_cleanup_complete']);
        $this->assertModelExists($site);
        $this->assertModelExists($deployment);
    }

    /**
     * Retry an unconfirmed worker ingress release without deleting the source site.
     *
     * @return void
     */
    public function test_local_migration_cleanup_retries_worker_ingress_release_timeout(): void
    {
        [$site, $environment, $domain, $deployment, $route, $customRoute, $hostname, $recovery] = $this->migrationCleanupFixture();
        $this->fakeDeletionRouting($route, $domain->hostname, false, false, true);
        $cleanup = app(EnvironmentDeletionCleanup::class);
        try {
            $cleanup->removeForMigration($recovery);
            $this->fail('An uncertain worker ingress release was accepted.');
        } catch (RuntimeException $exception) {
            $this->assertModelExists($route);
            $this->assertModelExists($hostname);
        }
        $this->assertSame('recovery:'.$recovery->id, $environment->fresh()->worker_action_pending);
        $cleanup->removeForMigration($recovery);
        $this->assertModelMissing($route);
        $this->assertModelMissing($customRoute);
        $this->assertModelMissing($hostname);
        $this->assertFalse($environment->fresh()->worker_deletion_pending);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/v1/sites/example'));
    }

    /**
     * Reject stale approval, changed placement, incomplete restore and a non-local worker.
     *
     * @return void
     */
    public function test_local_migration_cleanup_rejects_changed_approval_or_placement(): void
    {
        [$site, $environment, $domain, $deployment, $route, $customRoute, $hostname, $recovery, $destination] = $this->migrationCleanupFixture();
        Http::fake();
        $cleanup = app(EnvironmentDeletionCleanup::class);
        $destination->forceFill(['cloudflare_enabled' => true])->saveOrFail();
        try {
            $cleanup->removeForMigration($recovery);
            $this->fail('A Cloudflare destination was accepted.');
        } catch (CloudflareOperationException $exception) {
            $this->assertModelExists($route);
        }
        $destination->forceFill(['cloudflare_enabled' => false])->saveOrFail();
        $environment->update(['port' => $environment->port + 1]);
        try {
            $cleanup->removeForMigration($recovery);
            $this->fail('A changed source placement was accepted.');
        } catch (CloudflareOperationException $exception) {
            $this->assertModelExists($customRoute);
        }
        $environment->update(['port' => $environment->port - 1]);
        $entries = $recovery->environments;
        $entries[0]['cleaned'] = false;
        $recovery->update(['environments' => $entries]);
        try {
            $cleanup->removeForMigration($recovery);
            $this->fail('An incomplete destination was accepted.');
        } catch (CloudflareOperationException $exception) {
            $this->assertModelExists($hostname);
        }
        $entries[0]['cleaned'] = true;
        $recovery->update(['environments' => $entries]);
        $route->update(['origin' => 'http://localhost:9999']);
        try {
            $cleanup->removeForMigration($recovery);
            $this->fail('A changed route reservation was accepted.');
        } catch (CloudflareOperationException $exception) {
            $this->assertModelExists($route);
        }
        $route->update(['origin' => 'http://localhost:'.$environment->port]);
        $recovery->update(['state' => 'failed']);
        try {
            $cleanup->removeForMigration($recovery);
            $this->fail('A failed migration was accepted.');
        } catch (CloudflareOperationException $exception) {
            $this->assertModelExists($site);
        }
        $recovery->update(['state' => 'running']);
        $stale = $recovery->fresh();
        $routing = $recovery->routing;
        $routing['manual'] = true;
        $recovery->update(['routing' => $routing]);
        try {
            $cleanup->removeForMigration($stale);
            $this->fail('A stale migration snapshot was accepted.');
        } catch (CloudflareOperationException $exception) {
            $this->assertModelExists($route);
        }
        $this->assertSame('recovery:'.$recovery->id, $environment->fresh()->worker_action_pending);
        Http::assertNothingSent();
    }

    public function test_child_deletion_redirects_to_the_site_when_remaining_configuration_cannot_be_updated(): void
    {
        $site = $this->site();
        $child = $this->stage($site);
        Http::fake([
            '*/v1/sites/example-stage' => Http::response(['status' => 'deleted']),
            '*/v1/sites/example/environment-config' => Http::response(['message' => 'Configuration unavailable'], 503),
        ]);
        $path = "/management/sites/{$site->id}";
        $this->from("$path/environments/{$child->id}")
            ->delete("$path/environments/{$child->id}", ['confirmation' => $child->worker_site_slug])
            ->assertRedirect($path)->assertSessionHasErrors('sync_templates');
        $this->assertModelMissing($child);
        $this->get($path)->assertOk();
    }

    public function test_address_change_is_unavailable_without_automatic_cloudflare_routing(): void
    {
        [$site, $user] = $this->organizationSite();
        $environment = $site->developmentEnvironment;
        Http::fake();
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $sitePath = "/user/organizations/{$site->organization_id}/sites/{$site->id}";
        $input = [
            'expected_url' => $environment->url, 'public_url' => 'https://www.user.example',
            'confirmation' => 'www.user.example',
        ];
        $integration = Integration::create(['provider' => 'cloudflare', 'enabled' => false, 'settings' => ['automatic_domains' => true]]);
        foreach ([false, true] as $enabled) {
            $integration->update(['enabled' => $enabled, 'settings' => ['automatic_domains' => ! $enabled]]);
            $this->get($sitePath)->assertOk()->assertDontSee('Change site address');
            $this->put("$sitePath/environments/{$environment->id}/address", $input)
                ->assertRedirect()->assertSessionHasErrors('public_url');
        }
        $environment->refresh();
        $this->assertSame('https://dev.example.vanity.example', $environment->url);
        $this->assertNull($environment->worker_action_pending);
        $this->assertDatabaseHas('site_address_claims', ['hostname' => 'dev.example.vanity.example', 'site_environment_id' => $environment->id]);
        $this->assertDatabaseMissing('site_address_claims', ['hostname' => 'www.user.example']);
        Http::assertNothingSent();
    }

    public function test_lost_address_response_retains_the_reservation_and_can_be_confirmed_without_repeating_the_mutation(): void
    {
        [$site] = $this->organizationSite();
        $environment = $site->developmentEnvironment;
        $this->enableDomainRouting($site);
        $deployment = CloudflareDeployment::create([
            'worker_key' => 'worker:'.$environment->worker_connection_id, 'worker_connection_id' => $environment->worker_connection_id,
            'account_id' => str_repeat('b', 32), 'zone_id' => str_repeat('a', 32), 'state' => 'running',
            'name' => 'test', 'tunnel_id' => '12345678-1234-1234-1234-123456789abc',
        ]);
        $deployment->routes()->create(['site_environment_id' => $environment->id, 'kind' => 'site',
            'hostname' => 'custom.example', 'origin' => 'http://localhost:18082', 'state' => 'configured']);
        Http::fake(['worker.example/v1/sites/example/address' => fn () => throw new ConnectionException('timeout')]);
        $path = "/management/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/address";
        $this->put($path, [
            'expected_url' => $environment->url, 'public_url' => 'https://custom.example',
            'confirmation' => 'custom.example',
        ])->assertSessionHasErrors('address');
        $environment->refresh();
        $this->assertSame('address', $environment->worker_action_pending);
        $this->assertSame('https://custom.example', $environment->pending_url);
        $this->assertSame('https://dev.example.vanity.example', $environment->url);
        Http::fake(['worker.example/v1/sites/example' => Http::response(array_replace($this->workerSite(), ['url' => 'https://custom.example']))]);
        $this->post($path.'/reconcile')->assertRedirect()->assertSessionHas('status');
        $this->assertSame('https://custom.example', $environment->fresh()->url);
        $this->assertNull($environment->fresh()->worker_action_pending);
        Http::assertNotSent(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/address'));
    }

    public function test_environment_mutations_are_scoped_and_users_cannot_select_another_worker(): void
    {
        [$site, $user] = $this->organizationSite();
        $environment = $site->developmentEnvironment;
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $path = "/user/organizations/{$site->organization_id}/sites/{$site->id}/environments";
        $this->post($path, [
            'name' => 'staging', 'worker_connection_id' => 999, 'admin_user' => 'admin',
            'admin_email' => 'admin@example.test', 'password' => 'example-password', 'password_confirmation' => 'example-password',
        ])->assertSessionHasErrors('worker_connection_id');
        $other = Site::create(['title' => 'Other', 'slug' => 'other']);
        $otherEnvironment = $other->environments()->create(['name' => 'development', 'worker_site_slug' => 'other', 'status' => 'ready']);
        $this->put($path."/{$otherEnvironment->id}/ssh", ['public_keys' => 'ssh-ed25519 example'])->assertNotFound();
        $user->organizations()->updateExistingPivot($site->organization_id, ['role' => 'viewer']);
        $this->put($path."/{$environment->id}/address", [])->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_safe_forward_policy_is_applied_after_provisioning_without_synchronizing_data(): void
    {
        $site = $this->site();
        $site->forceFill(['sync_templates' => SiteEnvironmentOperations::defaultTemplates()])->saveOrFail();
        Http::fake([
            '127.0.0.1:8081/v1/sites/example' => Http::response($this->workerSite()),
            '127.0.0.1:8081/v1/sites/example/environment-config' => Http::response([
                'configured' => true, 'environments' => ['development'], 'pending' => [],
            ]),
        ]);
        (new ReconcileSiteEnvironment($site->id, $site->developmentEnvironment->id))->handle(app(SiteEnvironmentOperations::class));
        $this->assertNotNull($site->fresh()->sync_applied_at);
        Http::assertSent(fn ($request) => $request->method() === 'PUT'
            && $request['sync_templates']['development_to_staging'] === ['theme' => true]
            && $request['sync_templates']['staging_to_production'] === ['theme' => true]);
        Http::assertSentCount(2);
    }

    public function test_operator_recovers_a_completed_lifecycle_without_repeating_the_mutation(): void
    {
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        $environment->update(['worker_action_pending' => 'stop']);
        Http::fake(['127.0.0.1:8081/v1/sites' => Http::response([array_replace($this->workerSite(), ['status' => 'stopped'])])]);
        $this->post("/management/sites/{$site->id}/environments/{$environment->id}/recover",
            ['confirmation' => 'example', 'inspected' => '1'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull($environment->fresh()->worker_action_pending);
        $this->assertSame('stopped', $environment->fresh()->status);
        Http::assertSent(fn ($request) => $request->method() === 'GET');
        Http::assertSentCount(1);
    }

    public function test_operator_only_releases_an_inspected_missing_child_and_preserves_a_worker_owned_reservation(): void
    {
        $site = $this->site();
        $child = $site->environments()->create(['name' => 'staging', 'worker_site_slug' => 'example-stage',
            'worker_connection_id' => $site->developmentEnvironment->worker_connection_id,
            'worker_claim_confirmed' => false, 'status' => 'unknown']);
        Http::fakeSequence()->push([$this->workerSite()])->push([
            array_replace($this->workerSite(), ['slug' => 'example-stage']),
        ]);
        $this->post("/management/sites/{$site->id}/environments/{$child->id}/recover",
            ['confirmation' => 'example-stage', 'inspected' => '1'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertModelMissing($child);
        $child = $site->environments()->create(['name' => 'staging', 'worker_site_slug' => 'example-stage',
            'worker_connection_id' => $site->developmentEnvironment->worker_connection_id,
            'worker_claim_confirmed' => false, 'status' => 'unknown']);
        $this->post("/management/sites/{$site->id}/environments/{$child->id}/recover",
            ['confirmation' => 'example-stage', 'inspected' => '1'])->assertRedirect()->assertSessionHasErrors('recovery');
        $this->assertModelExists($child);
        Http::assertSentCount(2);
    }

    public function test_managed_jobs_reject_visibility_timeouts_that_could_duplicate_long_worker_operations(): void
    {
        config(['queue.connections.database.retry_after' => 180]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('retry_after must exceed 180');
        (new ReconcileSiteEnvironment(1, 1))->onConnection('database')->handle(app(SiteEnvironmentOperations::class));
    }

    public function test_local_site_deletion_retains_its_pending_fence_on_timeout_and_recovers_verified_absence(): void
    {
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        Http::fake([
            '127.0.0.1:8081/v1/sites/example' => function () use ($environment) {
                $this->assertTrue($environment->fresh()->worker_deletion_pending);
                throw new ConnectionException('Unknown deletion outcome');
            },
            '127.0.0.1:8081/v1/sites' => Http::response([]),
        ]);
        $this->delete("/management/sites/{$site->id}", ['confirmation' => 'example'])
            ->assertRedirect()->assertSessionHasErrors('worker');
        $this->assertTrue($environment->fresh()->worker_deletion_pending);
        $this->post("/management/sites/{$site->id}/environments", [
            'name' => 'staging', 'admin_user' => 'admin', 'admin_email' => 'admin@example.test',
            'password' => 'example-password', 'password_confirmation' => 'example-password',
        ])->assertStatus(409);
        $this->post("/management/sites/{$site->id}/environments/{$environment->id}/recover",
            ['confirmation' => 'example', 'inspected' => '1'])->assertRedirect('/management/sites')->assertSessionHasNoErrors();
        $this->assertModelMissing($site);
        $this->assertModelMissing($environment);
    }

    public function test_operator_can_release_an_inspected_vanity_only_organization_reservation_without_a_domain_record(): void
    {
        [$site] = $this->organizationSite();
        $site->developmentEnvironment->update(['worker_claim_confirmed' => false]);
        $this->post("/management/organizations/{$site->organization_id}/sites/{$site->id}/release-reservation",
            ['confirmation' => 'example', 'inspected' => '1'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertModelMissing($site);
        Http::assertNothingSent();
    }

    public function test_null_managed_identity_metadata_is_not_accepted_as_an_ordinary_site(): void
    {
        Http::fake(['127.0.0.1:8081/v1/sites' => Http::response([$this->workerSite() + ['source_site_slug' => null]])]);
        $this->expectException(RuntimeException::class);
        (new AerisWorker('http://127.0.0.1:8081', str_repeat('w', 32)))->sites();
    }

    public function test_collection_navigation_has_contextual_actions_and_separate_creation_page(): void
    {
        $site = $this->site();
        $child = $this->stage($site);
        Http::fake(['127.0.0.1:8081/v1/sites' => Http::response([$this->workerSite()])]);
        $this->get('/management/sites')->assertOk()->assertDontSee('Stop containers')->assertDontSee('Update site information')
            ->assertSee('Staging');
        $this->get("/management/sites/{$site->id}")->assertOk()->assertDontSee('<h2>Site record</h2>', false)
            ->assertSee("environments/{$child->id}/information")->assertDontSee("environments/{$child->id}/ssh\"")
            ->assertSee('aria-label="Stop containers: Staging"', false)
            ->assertDontSee('aria-label="SSH settings: Staging"', false)
            ->assertSee('name="action" value="stop"', false)
            ->assertSee('Stopping containers…')->assertSee('Refreshing environment status…')
            ->assertSee('<dialog', false)->assertSee('Sync environments')
            ->assertSee('Environment sync')->assertDontSee('Managed synchronization policy')->assertDontSee('name="sync_templates"', false)
            ->assertDontSee('name="public_keys"', false)
            ->assertDontSee('name="admin_user"', false);
        $this->get("/management/sites/{$site->id}/environments/create")->assertOk()->assertSee('Breadcrumb')
            ->assertSee('name="admin_user"', false)->assertDontSee('name="public_keys"', false)
            ->assertDontSee('<option value="staging"', false)->assertSee('<option value="production"', false);
    }

    public function test_legacy_invalid_policy_does_not_restore_the_removed_json_editor(): void
    {
        $site = $this->site();
        $path = "/management/sites/{$site->id}";
        $invalid = '{"staging_to_production":{"theme":"invalid"}}';
        $this->from($path)->put("{$path}/environments/sync", ['sync_templates' => $invalid])
            ->assertRedirect($path)->assertSessionHasErrors('sync_templates')->assertSessionHasInput('sync_templates', $invalid);
        $this->get($path)->assertOk()->assertSee('Environment sync')->assertDontSee('syncPolicyEditor')->assertDontSee(e($invalid), false);
        Http::assertNothingSent();
    }

    public function test_legacy_worker_policy_failure_remains_visible_without_a_json_editor(): void
    {
        $site = $this->site();
        $path = "/management/sites/{$site->id}";
        $policy = '{"development_to_staging":{"theme":true}}';
        Http::fake(['127.0.0.1:8081/v1/sites/example/environment-config' => Http::response([], 500)]);
        $this->from($path)->put("{$path}/environments/sync", ['sync_templates' => $policy])
            ->assertRedirect($path)->assertSessionHasErrors('sync_templates')->assertSessionHasInput('sync_templates', $policy);
        $this->get($path)->assertOk()->assertDontSee('syncPolicyEditor')
            ->assertSee('The operation failed. Do not retry until the site state is confirmed.')->assertDontSee(e($policy), false);
    }

    public function test_information_updates_the_selected_environment_without_renaming_its_collection(): void
    {
        $site = $this->site();
        $child = $this->stage($site);
        Http::fake(['127.0.0.1:8081/v1/sites/example-stage/refresh-wordpress' => Http::response(array_replace($this->workerSite(), [
            'slug' => 'example-stage', 'title' => 'Staging WordPress title', 'url' => 'https://updated-stage.vanity.example', 'port' => 18083,
        ]))]);
        $this->post("/management/sites/{$site->id}/environments/{$child->id}/information")->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('Example', $site->fresh()->title);
        $this->assertSame('Staging WordPress title', $child->fresh()->title);
        $this->assertSame('https://updated-stage.vanity.example', $child->fresh()->url);
        $this->assertSame(18083, $child->fresh()->port);
        Http::assertSentCount(1);
    }

    public function test_automation_keys_are_encrypted_hidden_and_rotated_without_enabling_ssh(): void
    {
        $this->freezeTime();
        $site = $this->site();
        $environment = $site->developmentEnvironment;
        Http::fake(['127.0.0.1:8081/v1/sites/example/ssh/automation' => function ($request) {
            $this->assertFalse($request['enable']);
            $this->assertStringStartsWith('ssh-ed25519 ', $request['public_key']);
            $this->assertArrayNotHasKey('private_key', $request->data());

            return Http::response($this->sshStatus() + ['automation_fingerprint' => SiteSshCredential::firstOrFail()->fingerprint]);
        }]);
        $credential = app(SiteSshKeys::class)->ensure($environment);
        $raw = $credential->getRawOriginal('private_key');
        $this->assertFalse(hash_equals($raw, $credential->private_key));
        $this->assertFalse(str_contains($raw, 'OPENSSH'));
        $this->assertTrue(str_contains($credential->private_key, 'OPENSSH PRIVATE KEY'));
        $this->assertArrayNotHasKey('private_key', $credential->toArray());
        $this->assertSame(now()->addDays(30)->toDateTimeString(), $credential->rotate_after->toDateTimeString());
        $fingerprint = $credential->fingerprint;
        $credential->update(['rotate_after' => now()->subSecond()]);
        (new RotateSiteSshKey($environment->id))->handle(app(SiteSshKeys::class));
        $this->assertNotSame($fingerprint, $credential->fresh()->fingerprint);
        $this->assertSame(now()->addDays(30)->toDateTimeString(), $credential->fresh()->rotate_after->toDateTimeString());
        Http::assertSentCount(2);
    }

    public function test_unknown_key_installation_reuses_the_encrypted_pending_identity(): void
    {
        $site = $this->site();
        $fail = true;
        Http::fake(function () use (&$fail) {
            if ($fail) {
                $fail = false;
                throw new ConnectionException('Unknown key installation outcome');
            }

            return Http::response($this->sshStatus() + ['automation_fingerprint' => SiteSshCredential::firstOrFail()->fingerprint]);
        });
        try {
            app(SiteSshKeys::class)->ensure($site->developmentEnvironment);
            $this->fail('Expected unconfirmed installation.');
        } catch (RuntimeException) {
            $credential = SiteSshCredential::firstOrFail();
            $this->assertSame('pending', $credential->state);
        }
        $fingerprint = $credential->fingerprint;
        app(SiteSshKeys::class)->ensure($site->developmentEnvironment, rotate: true);
        $this->assertSame($fingerprint, $credential->fresh()->fingerprint);
        $this->assertSame('ready', $credential->fresh()->state);
    }

    public function test_selective_sync_saves_verified_destination_backup_before_native_copy_without_ssh(): void
    {
        Storage::fake('local');
        config(['queue.default' => 'database', 'queue.connections.database.retry_after' => 1200]);
        $site = $this->site();
        $child = $this->stage($site);
        $starts = 0;
        $backupReady = false;
        $body = 'destination snapshot bytes';
        Http::fake(function ($request, $options) use (&$starts, &$backupReady, $body, $child) {
            if (str_ends_with($request->url(), '/v1/worker')) {
                return Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'selective_sync_supported' => true, 'restores_supported' => true]);
            }
            if (str_ends_with($request->url(), '/bundle')) {
                fwrite($options['sink'], $body);

                return Http::response('');
            }
            if ($request->method() === 'DELETE') {
                return Http::response('', 204);
            }
            if (str_ends_with($request->url(), '/backups')) {
                return Http::response(['operation_id' => $request['operation_id'], 'site_slug' => 'example-stage',
                    'state' => $backupReady ? 'succeeded' : 'running', 'phase' => $backupReady ? 'complete' : 'exporting',
                    'size' => $backupReady ? strlen($body) : 0, 'sha256' => $backupReady ? hash('sha256', $body) : null, 'error' => null]);
            }
            if (str_ends_with($request->url(), '/environment-sync')) {
                $starts++;
                $this->assertTrue($request['selection']['theme']);
                $this->assertFalse($request['selection']['database']);
                $this->assertFalse(isset($request['private_key']));
                $this->assertSame($body, Storage::disk('local')->get('site-backups/'.SiteBackup::firstOrFail()->id.'.tar.gz'));

                return Http::response(['operation_id' => $request['operation_id'], 'state' => $starts === 1 ? 'running' : 'succeeded', 'error' => null, 'ssh_restored' => true], 202);
            }

            return Http::response(str_ends_with($request->url(), '/example-stage')
                ? array_replace($this->workerSite(), ['slug' => 'example-stage', 'url' => $child->url, 'port' => $child->port])
                : $this->workerSite());
        });
        $path = "/management/sites/{$site->id}/environments/sync/run";
        $this->get("/management/sites/{$site->id}")->assertOk()
            ->assertDontSee('name="temporary_ssh"', false)->assertSee('full destination safety backup');
        $this->post($path, ['source' => 'development', 'destination' => 'staging', 'overwrite_confirmation' => '1',
            'selection' => ['theme' => '1', 'plugins' => '0', 'uploads' => '0', 'database' => '0']])
            ->assertRedirect()->assertSessionHasNoErrors();
        $run = SiteSyncRun::firstOrFail();
        $this->assertFalse($run->temporary_ssh);
        $this->assertSame('sync:'.$run->id, $child->fresh()->worker_action_pending);
        Queue::assertPushed(RunSiteEnvironmentSync::class, fn ($job) => $job->runId === $run->id);
        $sync = app(SiteEnvironmentSync::class);
        $this->assertSame('safety_backup', $sync->reconcile($run)->phase);
        $this->assertSame(0, $starts);
        $backupReady = true;
        $this->assertSame('running', $sync->reconcile($run)->state);
        $this->assertSame('sync:'.$run->id, $child->fresh()->worker_action_pending);
        $this->delete("/management/sites/{$site->id}/backups/{$run->safety_backup_id}", ['confirmation' => 'delete'])->assertSessionHasErrors('backup');
        $run->update(['state' => 'unknown', 'error' => 'Monitoring was interrupted.']);
        $this->post("/management/sites/{$site->id}/environments/sync/{$run->id}/reconcile", ['resume_monitoring' => '1'])->assertSessionHasNoErrors();
        $this->assertSame('queued', $run->fresh()->state);
        $sync->reconcile($run->fresh());
        $this->assertSame('succeeded', $run->fresh()->state);
        $this->assertNull($child->fresh()->worker_action_pending);
        $this->assertSame(2, $starts);
        $this->assertDatabaseCount('site_ssh_credentials', 0);
        $this->assertDatabaseCount('site_backups', 1);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/environment-sync') && $request['operation_id'] !== $run->id);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/ssh') || str_contains($request->url(), 'environment-config'));
    }

    public function test_customer_sync_requires_explicit_selection_without_applying_a_json_policy(): void
    {
        config(['queue.default' => 'database', 'queue.connections.database.retry_after' => 1200]);
        [$site, $user] = $this->organizationSite();
        $this->stage($site);
        Http::fake(['worker.example/v1/worker' => Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'selective_sync_supported' => true, 'restores_supported' => true])]);
        $path = "/user/organizations/{$site->organization_id}/sites/{$site->id}";
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $this->get($path)->assertOk()->assertDontSee('name="temporary_ssh"', false);
        $this->post("$path/environments/sync/run", ['source' => 'development', 'destination' => 'staging'])->assertSessionHasErrors(['selection', 'overwrite_confirmation']);
        $this->post("$path/environments/sync/run", ['source' => 'development', 'destination' => 'staging', 'overwrite_confirmation' => '1',
            'selection' => ['theme' => true, 'plugins' => false, 'uploads' => false, 'database' => false]])
            ->assertRedirect()->assertSessionHasNoErrors();
        $run = SiteSyncRun::firstOrFail();
        $this->assertFalse($run->temporary_ssh);
        $this->assertTrue($run->selection['theme']);
        $this->assertNotNull($run->safety_backup_id);
        $this->assertNull($site->sync_applied_at);
    }

    public function test_production_requires_confirmation_and_unresolved_syncs_block_policy_changes(): void
    {
        $site = $this->site();
        $this->post("/management/sites/{$site->id}/environments/sync/run",
            ['source' => 'staging', 'destination' => 'production', 'overwrite_confirmation' => '1',
                'selection' => ['theme' => true]])->assertSessionHasErrors('production_confirmation');
        Http::assertNothingSent();
        $run = SiteSyncRun::create(['site_id' => $site->id, 'source' => 'development', 'destination' => 'staging']);
        (new RunSiteEnvironmentSync($run->id))->failed(new RuntimeException('Lost monitoring'));
        $this->assertSame('unknown', $run->fresh()->state);
        $this->put("/management/sites/{$site->id}/environments/sync", [
            'sync_templates' => json_encode(SiteEnvironmentOperations::defaultTemplates()),
        ])->assertSessionHasErrors('sync_templates');
        Http::assertNothingSent();
    }

    public function test_disabling_ssh_cancels_queued_sync_without_ever_enabling_ssh(): void
    {
        $site = $this->site();
        $this->stage($site);
        $run = SiteSyncRun::create(['site_id' => $site->id, 'source' => 'development', 'destination' => 'staging', 'temporary_ssh' => true]);
        Http::fake([
            '127.0.0.1:8081/v1/sites/example/ssh' => Http::response(['enabled' => false]),
            "127.0.0.1:8081/v1/sites/example/environment-sync/{$run->id}/cancel" => Http::response(['operation_id' => $run->id, 'state' => 'failed', 'error' => 'Cancelled.', 'ssh_restored' => true]),
            "127.0.0.1:8081/v1/sites/example/environment-sync/{$run->id}" => Http::response(['operation_id' => $run->id, 'state' => 'failed', 'error' => 'Cancelled.', 'ssh_restored' => true]),
        ]);
        app(SiteEnvironmentSync::class)->disableSsh($site->developmentEnvironment);
        $this->assertSame('failed', $run->fresh()->state);
        $this->assertTrue($run->fresh()->cancel_requested);
        $this->assertTrue($run->fresh()->ssh_restored);
        (new RunSiteEnvironmentSync($run->id))->handle(app(SiteEnvironmentSync::class));
        Http::assertSentCount(3);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/environment-sync') || $request->method() === 'PUT');
    }

    public function test_unrestored_sync_requires_restore_only_reconciliation_and_blocks_other_mutations(): void
    {
        $site = $this->site();
        $child = $this->stage($site);
        $run = SiteSyncRun::create(['site_id' => $site->id, 'source' => 'development', 'destination' => 'staging', 'state' => 'running']);
        Http::fake(function ($request) use ($run) {
            return Http::response(['operation_id' => $run->id, 'state' => 'failed', 'error' => 'Sync interrupted.',
                'ssh_restored' => str_ends_with($request->url(), '/restore')]);
        });
        $sync = app(SiteEnvironmentSync::class);
        $this->assertSame('unknown', $sync->reconcile($run)->state);
        $this->postJson("/management/sites/{$site->id}/environments/{$child->id}/lifecycle", ['action' => 'stop'])
            ->assertStatus(409)->assertJsonPath('message', 'Resolve the current synchronization before changing environments. Check its status on the site page.');
        $this->post("/management/sites/{$site->id}/environments/sync/{$run->id}/reconcile", ['restore_ssh' => '1'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('failed', $run->fresh()->state);
        $this->assertTrue($run->fresh()->ssh_restored);
        Http::assertSentCount(2);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/environment-sync'));
    }

    /**
     * Verify a production-first collection can add the development slot safely.
     *
     * @return void
     */
    public function test_production_root_can_add_development_without_changing_collection_ownership(): void
    {
        $site = $this->site();
        $root = $site->rootEnvironment;
        $root->update(['name' => 'production']);
        Http::fake(function ($request) {
            return Http::response([
                'slug' => $request['slug'], 'title' => 'Example', 'environment' => 'development',
                'source_site_slug' => 'example', 'theme_slug' => 'example', 'status' => 'provisioning',
                'port' => 18083, 'url' => 'http://localhost:18083', 'error' => null,
            ], 202);
        });
        $path = "/management/sites/{$site->id}";
        $this->get("$path/environments/create")->assertOk()
            ->assertSee('<option value="development"', false)->assertDontSee('<option value="production"', false);
        $this->post("$path/environments", ['name' => 'development', 'admin_user' => 'admin', 'admin_email' => 'admin@example.test',
            'password' => 'administrator-password', 'password_confirmation' => 'administrator-password'])->assertSessionHasNoErrors();
        $this->assertSame($root->id, $site->fresh()->rootEnvironment->id);
        $this->assertNotSame($root->id, $site->fresh()->developmentEnvironment->id);
        Http::assertSent(fn ($request) => $request['environment'] === 'development' && $request['source_site_slug'] === 'example');
        $this->delete("$path/environments/{$root->id}", ['confirmation' => 'example'])->assertConflict();
        $this->get($path)->assertOk()->assertSee('Remove other environments first.');
    }

    /**
     * Validate actual source identifiers and scope table discovery to its owning site.
     *
     * @return void
     */
    public function test_table_selection_is_validated_against_the_current_source_and_scoped_to_the_site(): void
    {
        config(['queue.default' => 'database', 'queue.connections.database.retry_after' => 1200]);
        $site = $this->site();
        $this->stage($site);
        $root = $site->rootEnvironment;
        Http::fake([
            '127.0.0.1:8081/v1/worker' => Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'selective_sync_supported' => true, 'restores_supported' => true]),
            '127.0.0.1:8081/v1/sites/example/tables' => Http::response(['tables' => ['wp_posts', 'wp_postmeta']]),
        ]);
        $path = "/management/sites/{$site->id}/environments";
        $this->getJson("$path/sync/tables/{$root->id}")->assertOk()->assertJsonPath('tables.0', 'wp_posts');
        $other = Site::create(['title' => 'Other', 'slug' => 'other']);
        $foreign = $other->environments()->create(['name' => 'production', 'worker_site_slug' => 'other', 'status' => 'ready']);
        $this->getJson("$path/sync/tables/{$foreign->id}")->assertNotFound();
        $input = ['source' => 'development', 'destination' => 'staging', 'overwrite_confirmation' => '1',
            'selection' => ['theme' => false, 'plugins' => false, 'uploads' => false, 'database' => false, 'tables' => ['wp_missing']]];
        $this->post("$path/sync/run", $input)->assertSessionHasErrors('tables');
        $this->assertDatabaseCount('site_sync_runs', 0);
        $input['selection']['tables'] = ['wp_posts', 'wp_postmeta'];
        $this->post("$path/sync/run", $input)->assertSessionHasNoErrors();
        $run = SiteSyncRun::firstOrFail();
        $this->assertSame(['wp_postmeta', 'wp_posts'], $run->selection['tables']);
        $this->assertFalse($run->selection['database']);
        $this->post("$path/sync/run", $input)->assertSessionHasErrors('sync');
        $this->getJson("$path/sync/tables/{$root->id}")->assertConflict();
        $this->assertSame('sync:'.$run->id, $root->fresh()->worker_action_pending);
    }

    /**
     * Retain failed backups and reservations until an operator settles the UUID.
     *
     * @return void
     */
    public function test_failed_safety_backup_never_starts_sync_and_requires_inspected_release(): void
    {
        config(['queue.default' => 'database', 'queue.connections.database.retry_after' => 1200]);
        $site = $this->site();
        $child = $this->stage($site);
        Http::fake(function ($request) use ($child) {
            if (str_ends_with($request->url(), '/v1/worker')) {
                return Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'selective_sync_supported' => true, 'restores_supported' => true]);
            }
            if (str_ends_with($request->url(), '/backups')) {
                return Http::response(['operation_id' => $request['operation_id'], 'site_slug' => 'example-stage',
                    'state' => 'failed', 'phase' => 'failed', 'error' => 'Snapshot failed.', 'size' => 0, 'sha256' => null]);
            }
            if (str_ends_with($request->url(), '/cancel')) {
                return Http::response(['operation_id' => SiteSyncRun::firstOrFail()->id, 'state' => 'failed', 'error' => 'Cancelled.', 'ssh_restored' => true]);
            }

            return Http::response(str_ends_with($request->url(), '/example-stage')
                ? array_replace($this->workerSite(), ['slug' => 'example-stage', 'url' => $child->url, 'port' => $child->port])
                : $this->workerSite());
        });
        $path = "/management/sites/{$site->id}/environments";
        $this->post("$path/sync/run", ['source' => 'development', 'destination' => 'staging', 'overwrite_confirmation' => '1',
            'selection' => ['theme' => true, 'plugins' => false, 'uploads' => false, 'database' => false]])->assertSessionHasNoErrors();
        $run = SiteSyncRun::firstOrFail();
        $this->assertSame('failed', app(SiteEnvironmentSync::class)->reconcile($run)->state);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/environment-sync'));
        $this->assertSame('sync:'.$run->id, $child->fresh()->worker_action_pending);
        $this->get("/management/sites/{$site->id}")->assertOk()->assertSee('No synchronization was started.')
            ->assertSee('Release after inspection')->assertDontSee(' data-sync-active ', false);
        $this->post("$path/sync/{$run->id}/release", ['confirmation' => 'example'])->assertSessionHasErrors('inspected');
        $this->post("$path/sync/{$run->id}/release", ['confirmation' => 'example', 'inspected' => '1'])->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $run->fresh()->state);
        $this->assertNull($child->fresh()->worker_action_pending);
        $this->assertNotNull(SiteBackup::find($run->safety_backup_id));
    }

    /**
     * Reject unsafe or empty choices before reserving any destination snapshot.
     *
     * @return void
     */
    public function test_invalid_selections_and_legacy_workers_never_reserve_a_sync(): void
    {
        config(['queue.default' => 'database', 'queue.connections.database.retry_after' => 1200]);
        $site = $this->site();
        $this->stage($site);
        $path = "/management/sites/{$site->id}/environments/sync/run";
        $base = ['source' => 'development', 'destination' => 'staging', 'overwrite_confirmation' => '1'];
        $empty = ['theme' => false, 'plugins' => false, 'uploads' => false, 'database' => false];
        $this->post($path, $base + ['selection' => $empty])->assertSessionHasErrors('sync');
        $this->post($path, $base + ['selection' => array_replace($empty, ['database' => true, 'tables' => ['wp_posts']])])->assertSessionHasErrors('sync');
        $this->post($path, $base + ['selection' => $empty + ['tables' => ['wp_posts;DROP']]])->assertSessionHasErrors('tables.0');
        Http::assertNothingSent();
        Http::fake(['127.0.0.1:8081/v1/worker' => Http::response(['service' => 'aeris-worker', 'api_version' => '1'])]);
        $this->post($path, $base + ['selection' => array_replace($empty, ['theme' => true])])->assertSessionHasErrors('sync');
        $this->assertDatabaseCount('site_sync_runs', 0);
        $this->assertDatabaseCount('site_backups', 0);
        $this->assertNull($site->rootEnvironment->worker_action_pending);
    }

    /**
     * Enable verified Cloudflare domains on the site's worker.
     *
     * @param  Site  $site  The site whose worker is enabled.
     * @param  string  $zoneName  The verified zone name.
     * @return void
     */
    private function enableDomainRouting(Site $site, string $zoneName = 'vanity.example'): void
    {
        $site->developmentEnvironment->workerConnection->forceFill(['cloudflare_enabled' => true])->saveOrFail();
        Integration::create([
            'provider' => 'cloudflare', 'enabled' => true,
            'credentials' => ['token' => 'read-token', 'write_token' => 'write-token'],
            'settings' => ['account_id' => str_repeat('a', 32), 'zone_id' => str_repeat('b', 32),
                'zone_name' => $zoneName, 'instance_id' => 'test'],
        ]);
    }

    /**
     * Create an owned route for deletion tests.
     *
     * @param  SiteEnvironment  $environment  The route's environment.
     * @return array The deployment and route.
     */
    private function deletionRouting(SiteEnvironment $environment): array
    {
        $environment->workerConnection->forceFill(['cloudflare_enabled' => true])->saveOrFail();
        Integration::create([
            'provider' => 'cloudflare', 'enabled' => true,
            'credentials' => ['token' => 'read-token', 'write_token' => 'write-token'],
            'settings' => ['account_id' => str_repeat('a', 32), 'zone_id' => str_repeat('b', 32),
                'zone_name' => 'vanity.example', 'instance_id' => 'test'],
        ]);
        $deployment = CloudflareDeployment::create([
            'worker_key' => 'worker:'.$environment->worker_connection_id, 'worker_connection_id' => $environment->worker_connection_id,
            'account_id' => str_repeat('a', 32), 'zone_id' => str_repeat('b', 32),
            'name' => 'test', 'tunnel_id' => '12345678-1234-1234-1234-123456789abc', 'state' => 'running',
        ]);
        $route = $deployment->routes()->create([
            'site_environment_id' => $environment->id, 'kind' => 'site',
            'hostname' => parse_url($environment->url, PHP_URL_HOST), 'origin' => 'http://localhost:'.$environment->port,
            'dns_id' => str_repeat('c', 32), 'state' => 'configured',
        ]);

        return [$deployment, $route];
    }

    /**
     * Create a restored local-mode migration with a prepared source hostname.
     *
     * @return array The source, owned resources and approved migration.
     */
    private function migrationCleanupFixture(): array
    {
        [$site, $user, $domain] = $this->organizationSite();
        $environment = $site->developmentEnvironment;
        [$deployment, $route] = $this->deletionRouting($environment);
        $customRoute = $deployment->routes()->create([
            'site_environment_id' => $environment->id, 'kind' => 'custom', 'hostname' => $domain->hostname,
            'origin' => $route->origin, 'state' => 'configured',
        ]);
        $hostname = $domain->cloudflareHostname()->create([
            'zone_id' => $deployment->zone_id, 'request_key' => '22222222-2222-4222-8222-222222222222',
            'state' => 'recorded', 'site_environment_id' => $environment->id, 'target_hostname' => $route->hostname,
        ]);
        $hostname->forceFill(['remote_id' => '11111111-1111-4111-8111-111111111111'])->saveOrFail();
        $destination = WorkerConnection::create(['name' => 'Destination', 'url' => 'https://destination.example', 'token' => str_repeat('d', 32)]);
        $snapshots = $deployment->routes()->orderBy('id')->get()->map(fn ($item) => $item->only([
            'id', 'site_environment_id', 'cloudflare_deployment_id', 'kind', 'hostname', 'origin', 'origin_request', 'dns_id',
        ]))->all();
        $recovery = SiteRecovery::create([
            'site_id' => $site->id, 'kind' => 'migration', 'state' => 'running', 'destination_worker_id' => $destination->id,
            'environments' => [[
                'environment_id' => $environment->id, 'name' => $environment->name, 'slug' => $environment->worker_site_slug,
                'worker_id' => $environment->worker_connection_id, 'url' => $environment->url, 'port' => $environment->port,
                'cleaned' => true, 'result' => ['slug' => $environment->worker_site_slug, 'status' => 'ready',
                    'port' => 19082, 'url' => 'http://localhost:19082'],
            ]],
            'routing' => ['routes' => $snapshots, 'address_mode' => 'local', 'complete' => false],
        ]);
        $environment->update(['worker_action_pending' => 'recovery:'.$recovery->id]);

        return [$site, $environment, $domain, $deployment, $route, $customRoute, $hostname, $recovery, $destination];
    }

    /**
     * Simulate owned Cloudflare and worker operations without contacting real services.
     *
     * @param  CloudflareRoute  $route  The route being deleted.
     * @param  string|null  $custom  An optional prepared customer hostname.
     * @param  bool  $failFirst  Simulate an uncertain first custom-hostname deletion.
     * @param  bool  $failDnsFirst  Simulate an uncertain first owned DNS deletion.
     * @param  bool  $failReleaseFirst  Simulate an uncertain worker ingress release.
     * @return void
     */
    private function fakeDeletionRouting($route, ?string $custom = null, bool $failFirst = false, bool $failDnsFirst = false, bool $failReleaseFirst = false): void
    {
        $dnsPresent = true;
        $customPresent = $custom !== null;
        $ingress = [['hostname' => $route->hostname, 'service' => $route->origin],
            ['hostname' => 'unrelated.example', 'service' => 'http://localhost:9999'], ['service' => 'http_status:404']];
        if ($custom !== null) {
            $ingress[] = ['hostname' => $custom, 'service' => $route->origin];
        }
        Http::fake(function ($request) use ($route, $custom, &$customPresent, &$failFirst, &$failDnsFirst, &$failReleaseFirst, &$dnsPresent, &$ingress) {
            $url = $request->url();
            if (str_contains($url, '/custom_hostnames')) {
                if ($request->method() === 'DELETE') {
                    $customPresent = false;
                    if ($failFirst) {
                        $failFirst = false;
                        throw new ConnectionException('timeout');
                    }

                    return Http::response(['id' => '11111111-1111-4111-8111-111111111111']);
                }

                return Http::response(['success' => true, 'result' => $customPresent ? [[
                    'id' => '11111111-1111-4111-8111-111111111111', 'hostname' => $custom,
                    'custom_origin_server' => $route->hostname,
                ]] : []]);
            }
            if (str_contains($url, 'dns_records')) {
                if ($request->method() === 'DELETE') {
                    $dnsPresent = false;
                    if ($failDnsFirst) {
                        $failDnsFirst = false;
                        throw new ConnectionException('timeout');
                    }

                    return Http::response(['id' => str_repeat('c', 32)]);
                }

                return Http::response(['success' => true, 'result' => $dnsPresent ? [[
                    'id' => str_repeat('c', 32), 'name' => $route->hostname, 'type' => 'CNAME',
                    'content' => $route->deployment->tunnel_id.'.cfargotunnel.com', 'comment' => 'aeris:test:route:'.$route->id,
                ]] : []]);
            }
            if (str_contains($url, '/configurations')) {
                if ($request->method() === 'PUT') {
                    $ingress = $request['config']['ingress'];
                }

                return Http::response(['success' => true, 'result' => ['config' => ['ingress' => $ingress]]]);
            }
            if (str_ends_with($url, '/ingress')) {
                if ($failReleaseFirst) {
                    $failReleaseFirst = false;
                    throw new ConnectionException('timeout');
                }

                return Http::response(['status' => 'released']);
            }
            if (str_ends_with($url, '/environment-config')) {
                return Http::response(['configured' => true, 'environments' => ['development'], 'pending' => []]);
            }

            return Http::response(['status' => 'deleted']);
        });
    }

    private function stage(Site $site): SiteEnvironment
    {
        return $site->environments()->create(['name' => 'staging', 'worker_site_slug' => 'example-stage',
            'worker_connection_id' => $site->developmentEnvironment->worker_connection_id,
            'status' => 'ready', 'worker_claim_confirmed' => true, 'port' => 18083, 'url' => 'https://stage.vanity.example']);
    }

    private function sshStatus(bool $enabled = false): array
    {
        return ['enabled' => $enabled, 'port' => 45680, 'username' => 'www-data', 'path' => '/var/www/html/public',
            'host_key' => 'ssh-ed25519 host-public-key', 'fingerprints' => []];
    }

    private function site(): Site
    {
        $site = Site::create(['title' => 'Example', 'slug' => 'example']);
        $environment = $site->environments()->create([
            'name' => 'development', 'worker_site_slug' => 'example', 'worker_claim_confirmed' => true,
            'worker_connection_id' => WorkerConnection::where('name', 'Local')->value('id'),
            'status' => 'ready', 'port' => 18082, 'url' => 'https://dev.example.vanity.example',
        ]);
        SiteAddressClaim::create(['hostname' => 'dev.example.vanity.example', 'site_environment_id' => $environment->id]);

        return $site;
    }

    private function organizationSite(): array
    {
        $site = $this->site();
        $organization = Organization::create(['name' => 'User', 'slug' => 'user']);
        $site->forceFill(['organization_id' => $organization->id])->saveOrFail();
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('s', 32)]);
        $site->developmentEnvironment->update(['worker_connection_id' => $worker->id]);
        $user = User::factory()->create();
        $user->organizations()->attach($organization, ['role' => 'owner']);
        $domain = $organization->domains()->create(['hostname' => 'user.example', 'verification_token' => str_repeat('v', 64)]);
        $domain->forceFill(['verified_at' => now(), 'verified_hostname' => $domain->hostname])->saveOrFail();

        return [$site->fresh(), $user, $domain];
    }

    private function workerSite(): array
    {
        return [
            'slug' => 'example', 'title' => 'Example', 'port' => 18082,
            'url' => 'https://dev.example.vanity.example', 'status' => 'ready', 'error' => null,
        ];
    }

    private function dns($domain): void
    {
        $dns = Mockery::mock(DomainDns::class);
        $dns->shouldReceive('txtRecords')->once()->with('_aeris-verification.'.$domain->hostname)
            ->andReturn(['aeris-domain-verification='.$domain->verification_token]);
        $this->app->instance(DomainDns::class, $dns);
    }
}
