<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Jobs\RunSiteBackup;
use MM\Aeris\Jobs\RunSiteEnvironmentSync;
use MM\Aeris\Jobs\RunSiteRecovery;
use MM\Aeris\Models\CloudflareDeployment;
use MM\Aeris\Models\CloudflareRoute;
use MM\Aeris\Models\Organization;
use MM\Aeris\Models\PortalSetting;
use MM\Aeris\Models\Site;
use MM\Aeris\Models\SiteBackup;
use MM\Aeris\Models\SiteRecovery;
use MM\Aeris\Models\SiteSyncRun;
use MM\Aeris\Models\User;
use MM\Aeris\Models\WorkerConnection;
use MM\Aeris\Services\CloudflareRouting;
use MM\Aeris\Services\LocalSiteRegistry;
use MM\Aeris\Services\SiteBackups;
use MM\Aeris\Services\SiteEnvironmentSync;
use MM\Aeris\Services\SiteRecoveries;
use Mockery;
use RuntimeException;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class SiteRecoveriesTest extends TestCase
{
    use RefreshDatabase;
    use UsesPortalAuthentication;

    private array $uploads = [];

    /**
     * Isolate private archives, queue dispatch and all remote traffic.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time(), 'user.password_confirmed_at' => time()]);
        config(['services.aeris_worker.local_portal_enabled' => true, 'aeris.organizations_enabled' => true, 'aeris.users_enabled' => true,
            'aeris.user_site_provisioning_enabled' => true, 'queue.default' => 'database',
            'queue.connections.database.retry_after' => 1200]);
        Http::preventStrayRequests();
        Queue::fake();
        Storage::fake('local');
    }

    /**
     * Verify same-site authorization, safety sequencing and exact raw upload contents.
     *
     * @return void
     */
    public function test_org_admin_restores_with_safety_backup_and_preserves_destination_placement(): void
    {
        [$site, $user] = $this->site(true);
        $user->organizations()->updateExistingPivot($site->organization_id, ['role' => 'admin']);
        $backup = $this->backup($site);
        $root = $site->developmentEnvironment;
        $this->actingAs($user, 'web');
        $path = "/user/organizations/{$site->organization_id}/sites/{$site->id}/backups/{$backup->id}/restore";
        $this->post($path, ['destination' => 'development'])->assertSessionHasErrors('confirmation');
        $this->post($path, ['destination' => 'development', 'confirmation' => 'overwrite'])->assertSessionHasNoErrors();
        $recovery = SiteRecovery::firstOrFail();
        Queue::assertPushed(RunSiteRecovery::class, fn ($job) => $job->recoveryId === $recovery->id);
        $this->assertSame('recovery:'.$recovery->id, $root->fresh()->worker_action_pending);
        $this->get("/user/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk()
            ->assertSee('Restoring backup')->assertDontSee('Move site');
        $this->fakeWorkers($site);
        $service = app(SiteRecoveries::class);
        $service->reconcile($recovery);
        $service->reconcile($recovery);
        $safety = SiteBackup::where('site_recovery_id', $recovery->id)->firstOrFail();
        $this->assertSame('development', $safety->environment);
        $this->assertFalse($safety->keep_stopped);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/restores'));
        $this->complete($recovery);
        $this->assertSame('ready', $recovery->fresh()->state);
        $this->assertSame('ready', $safety->fresh()->state);
        $this->assertSame($root->url, $root->fresh()->url);
        $this->assertSame($root->port, $root->fresh()->port);
        $this->assertSame($root->worker_connection_id, $root->fresh()->worker_connection_id);
        $this->assertNull($root->fresh()->worker_action_pending);
        $this->assertSame(['full backup bytes'], $this->uploads);
        Http::assertSent(fn ($request) => $request->method() === 'PUT' && str_contains($request->url(), '/restores/')
            && $request->hasHeader('Content-Type', 'application/gzip')
            && $request->hasHeader('X-Backup-SHA256', hash('sha256', 'full backup bytes')));
        $this->assertCount(1, Http::recorded(fn ($request) => $request->method() === 'PUT' && str_contains($request->url(), '/restores/')));
        $this->get("/user/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk()->assertDontSee('Site recovery in progress');
    }

    /**
     * Reject forged cross-site backups, worker overrides and unprivileged members.
     *
     * @return void
     */
    public function test_restore_cannot_escape_source_site_or_member_permissions(): void
    {
        [$site, $user] = $this->site(true);
        $other = $site->organization->sites()->create(['slug' => 'other', 'title' => 'Other']);
        $backup = SiteBackup::create(['organization_id' => $site->organization_id, 'site_id' => $other->id,
            'worker_site_slug' => 'other', 'site_slug' => 'other', 'environment' => 'production', 'state' => 'ready']);
        $this->actingAs($user, 'web');
        $path = "/user/organizations/{$site->organization_id}/sites/{$site->id}/backups/{$backup->id}/restore";
        $this->post($path, ['destination' => 'development', 'confirmation' => 'overwrite'])->assertNotFound();
        $backup = $this->backup($site);
        $path = "/user/organizations/{$site->organization_id}/sites/{$site->id}/backups/{$backup->id}/restore";
        $this->post($path, ['destination' => 'development', 'confirmation' => 'overwrite', 'worker_connection_id' => 1])->assertSessionHasErrors('worker_connection_id');
        $user->organizations()->updateExistingPivot($site->organization_id, ['role' => 'member']);
        $this->post($path, ['destination' => 'development', 'confirmation' => 'overwrite'])->assertForbidden();
        $this->assertDatabaseCount('site_recoveries', 0);
        Http::assertNothingSent();
    }

    /**
     * Verify overwrites and creation use the same complete snapshot pipeline.
     *
     * @return void
     */
    public function test_clone_creates_an_unused_slot_and_overwrites_an_existing_slot_with_safety_backup(): void
    {
        [$site] = $this->site();
        $path = "/management/sites/{$site->id}/clone";
        $this->post($path, ['source' => 'development', 'destination' => 'staging', 'confirmation' => 'overwrite'])->assertSessionHasNoErrors();
        $recovery = SiteRecovery::firstOrFail();
        $staging = $site->environments()->where('name', 'staging')->firstOrFail();
        $this->assertFalse($staging->worker_claim_confirmed);
        $this->fakeWorkers($site->fresh());
        $this->complete($recovery);
        $this->assertTrue($staging->fresh()->worker_claim_confirmed);
        $this->assertSame('ready', $staging->fresh()->status);
        $this->assertDatabaseCount('site_backups', 1);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/restores')
            && ($request['create']['environment'] ?? null) === 'staging'
            && ($request['create']['source_site_slug'] ?? null) === 'example');
        $this->post($path, ['source' => 'development', 'destination' => 'staging', 'confirmation' => 'overwrite'])->assertSessionHasNoErrors();
        $overwrite = SiteRecovery::where('id', '!=', $recovery->id)->firstOrFail();
        $this->fakeWorkers($site->fresh());
        $this->complete($overwrite);
        $this->assertDatabaseCount('site_backups', 3);
        $this->assertNotNull($overwrite->fresh()->environments[0]['safety_backup_id']);
        $this->assertNull($overwrite->environments[0]['create']);
        $this->assertSame(2, $site->environments()->count());
    }

    /**
     * Refuse unsupported slots, self-clones and concurrent provisioning reservations.
     *
     * @return void
     */
    public function test_clone_enforces_single_slots_and_collection_fences(): void
    {
        [$site] = $this->site();
        $path = "/management/sites/{$site->id}/clone";
        $this->post($path, ['source' => 'development', 'destination' => 'development', 'confirmation' => 'overwrite'])->assertSessionHasErrors('destination');
        $this->post($path, ['source' => 'development', 'destination' => 'extra', 'confirmation' => 'overwrite'])->assertSessionHasErrors('destination');
        $this->post($path, ['source' => 'development', 'destination' => 'staging', 'confirmation' => 'overwrite'])->assertSessionHasNoErrors();
        $this->post($path, ['source' => 'development', 'destination' => 'staging', 'confirmation' => 'overwrite'])->assertStatus(409);
        $this->assertSame(1, $site->environments()->where('name', 'staging')->count());
        $this->assertDatabaseCount('site_recoveries', 1);
        $this->post("/management/sites/{$site->id}/environments/{$site->developmentEnvironment->id}/recover",
            ['confirmation' => 'example', 'inspected' => '1'])->assertStatus(409);
        Http::assertNothingSent();
    }

    /**
     * Complete a clone when the HTTP transport disposes its uploaded stream.
     *
     * @return void
     */
    public function test_clone_upload_handles_the_http_client_closing_the_file_stream(): void
    {
        [$site] = $this->site();
        $recovery = app(SiteRecoveries::class)->clone($site, 'development', 'staging');
        $this->fakeWorkers($site->fresh(), closeUpload: true);
        $this->complete($recovery);
        $this->assertSame('ready', $recovery->fresh()->state);
        $this->assertTrue($recovery->fresh()->environments[0]['uploaded']);
        $this->assertSame(['full backup bytes'], $this->uploads);
        $this->assertDatabaseCount('site_backups', 1);
    }

    /**
     * Surface unexpected queue errors without hiding the failure or leaking diagnostics.
     *
     * @return void
     */
    public function test_unexpected_recovery_error_appears_in_a_dismissible_banner_and_pauses_the_loader(): void
    {
        [$site] = $this->site();
        $recovery = app(SiteRecoveries::class)->clone($site, 'development', 'staging');
        $error = new \TypeError('private diagnostic path');
        $service = Mockery::mock(SiteRecoveries::class);
        $service->shouldReceive('reconcile')->once()->andThrow($error);
        try {
            (new RunSiteRecovery($recovery->id))->handle($service);
            $this->fail('The queue failure must propagate.');
        } catch (\TypeError $exception) {
            $this->assertSame($error, $exception);
        }
        $this->assertSame('queued', $recovery->fresh()->state);
        $page = $this->get("/management/sites/{$site->id}")->assertOk();
        $page->assertSee('Something needs attention')->assertSee('Dismiss error')
            ->assertSee('The operation could not continue.')->assertDontSee('private diagnostic path')
            ->assertDontSee('Site recovery in progress');
        $this->assertLessThan(strpos($page->getContent(), 'class="site-record-header"'), strpos($page->getContent(), 'data-operation-notices'));
    }

    /**
     * Report backup retry failures immediately instead of waiting for exhaustion.
     *
     * @return void
     */
    public function test_backup_retry_failure_is_reported_at_the_top_of_the_site_page(): void
    {
        [$site] = $this->site();
        $backup = $this->backup($site);
        $backup->update(['state' => 'queued']);
        $service = Mockery::mock(SiteBackups::class);
        $service->shouldReceive('reconcile')->once()->andThrow(new RuntimeException('Could not reach the backup worker.'));
        try {
            (new RunSiteBackup($backup->id))->handle($service);
            $this->fail('The queue failure must propagate.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Could not reach the backup worker.', $exception->getMessage());
        }
        $this->get("/management/sites/{$site->id}")->assertOk()->assertSee('Dismiss error')->assertSee('Could not reach the backup worker.');
        $this->assertSame('queued', $backup->fresh()->state);
    }

    /**
     * Report synchronization retry failures using the same site-wide notice.
     *
     * @return void
     */
    public function test_sync_retry_failure_is_reported_at_the_top_of_the_site_page(): void
    {
        [$site] = $this->site();
        $run = SiteSyncRun::create(['site_id' => $site->id, 'source' => 'development', 'destination' => 'staging']);
        $service = Mockery::mock(SiteEnvironmentSync::class);
        $service->shouldReceive('reconcile')->once()->andThrow(new RuntimeException('Could not reach the synchronization worker.'));
        try {
            (new RunSiteEnvironmentSync($run->id))->handle($service);
            $this->fail('The queue failure must propagate.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Could not reach the synchronization worker.', $exception->getMessage());
        }
        $this->get("/management/sites/{$site->id}")->assertOk()->assertSee('Dismiss error')->assertSee('Could not reach the synchronization worker.');
        $this->assertSame('queued', $run->fresh()->state);
    }

    /**
     * Keep worker diagnostics private while providing configured help contacts.
     *
     * @return void
     */
    public function test_organization_errors_are_generic_and_use_either_or_both_support_contacts(): void
    {
        [$site, $user] = $this->site(true);
        $user->organizations()->updateExistingPivot($site->organization_id, ['role' => 'admin']);
        $site->developmentEnvironment->update(['status' => 'unknown', 'worker_claim_confirmed' => false, 'error' => 'Private worker diagnostic.']);
        $backup = $this->backup($site);
        $backup->update(['state' => 'failed', 'error' => 'Private backup diagnostic.']);
        $this->actingAs($user, 'web');
        $url = "/user/organizations/{$site->organization_id}/sites/{$site->id}";
        foreach ([
            ['support_email' => 'help@example.test', 'support_url' => null],
            ['support_email' => null, 'support_url' => 'https://support.example.test/help'],
            ['support_email' => 'help@example.test', 'support_url' => 'https://support.example.test/help'],
            ['support_email' => null, 'support_url' => null],
        ] as $contacts) {
            PortalSetting::updateOrCreate(['id' => 1], $contacts + ['portal_name' => 'Example', 'palette' => 'forest']);
            $page = $this->get($url)->assertOk()->assertSee('Dismiss error')
                ->assertSee("We couldn't confirm this environment is ready.")
                ->assertDontSee('Private worker diagnostic.')->assertDontSee('Private backup diagnostic.')
                ->assertDontSee('The creation outcome is unconfirmed.')->assertDontSee('A portal operator must inspect');
            if ($contacts['support_email']) {
                $page->assertSee('mailto:help@example.test', false);
            } else {
                $page->assertDontSee('mailto:', false);
            }
            if ($contacts['support_url']) {
                $page->assertSee('href="https://support.example.test/help"', false)->assertSee('Visit support');
            } else {
                $page->assertDontSee('Visit support');
            }
            if (! $contacts['support_url'] && ! $contacts['support_email']) {
                $page->assertSee('Please contact your portal administrator for help.');
            }
        }
        $this->get("/management/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk()
            ->assertSee('Private worker diagnostic.')->assertSee('Private backup diagnostic.');
    }

    /**
     * Reject archive corruption and prevent deletion while its bytes are in use.
     *
     * @return void
     */
    public function test_restore_checks_integrity_and_protects_its_input_backup(): void
    {
        [$site] = $this->site();
        $backup = $this->backup($site);
        Storage::disk('local')->put('site-backups/'.$backup->id.'.tar.gz', 'wrong bytes');
        $path = "/management/sites/{$site->id}/backups/{$backup->id}/restore";
        $this->post($path, ['destination' => 'development', 'confirmation' => 'overwrite'])->assertSessionHasErrors('recovery');
        $this->assertDatabaseCount('site_recoveries', 0);
        Storage::disk('local')->put('site-backups/'.$backup->id.'.tar.gz', 'full backup bytes');
        $this->post($path, ['destination' => 'development', 'confirmation' => 'overwrite'])->assertSessionHasNoErrors();
        $this->delete("/management/backups/{$backup->id}", ['confirmation' => 'delete'])->assertSessionHasErrors('backup');
        $this->assertModelExists($backup);
        Http::assertNothingSent();
    }

    /**
     * Verify every environment moves together and retained sources are not re-adopted.
     *
     * @return void
     */
    public function test_portal_migrates_all_environments_and_keeps_source_snapshots_paused(): void
    {
        [$site] = $this->site();
        $root = $site->developmentEnvironment;
        foreach (['staging', 'production'] as $name) {
            $site->environments()->create(['name' => $name, 'title' => 'Example', 'worker_site_slug' => 'example-'.$name,
                'worker_connection_id' => $root->worker_connection_id, 'worker_claim_confirmed' => true,
                'status' => 'ready', 'url' => 'http://localhost:'.($root->port + ($name === 'staging' ? 1 : 2)),
                'port' => $root->port + ($name === 'staging' ? 1 : 2)]);
        }
        $destination = $this->worker('Destination');
        $this->post("/management/sites/{$site->id}/migrate", ['worker_connection_id' => $destination->id, 'confirmation' => 'move', 'downtime' => '1'])->assertSessionHasNoErrors();
        $recovery = SiteRecovery::firstOrFail();
        $this->assertCount(3, $recovery->environments);
        $this->fakeWorkers($site->fresh());
        $this->complete($recovery);
        $this->assertSame('ready', $recovery->fresh()->state);
        $this->assertSame(3, $site->environments()->where('worker_connection_id', $destination->id)->whereNull('worker_action_pending')->count());
        $this->assertSame(3, SiteBackup::where('site_recovery_id', $recovery->id)->where('keep_stopped', true)->where('state', 'ready')->count());
        Http::assertNotSent(fn ($request) => $request->method() === 'DELETE' && preg_match('#/v1/sites/[^/]+$#', $request->url()));
        app(LocalSiteRegistry::class)->sync(['slug' => 'example', 'title' => 'Old', 'port' => $root->port, 'url' => $root->url,
            'status' => 'stopped', 'error' => null], $root->worker_connection_id);
        $this->assertSame($destination->id, $root->fresh()->worker_connection_id);
        $this->assertNotSame($root->port, $root->fresh()->port);
        $before = count(Http::recorded());
        app(SiteRecoveries::class)->reconcile($recovery->fresh());
        $this->assertSame($before, count(Http::recorded()));
    }

    /**
     * Verify unmanaged addresses require a portal-only explicit routing cutover.
     *
     * @return void
     */
    public function test_migration_waits_for_manual_routing_confirmation(): void
    {
        [$site] = $this->site();
        $root = $site->developmentEnvironment;
        $root->update(['url' => 'https://site.example.test']);
        $destination = $this->worker('Destination');
        $recovery = app(SiteRecoveries::class)->migrate($site->fresh(), $destination->id);
        $this->fakeWorkers($site->fresh());
        $this->complete($recovery);
        $this->assertSame('awaiting_routing', $recovery->fresh()->phase);
        $this->assertSame($root->worker_connection_id, $root->fresh()->worker_connection_id);
        $this->get("/management/sites/{$site->id}")->assertOk()->assertSee('Confirm routing');
        $this->post("/management/sites/{$site->id}/recoveries/{$recovery->id}/routing", ['confirmation' => 'routing'])->assertSessionHasNoErrors();
        $this->complete($recovery);
        $this->assertSame('ready', $recovery->fresh()->state);
        $this->assertSame('https://site.example.test', $root->fresh()->url);
        $this->assertSame($destination->id, $root->fresh()->worker_connection_id);
    }

    /**
     * Verify migration cannot be triggered by customer users or unassigned managers.
     *
     * @return void
     */
    public function test_only_assigned_portal_operators_can_migrate_to_assigned_workers(): void
    {
        [$site, $user] = $this->site(true);
        $destination = $this->worker('Destination');
        $data = ['worker_connection_id' => $destination->id, 'confirmation' => 'move', 'downtime' => '1'];
        $this->actingAs($user, 'web')->post("/user/organizations/{$site->organization_id}/sites/{$site->id}/migrate", $data)->assertNotFound();
        $manager = auth('management')->user();
        $this->actingAs($manager, 'management');
        $manager->update(['role' => PortalRole::OrganizationManager]);
        $path = "/management/organizations/{$site->organization_id}/sites/{$site->id}/migrate";
        $this->post($path, $data)->assertNotFound();
        $manager->organizationAssignments()->create(['organization_id' => $site->organization_id]);
        $this->post($path, $data)->assertNotFound();
        $site->organization->workerAssignments()->create(['worker_connection_id' => $destination->id]);
        $this->post($path, $data)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('site_recoveries', 1);
    }

    /**
     * Refuse an older worker before taking safety or paused source snapshots.
     *
     * @return void
     */
    public function test_old_destination_worker_is_rejected_before_any_backup(): void
    {
        [$site] = $this->site();
        $backup = $this->backup($site);
        $recovery = app(SiteRecoveries::class)->restore($site, $backup, 'development');
        Http::fake(['*/v1/worker' => Http::response(['service' => 'aeris-worker', 'api_version' => '1'])]);
        try {
            app(SiteRecoveries::class)->reconcile($recovery);
            $this->fail('Old workers must not start recovery.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Update the worker', $exception->getMessage());
        }
        $this->assertDatabaseCount('site_backups', 1);
        Http::assertSentCount(1);
        $this->assertSame('recovery:'.$recovery->id, $site->developmentEnvironment->fresh()->worker_action_pending);
    }

    /**
     * Ensure a partial worker failure never releases an overwrite reservation.
     *
     * @return void
     */
    public function test_worker_restore_failure_keeps_safety_backup_and_fences(): void
    {
        [$site] = $this->site();
        $recovery = app(SiteRecoveries::class)->restore($site, $this->backup($site), 'development');
        $this->fakeWorkers($site, true);
        $this->complete($recovery);
        $this->assertSame('failed', $recovery->fresh()->state);
        $this->assertNotNull($recovery->fresh()->environments[0]['safety_backup_id']);
        $this->assertNotNull($site->developmentEnvironment->fresh()->worker_action_pending);
        $this->assertSame(2, SiteBackup::where('state', 'ready')->count());
    }

    /**
     * Permit inspected failure release without replaying imports or losing safety backups.
     *
     * @return void
     */
    public function test_failed_restore_can_be_released_only_after_settled_worker_inspection(): void
    {
        [$site] = $this->site();
        $recovery = app(SiteRecoveries::class)->restore($site, $this->backup($site), 'development');
        $this->fakeWorkers($site, true);
        $this->complete($recovery);
        $path = "/management/sites/{$site->id}/recoveries/{$recovery->id}/release";
        $this->post($path, ['confirmation' => 'release'])->assertSessionHasErrors('inspected');
        $before = count(Http::recorded(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/restores')));
        $this->post($path, ['confirmation' => 'release', 'inspected' => '1'])->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $recovery->fresh()->state);
        $this->assertNull($site->developmentEnvironment->fresh()->worker_action_pending);
        $this->assertSame($before, count(Http::recorded(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/restores'))));
        $safety = SiteBackup::findOrFail($recovery->fresh()->environments[0]['safety_backup_id']);
        app(SiteBackups::class)->delete($safety);
        $this->assertModelMissing($safety);
    }

    /**
     * Verify recovery modals expose only usable same-site destinations.
     *
     * @return void
     */
    public function test_site_recovery_actions_use_icons_and_explicit_overwrite_modals(): void
    {
        [$site] = $this->site();
        $backup = $this->backup($site);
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
        $this->assertSame(1, $xpath->query('//div[contains(@class, "environment-actions")]//button[@title="Clone environment"]')->length);
        $this->assertSame(1, $xpath->query('//dialog[@x-ref="confirmRestore"]//form[@action="'.route('sites.backups.restore', [$site->id, $backup->id]).'"]')->length);
        $this->assertSame(1, $xpath->query('//dialog[@x-ref="confirmRestore"]//option[@value="development" and contains(., "overwrite existing")]')->length);
        $this->assertSame(0, $xpath->query('//dialog[@x-ref="confirmRestore"]//option[@value="staging"]')->length);
        $this->assertSame(1, $xpath->query('//dialog[@x-ref="confirmClone"]//option[@value="staging" and contains(., "create new")]')->length);
        $this->assertSame(1, $xpath->query('//dialog[@x-ref="confirmClone"]//input[@name="confirmation" and @value="overwrite"]')->length);
        $page->assertSee('All destination files and its database will be replaced after a safety backup.')
            ->assertDontSee('Restoring backups is not available yet.');
    }

    /**
     * Prevent deletion or repointing of a destination while its site is still on the source.
     *
     * @return void
     */
    public function test_migration_reserves_destination_worker_connection_before_any_placement_change(): void
    {
        [$site] = $this->site();
        $destination = $this->worker('Destination');
        app(SiteRecoveries::class)->migrate($site, $destination->id);
        $this->delete("/management/workers/{$destination->id}")->assertSessionHasErrors('worker');
        $this->put("/management/workers/{$destination->id}", ['name' => 'Destination', 'url' => 'https://another.example.test',
            'password' => str_repeat('z', 32)])->assertSessionHasErrors('url');
        $this->assertModelExists($destination);
        $this->assertSame('https://destination.example.test', $destination->fresh()->url);
        Http::assertNothingSent();
    }

    /**
     * Confirm vanity DNS and custom ingress move together without touching unrelated routes.
     *
     * @return void
     */
    public function test_managed_routing_cutover_preserves_unrelated_entries_and_is_idempotent(): void
    {
        [$source, $target, $route, $custom, $snapshots, $ports] = $this->routing();
        $configs = [];
        $dns = [];
        $this->fakeRouting($source, $target, $route, $custom, $configs, $dns);
        $routing = app(CloudflareRouting::class);
        $routing->moveSiteRoutes($snapshots, $target->worker_connection_id, $ports);
        $this->assertSame($target->id, $route->fresh()->cloudflare_deployment_id);
        $this->assertSame($target->id, $custom->fresh()->cloudflare_deployment_id);
        $this->assertSame('http://localhost:22000', $custom->fresh()->origin);
        $this->assertSame($target->tunnel_id.'.cfargotunnel.com', $dns['content']);
        $this->assertSame(['external.example.test'], array_values(array_filter(array_column($configs[$source->tunnel_id]['ingress'], 'hostname'))));
        $this->assertContains(['hostname' => 'unrelated.example.test', 'service' => 'http://localhost:19000'], $configs[$target->tunnel_id]['ingress']);
        $this->assertContains(['hostname' => $custom->hostname, 'service' => 'http://localhost:22000'], $configs[$target->tunnel_id]['ingress']);
        $routing->moveSiteRoutes($snapshots, $target->worker_connection_id, $ports);
        $this->assertCount(1, Http::recorded(fn ($request) => $request->method() === 'PUT' && str_contains($request->url(), '/dns_records/')));
    }

    /**
     * Resume the same route cutover safely after a provider timeout and DB rollback.
     *
     * @return void
     */
    public function test_interrupted_routing_cutover_keeps_ownership_and_resumes_without_rewriting_dns(): void
    {
        [$source, $target, $route, $custom, $snapshots, $ports] = $this->routing();
        $configs = [];
        $dns = [];
        $this->fakeRouting($source, $target, $route, $custom, $configs, $dns, interrupt: true);
        try {
            app(CloudflareRouting::class)->moveSiteRoutes($snapshots, $target->worker_connection_id, $ports);
            $this->fail('An interrupted cutover must be explicit.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('may have completed', $exception->getMessage());
        }
        $this->assertSame($source->id, $route->fresh()->cloudflare_deployment_id);
        $this->assertSame($target->tunnel_id.'.cfargotunnel.com', $dns['content']);
        app(CloudflareRouting::class)->moveSiteRoutes($snapshots, $target->worker_connection_id, $ports);
        $this->assertSame($target->id, $route->fresh()->cloudflare_deployment_id);
        $this->assertCount(1, Http::recorded(fn ($request) => $request->method() === 'PUT' && str_contains($request->url(), '/dns_records/')));
    }

    /**
     * Refuse foreign DNS ownership before writing either tunnel configuration.
     *
     * @return void
     */
    public function test_routing_cutover_rejects_foreign_dns_without_any_writes(): void
    {
        [$source, $target, $route, $custom, $snapshots, $ports] = $this->routing();
        $configs = [];
        $dns = [];
        $this->fakeRouting($source, $target, $route, $custom, $configs, $dns);
        $dns['comment'] = 'another-owner';
        try {
            app(CloudflareRouting::class)->moveSiteRoutes($snapshots, $target->worker_connection_id, $ports);
            $this->fail('Foreign DNS must not be overwritten.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('no longer owned', $exception->getMessage());
        }
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
        $this->assertSame($source->id, $route->fresh()->cloudflare_deployment_id);
    }

    /**
     * Build portal-owned vanity and custom routes for a complete site move.
     *
     * @return array Routing fixtures and immutable ownership snapshots.
     */
    private function routing(): array
    {
        [$site] = $this->site();
        $destination = $this->worker('Destination');
        config(['aeris.cloudflare_provisioning_enabled' => true, 'services.cloudflare.token' => 'test-read-token',
            'services.cloudflare.write_token' => 'test-write-token', 'services.cloudflare.instance_id' => 'test']);
        $deployments = [];
        foreach ([$site->developmentEnvironment->worker_connection_id, $destination->id] as $index => $workerId) {
            $deployments[] = CloudflareDeployment::create(['worker_connection_id' => $workerId, 'worker_key' => 'worker:'.$workerId,
                'account_id' => str_repeat('b', 32), 'zone_id' => str_repeat('a', 32), 'name' => 'tunnel-'.$workerId,
                'tunnel_id' => ($index === 0 ? '11111111' : '22222222').'-1111-4111-8111-111111111111', 'state' => 'running']);
        }
        [$source, $target] = $deployments;
        $route = $source->routes()->create(['site_environment_id' => $site->developmentEnvironment->id,
            'hostname' => 'dev.example.test', 'kind' => 'site', 'origin' => 'http://localhost:18082',
            'dns_id' => str_repeat('c', 32), 'state' => 'configured']);
        $custom = $source->routes()->create(['site_environment_id' => $site->developmentEnvironment->id,
            'hostname' => 'custom.example.test', 'kind' => 'custom', 'origin' => 'http://localhost:18082', 'state' => 'configured']);
        $snapshots = collect([$route, $custom])->map(fn ($record) => $record->only(['id', 'site_environment_id', 'cloudflare_deployment_id',
            'kind', 'hostname', 'origin', 'origin_request', 'dns_id']))->all();

        return [$source, $target, $route, $custom, $snapshots, [$site->developmentEnvironment->id => 22000]];
    }

    /**
     * Simulate provider state persisting even if the local transaction rolls back.
     *
     * @param  CloudflareDeployment  $source  Old worker tunnel.
     * @param  CloudflareDeployment  $target  New worker tunnel.
     * @param  CloudflareRoute  $route  Owned vanity DNS.
     * @param  CloudflareRoute  $custom  Custom-hostname ingress.
     * @param  array  $configs  Mutable remote tunnel configurations.
     * @param  array  $dns  Mutable remote DNS record.
     * @param  bool  $interrupt  Fail once before removing source ingress.
     * @return void
     */
    private function fakeRouting(CloudflareDeployment $source, CloudflareDeployment $target, CloudflareRoute $route, CloudflareRoute $custom, array &$configs, array &$dns, bool $interrupt = false): void
    {
        $configs = [
            $source->tunnel_id => ['ingress' => [['hostname' => $route->hostname, 'service' => $route->origin],
                ['hostname' => $custom->hostname, 'service' => $custom->origin],
                ['hostname' => 'external.example.test', 'service' => 'http://localhost:17000'], ['service' => 'http_status:404']]],
            $target->tunnel_id => ['ingress' => [['hostname' => 'unrelated.example.test', 'service' => 'http://localhost:19000'], ['service' => 'http_status:404']]],
        ];
        $dns = ['id' => $route->dns_id, 'name' => $route->hostname, 'type' => 'CNAME', 'content' => $source->tunnel_id.'.cfargotunnel.com',
            'proxied' => true, 'ttl' => 1, 'comment' => 'aeris:test:route:'.$route->id];
        Http::fake(function ($request) use (&$configs, &$dns, &$interrupt, $source) {
            if (str_contains($request->url(), '/dns_records/')) {
                if ($request->method() === 'PUT') {
                    $dns = $request->data() + ['id' => $dns['id']];
                }

                return Http::response(['success' => true, 'result' => $dns]);
            }
            $id = basename(dirname($request->url()));
            if ($request->method() === 'PUT') {
                if ($interrupt && $id === $source->tunnel_id) {
                    $interrupt = false;
                    throw new ConnectionException('test timeout');
                }
                $configs[$id] = $request['config'];
            }

            return Http::response(['success' => true, 'result' => ['config' => $configs[$id]]]);
        });
    }

    /**
     * Create one confirmed collection, optionally with its administrative customer.
     *
     * @param  bool  $organization  Whether to create organization ownership.
     * @return array{Site, User|null} Site and optional customer.
     */
    private function site(bool $organization = false): array
    {
        $worker = $this->worker('Source');
        $site = Site::create(['slug' => 'example', 'title' => 'Example']);
        $user = null;
        if ($organization) {
            $org = Organization::create(['slug' => 'example-org', 'name' => 'Example organization']);
            $org->workerAssignments()->create(['worker_connection_id' => $worker->id]);
            $site->forceFill(['organization_id' => $org->id])->saveOrFail();
            $user = User::factory()->create();
            $user->organizations()->attach($org, ['role' => 'owner']);
        }
        $site->environments()->create(['name' => 'development', 'title' => 'Example', 'worker_site_slug' => 'example',
            'worker_connection_id' => $worker->id, 'worker_claim_confirmed' => true,
            'port' => 18082, 'url' => 'http://localhost:18082', 'status' => 'ready']);

        return [$site->fresh(), $user];
    }

    /**
     * Register an isolated authenticated worker.
     *
     * @param  string  $name  Fixture identity.
     * @return WorkerConnection Registered worker.
     */
    private function worker(string $name): WorkerConnection
    {
        return WorkerConnection::create(['name' => $name, 'url' => 'https://'.strtolower($name).'.example.test', 'token' => str_repeat('w', 32)]);
    }

    /**
     * Store a checksum-matched private snapshot.
     *
     * @param  Site  $site  Source collection.
     * @return SiteBackup Completed inventory entry.
     */
    private function backup(Site $site): SiteBackup
    {
        $environment = $site->developmentEnvironment;
        $body = 'full backup bytes';
        $backup = SiteBackup::create(['site_id' => $site->id, 'organization_id' => $site->organization_id,
            'site_environment_id' => $environment->id, 'worker_connection_id' => $environment->worker_connection_id,
            'worker_site_slug' => $environment->worker_site_slug, 'site_slug' => $site->slug, 'environment' => $environment->name,
            'state' => 'ready', 'size' => strlen($body), 'sha256' => hash('sha256', $body)]);
        Storage::disk('local')->put('site-backups/'.$backup->id.'.tar.gz', $body);

        return $backup;
    }

    /**
     * Advance a bounded fake-worker workflow to completion or operator intervention.
     *
     * @param  SiteRecovery  $recovery  Durable operation.
     * @return void
     */
    private function complete(SiteRecovery $recovery): void
    {
        for ($attempt = 0; $attempt < 40; $attempt++) {
            $current = app(SiteRecoveries::class)->reconcile($recovery);
            if (! in_array($current->state, ['queued', 'running'], true) || $current->phase === 'awaiting_routing') {
                return;
            }
        }
        $this->fail('Recovery did not settle within its bounded steps.');
    }

    /**
     * Simulate authenticated worker lifecycle and byte transfers without live mutations.
     *
     * @param  Site  $site  Source fixture.
     * @param  bool  $failRestore  Report an explicit restore failure.
     * @param  bool  $closeUpload  Reproduce the real transport disposing its request body.
     * @return void
     */
    private function fakeWorkers(Site $site, bool $failRestore = false, bool $closeUpload = false): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        $states = [];
        foreach ($site->environments as $environment) {
            if ($environment->worker_claim_confirmed) {
                $key = $environment->workerConnection->url.'/v1/sites/'.$environment->worker_site_slug;
                $states[$key] = ['slug' => $environment->worker_site_slug, 'title' => 'Example', 'port' => $environment->port,
                    'url' => $environment->url, 'status' => 'ready', 'error' => null, 'theme_slug' => $site->slug, 'environment' => $environment->name];
                if ($environment->name !== 'development') {
                    $states[$key]['source_site_slug'] = $site->developmentEnvironment->worker_site_slug;
                }
            }
        }
        Http::fake(function ($request, $options) use (&$states, $site, $failRestore, $closeUpload) {
            if (str_ends_with($request->url(), '/v1/worker')) {
                return Http::response(['service' => 'aeris-worker', 'api_version' => '1',
                    'restores_supported' => true, 'backup_keep_stopped_supported' => true]);
            }
            if (str_ends_with($request->url(), '/v1/sites')) {
                return Http::response([]);
            }
            if ($request->method() === 'DELETE') {
                return Http::response('', 204);
            }
            if ($request->method() === 'PUT') {
                $this->uploads[] = $request->body();
                $id = basename(dirname($request->url()));
                if ($closeUpload) {
                    $request->toPsrRequest()->getBody()->close();
                }

                return Http::response(['operation_id' => $id, 'size' => 17, 'sha256' => hash('sha256', 'full backup bytes')]);
            }
            if ($request->method() === 'POST' && str_ends_with($request->url(), '/backups')) {
                $backup = SiteBackup::findOrFail($request['operation_id']);
                $key = substr($request->url(), 0, -strlen('/backups'));
                if ($backup->keep_stopped) {
                    $states[$key]['status'] = 'stopped';
                }

                return Http::response(['operation_id' => $backup->id, 'site_slug' => $backup->worker_site_slug,
                    'state' => 'succeeded', 'phase' => 'complete', 'size' => 17, 'sha256' => hash('sha256', 'full backup bytes'),
                    'keep_stopped' => $backup->keep_stopped, 'error' => null]);
            }
            if ($request->method() === 'POST' && str_ends_with($request->url(), '/restores')) {
                $key = substr($request->url(), 0, -strlen('/restores'));
                $slug = basename($key);
                $create = $request->data()['create'] ?? null;
                if ($create !== null) {
                    $port = 22000 + count($states);
                    $states[$key] = ['slug' => $slug, 'title' => 'Restored', 'port' => $port,
                        'url' => $create['public_url'] ?? 'http://localhost:'.$port, 'status' => 'ready', 'error' => null,
                        'theme_slug' => $site->slug, 'environment' => $create['environment']];
                    if (isset($create['source_site_slug'])) {
                        $states[$key]['source_site_slug'] = $create['source_site_slug'];
                    }
                }

                return Http::response(['operation_id' => $request['operation_id'], 'site_slug' => $slug,
                    'state' => $failRestore ? 'failed' : 'succeeded', 'phase' => $failRestore ? 'failed' : 'complete', 'error' => null]);
            }
            if (str_ends_with($request->url(), '/bundle')) {
                fwrite($options['sink'], 'full backup bytes');

                return Http::response('', 200);
            }

            return Http::response($states[$request->url()] ?? [], isset($states[$request->url()]) ? 200 : 404);
        });
    }
}
