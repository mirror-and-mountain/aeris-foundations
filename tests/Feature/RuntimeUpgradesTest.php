<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Applications\Meros\Exceptions\ThemeEditingOpen;
use MM\Aeris\Backups\Models\SiteBackup;
use MM\Aeris\Backups\Services\SiteBackups;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Sites\Jobs\RunRuntimeUpgrade;
use MM\Aeris\Sites\Models\RuntimeUpgradeRun;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Sites\Services\RuntimeUpgrades;
use MM\Aeris\Support\Copy;
use MM\Aeris\Users\Models\User;
use MM\Aeris\Workers\Models\WorkerConnection;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class RuntimeUpgradesTest extends TestCase
{
    use RefreshDatabase;
    use UsesPortalAuthentication;

    /**
     * Authenticate an operator and isolate release discovery.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->signInManager();
        config(['services.aeris_worker.local_portal_enabled' => true, 'queue.default' => 'database',
            'queue.connections.database.retry_after' => 1200]);
        Queue::fake();
        Storage::fake('local');
        Http::fake(['*/v1/worker' => Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'runtime_upgrade_supported' => true])]);
        $this->withSession(['auth.password_confirmed_at' => time()]);
        Cache::put('aeris.worker-tags.v1', ['tags' => ['v2.0.0'], 'error' => null, 'checked_at' => now()->toIso8601String()], 600);
        Http::preventStrayRequests();
    }

    /**
     * The browser reviews a pinned release before a committed group reservation is submitted.
     *
     * @return void
     */
    public function test_browser_approval_commits_the_reservation_before_worker_submission(): void
    {
        [$site, $environment, $source, $candidate] = $this->fixture();
        $candidate['manifest']['versions'] = [
            'amd64' => ['php' => '8.5.0', 'wp_cli' => '2.12.0', 'composer' => '2.8.12', 'node' => '22.19.0', 'npm' => '10.9.3'],
            'arm64' => ['php' => '8.5.1', 'wp_cli' => '2.12.0', 'composer' => '2.8.12', 'node' => '22.19.0', 'npm' => '10.9.3'],
        ];
        $baseline = DB::transactionLevel();
        $seen = false;
        Http::fake(function (Request $request) use ($site, $source, $candidate, $baseline, &$seen) {
            if (str_ends_with($request->url(), '/v1/worker')) {
                return Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'runtime_upgrade_supported' => true]);
            }
            if (str_ends_with($request->url(), '/v1/worker/runtime-releases/resolve')) {
                return Http::response($candidate);
            }
            if (str_ends_with($request->url(), '/v1/sites/example')) {
                return Http::response($source);
            }
            if (str_ends_with($request->url(), '/runtime-upgrades')) {
                $seen = true;
                $id = $request['operation_id'];
                $this->assertSame($baseline, DB::transactionLevel());
                $this->assertDatabaseHas('runtime_upgrade_runs', ['id' => $id, 'state' => 'submitted']);
                $this->assertTrue($site->environments()->get()->every(fn ($member) => $member->worker_action_pending === 'runtime:'.$id));

                return Http::response(['site_slug' => 'example', 'operation_id' => $id, 'backup_id' => $id,
                    'reference' => $candidate['reference'], 'version' => 'v2.0.0', 'state' => 'queued',
                    'phase' => 'queued', 'error' => null], 202);
            }
            $this->fail('Unexpected worker request.');
        });
        $path = "/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/runtime";
        $this->post($path, ['version' => 'v2.0.0', 'reference' => $candidate['reference'], 'confirmation' => 'example', 'confirmed' => '1'])->assertStatus(409);
        $this->post($path.'/resolve', ['version' => 'v2.0.0'])->assertRedirect($path);
        $this->get($path)->assertOk()->assertSee($candidate['reference'])
            ->assertSee('<nav class="breadcrumb" aria-label="Breadcrumb"><a href="'.route('organizations.show', $site->organization_id).'">Example</a> / <a href="'.route('organizations.show', $site->organization_id).'">Sites</a> / <a href="'.route('organizations.sites.show', [$site->organization_id, $site->id]).'" wire:navigate >Example</a> / <span aria-current="page">Environment runtime — Example (development)</span></nav>', false)
            ->assertSeeInOrder(['<table class="data-table">', '<th scope="row">MariaDB series</th>', '<td colspan="2">11.4</td>', '<th scope="row">PHP</th>'], false)
            ->assertSee('8.5.0')->assertSee('8.5.1')->assertSee('WP-CLI')->assertSee('2.12.0')
            ->assertSee('Composer')->assertSee('2.8.12')->assertSee('Node.js')->assertSee('22.19.0')
            ->assertSee('npm')->assertSee('10.9.3');
        $this->post($path, ['version' => 'v2.0.0', 'reference' => $candidate['reference'], 'confirmation' => 'example', 'confirmed' => '1'])->assertRedirect("/organizations/{$site->organization_id}/sites/{$site->id}");
        $this->assertFalse($seen);
        $run = RuntimeUpgradeRun::firstOrFail();
        Queue::assertPushed(RunRuntimeUpgrade::class, fn ($job) => $job->runId === $run->id);
        (new RunRuntimeUpgrade($run->id, auth('web')->id()))->handle(app(RuntimeUpgrades::class));
        $this->assertTrue($seen);
        $this->get($path)->assertRedirect("/organizations/{$site->organization_id}/sites/{$site->id}");
        Http::fake();
        $this->get("/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk()->assertSee('Changing runtime to v2.0.0')
            ->assertSee('queued')->assertSee('Check operation status')->assertSee('Runtime change safety snapshot');
    }

    /**
     * Keep older release reviews usable without inventing component versions.
     *
     * @return void
     */
    public function test_runtime_review_shows_the_available_components_for_older_releases(): void
    {
        [$site, $environment, $source, $candidate] = $this->fixture();
        $this->withSession(['environment_runtime_candidate' => [
            'environment_id' => $environment->id, 'worker_id' => $environment->worker_connection_id,
            'source' => $source, 'release' => $candidate,
        ]])->get("/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/runtime")->assertOk()
            ->assertSeeInOrder(['<table class="data-table">', '<th scope="row">MariaDB series</th>', '<td colspan="2">11.4</td>', '</table>'], false)
            ->assertSee('Other component versions were not recorded for this release.');
        Http::assertNotSent(fn (Request $request) => $request->method() !== 'GET');
    }

    /**
     * Show runtime progress without red notices unless the tracked operation needs attention.
     *
     * @param  string  $state  Recorded runtime operation state.
     * @param  string|null  $error  Recorded runtime failure or preflight message.
     * @param  bool  $needsAttention  Whether an attention notice is expected.
     * @return void
     */
    #[TestWith(['reserved', null, false])]
    #[TestWith(['submitted', null, false])]
    #[TestWith(['queued', null, false])]
    #[TestWith(['running', null, false])]
    #[TestWith(['unknown', null, true])]
    #[TestWith(['failed', 'The runtime change failed. Inspect the worker.', true])]
    #[TestWith(['reserved', 'Runtime preflight could not confirm the source environment.', true])]
    public function test_runtime_activity_only_raises_notices_when_attention_is_needed(string $state, ?string $error, bool $needsAttention): void
    {
        [$site, $environment, $source, $candidate] = $this->fixture();
        $run = app(RuntimeUpgrades::class)->reserve($environment, $candidate, $source, $site->organization_id, fn () => null);
        $run->update(['state' => $state, 'phase' => $state, 'error' => $error]);
        $response = $this->get("/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk();
        $needsAttention ? $response->assertDontSee('Changing runtime to v2.0.0') : $response->assertSee('Changing runtime to v2.0.0');
        $this->assertSame(1, preg_match('/<script type="application\/json" data-notice-source="site">(.*?)<\/script>/s', $response->getContent(), $match));
        $this->assertSame([], json_decode($match[1], true, flags: JSON_THROW_ON_ERROR)['messages']);
        $issues = $this->siteIssues($response->getContent());
        $this->assertSame($needsAttention ? 1 : 0, $issues->query('//tr[contains(@class, "site-issue")][.//a[@href="#runtime-'.$run->id.'"]]')->length);
        if ($needsAttention) {
            $this->assertStringContainsString($error ?? Copy::text('pages.shared.issues.reasons.linked'), $issues->document->textContent);
        }
    }

    /**
     * Preserve warnings for orphaned runtime reservations and unrelated pending deletions.
     *
     * @param  bool  $deletionPending  Whether deletion is also awaiting confirmation.
     * @return void
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function test_runtime_tracking_does_not_hide_unconfirmed_reservations(bool $deletionPending): void
    {
        [$site, $environment, $source, $candidate] = $this->fixture();
        $run = app(RuntimeUpgrades::class)->reserve($environment, $candidate, $source, $site->organization_id, fn () => null);
        if ($deletionPending) {
            $environment->update(['worker_deletion_pending' => true]);
        } else {
            $run->delete();
        }
        $this->travel(5)->minutes();
        $issues = $this->siteIssues($this->get("/organizations/{$site->organization_id}/sites/{$site->id}")->assertOk()->getContent());
        $this->assertSame($deletionPending ? 1 : 2, $issues->query('//tr[contains(@class, "site-issue")][contains(., "'.Copy::text('pages.shared.issues.reasons.unconfirmed').'")]')->length);
    }

    /**
     * Parse the site issues panel from a rendered site page.
     *
     * @param  string  $html  Rendered page.
     * @return \DOMXPath Query helper for the page.
     */
    private function siteIssues(string $html): \DOMXPath
    {
        $page = new \DOMDocument;
        $page->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);

        return new \DOMXPath($page);
    }

    /**
     * A lost submission response retains every fence and reconciles the same UUID.
     *
     * @return void
     */
    public function test_timeout_retains_group_reservation_until_confirmed_success(): void
    {
        [$site, $environment, $source, $candidate] = $this->fixture();
        $service = app(RuntimeUpgrades::class);
        $run = $service->reserve($environment, $candidate, $source, $site->organization_id, fn () => null);
        $this->assertTrue($site->environments()->get()->every(fn ($member) => $member->worker_action_pending === 'runtime:'.$run->id));
        $workerStatus = 'timeout';
        $submissions = 0;
        Http::fake(function (Request $request) use (&$workerStatus, &$submissions, $run, $source, $candidate) {
            if ($request->method() === 'GET' && str_ends_with($request->url(), '/v1/sites/example')) {
                return Http::response($workerStatus === 'succeeded'
                    ? array_replace($source, ['runtime_reference' => $candidate['reference'], 'runtime_version' => 'v2.0.0'])
                    : $source);
            }
            if ($request->method() === 'POST') {
                $this->assertSame($run->id, $request['operation_id']);
                if (++$submissions === 1) {
                    throw new ConnectionException('timeout');
                }
                $workerStatus = 'queued';
            }

            return Http::response(['site_slug' => 'example', 'operation_id' => $run->id, 'backup_id' => $run->id,
                'reference' => $candidate['reference'], 'version' => 'v2.0.0', 'state' => $workerStatus,
                'phase' => $workerStatus, 'error' => null] + ($workerStatus === 'succeeded' ? ['outcome' => 'upgraded'] : []));
        });
        $run = $service->start($run, fn () => null);
        $this->assertSame('unknown', $run->state);
        $this->assertTrue($site->environments()->get()->every(fn ($member) => $member->worker_action_pending === 'runtime:'.$run->id));
        $run = $service->retry($run, fn () => null);
        $this->assertSame('queued', $run->state);
        $this->assertSame(2, $submissions);
        $workerStatus = 'running';
        $run = $service->reconcile($run, fn () => null);
        $this->assertSame('running', $run->state);
        $workerStatus = 'succeeded';
        $run = $service->reconcile($run, fn () => null);
        $this->assertSame('succeeded', $run->state);
        $this->assertSame('upgraded', $run->outcome);
        $this->assertSame('v2.0.0', $environment->fresh()->runtime_version);
        $this->assertTrue($site->environments()->get()->every(fn ($member) => $member->worker_action_pending === null));
    }

    /**
     * A successful status cannot release the group if the runtime identity differs.
     *
     * @return void
     */
    public function test_mismatched_runtime_observation_stays_fenced(): void
    {
        [$site, $environment, $source, $candidate] = $this->fixture();
        $service = app(RuntimeUpgrades::class);
        $run = $service->reserve($environment, $candidate, $source, $site->organization_id, fn () => null);
        $run->update(['state' => 'running']);
        Http::fake([
            '*/v1/sites/example/runtime-upgrades/'.$run->id => Http::response([
                'site_slug' => 'example', 'operation_id' => $run->id, 'backup_id' => $run->id,
                'reference' => $candidate['reference'], 'version' => 'v2.0.0', 'state' => 'succeeded',
                'phase' => 'complete', 'outcome' => 'upgraded', 'error' => null,
            ]),
            '*/v1/sites/example' => Http::response($source),
        ]);
        $run = $service->reconcile($run, fn () => null);
        $this->assertSame('unknown', $run->state);
        $this->assertTrue($site->environments()->get()->every(fn ($member) => $member->worker_action_pending === 'runtime:'.$run->id));
    }

    /**
     * Explicit recovery restores the approved previous runtime before releasing the group.
     *
     * @return void
     */
    public function test_failed_upgrade_recovers_from_its_safety_backup(): void
    {
        [$site, $environment, $source, $candidate] = $this->fixture();
        $service = app(RuntimeUpgrades::class);
        $run = $service->reserve($environment, $candidate, $source, $site->organization_id, fn () => null);
        $run->update(['state' => 'failed']);
        Http::fake(function (Request $request) use ($run, $source, $candidate) {
            if (str_ends_with($request->url(), '/v1/sites/example')) {
                return Http::response($source);
            }
            if ($request->method() === 'POST') {
                $this->assertTrue($request['confirmed']);
                $this->assertNotEmpty($request['recovery_id']);
            }
            $state = $request->method() === 'POST' ? 'queued' : 'succeeded';

            return Http::response(['site_slug' => 'example', 'operation_id' => $run->id, 'backup_id' => $run->id,
                'reference' => $candidate['reference'], 'version' => 'v2.0.0', 'state' => $state,
                'phase' => $state, 'error' => null, 'recovery_id' => $run->fresh()->recovery_id] + ($state === 'succeeded' ? ['outcome' => 'recovered'] : []));
        });
        $run = $service->recover($run, fn () => null);
        $this->assertSame('queued', $run->state);
        $this->assertTrue($site->environments()->get()->every(fn ($member) => $member->worker_action_pending === 'runtime:'.$run->id));
        $run = $service->reconcile($run, fn () => null);
        $this->assertSame('recovered', $run->outcome);
        $this->assertSame('v1.0.0', $environment->fresh()->runtime_version);
        $this->assertTrue($site->environments()->get()->every(fn ($member) => $member->worker_action_pending === null));
    }

    /**
     * An old failed status cannot replace or restart an unconfirmed recovery.
     *
     * @return void
     */
    public function test_recovery_timeout_retains_its_id_when_the_worker_reports_the_original_failure(): void
    {
        [$site, $environment, $source, $candidate] = $this->fixture();
        $service = app(RuntimeUpgrades::class);
        $run = $service->reserve($environment, $candidate, $source, $site->organization_id, fn () => null);
        $run->update(['state' => 'failed']);
        $recoveryId = null;
        $submissions = 0;
        Http::fake(function (Request $request) use ($run, $candidate, &$recoveryId, &$submissions) {
            $status = ['site_slug' => 'example', 'operation_id' => $run->id, 'backup_id' => $run->id,
                'reference' => $candidate['reference'], 'version' => 'v2.0.0', 'state' => 'failed',
                'phase' => 'failed', 'error' => 'Original upgrade failed'];
            if ($request->method() === 'POST') {
                $recoveryId ??= $request['recovery_id'];
                $this->assertSame($recoveryId, $request['recovery_id']);
                if (++$submissions === 1) {
                    throw new ConnectionException('timeout');
                }

                return Http::response(array_replace($status, ['state' => 'queued', 'phase' => 'queued recovery', 'error' => null, 'recovery_id' => $recoveryId]));
            }

            return Http::response($status);
        });
        $run = $service->recover($run, fn () => null);
        $this->assertSame('unknown', $run->state);
        $run = $service->reconcile($run, fn () => null);
        $this->assertSame('unknown', $run->state);
        $this->assertSame($recoveryId, $run->recovery_id);
        $run = $service->retry($run, fn () => null);
        $this->assertSame('queued', $run->state);
        $this->assertSame(2, $submissions);
        $this->assertTrue($site->environments()->get()->every(fn ($member) => $member->worker_action_pending === 'runtime:'.$run->id));
    }

    /**
     * Revoked authorization cannot submit an already reserved upgrade.
     *
     * @return void
     */
    public function test_revoked_authorization_prevents_submission(): void
    {
        [$site, $environment, $source, $candidate] = $this->fixture();
        $service = app(RuntimeUpgrades::class);
        $run = $service->reserve($environment, $candidate, $source, $site->organization_id, fn () => null);
        $path = "/organizations/{$site->organization_id}/sites/{$site->id}/environments/{$environment->id}/runtime/{$run->id}/submit";
        $requestsBeforeRevocation = Http::recorded()->count();
        $this->actingAs(User::factory()->create(['role' => 'view_only']), 'web');
        $this->post($path)->assertForbidden();
        $this->assertSame('reserved', $run->fresh()->state);
        $this->assertTrue($site->environments()->get()->every(fn ($member) => $member->worker_action_pending === 'runtime:'.$run->id));
        Http::assertSentCount($requestsBeforeRevocation);
    }

    /**
     * Emergency inspection retains the runtime fence until completion is independently observed.
     *
     * @return void
     */
    public function test_emergency_inspection_keeps_the_runtime_fence_until_settlement(): void
    {
        [$site, $environment, $source, $candidate] = $this->fixture();
        $service = app(RuntimeUpgrades::class);
        $run = $service->reserve($environment, $candidate, $source, $site->organization_id, fn () => null);
        $run->update(['state' => 'running']);
        $site->forceFill(['emergency_stop_requested_at' => now()])->saveOrFail();
        Http::fake([
            '*/v1/sites/example/runtime-upgrades/'.$run->id => Http::response([
                'site_slug' => 'example', 'operation_id' => $run->id, 'backup_id' => $run->id,
                'reference' => $candidate['reference'], 'version' => 'v2.0.0', 'state' => 'succeeded',
                'phase' => 'complete', 'outcome' => 'upgraded', 'error' => null,
            ]),
            '*/v1/sites/example' => Http::response(array_replace($source, [
                'status' => 'stopped', 'runtime_reference' => $candidate['reference'], 'runtime_version' => 'v2.0.0',
            ])),
        ]);
        $run = $service->reconcile($run, fn () => null);
        $this->assertSame('settled', $run->state);
        $this->assertTrue($site->environments()->get()->every(fn ($member) => $member->worker_action_pending === 'runtime:'.$run->id));
        $site->forceFill(['emergency_stop_requested_at' => null])->saveOrFail();
        $run = $service->reconcile($run, fn () => null);
        $this->assertSame('succeeded', $run->state);
        $this->assertSame('stopped', $environment->fresh()->status);
        $this->assertTrue($site->environments()->get()->every(fn ($member) => $member->worker_action_pending === null));
    }

    /**
     * Reject a MariaDB series downgrade before reserving or contacting the worker.
     *
     * @return void
     */
    public function test_database_downgrade_is_rejected_before_reservation(): void
    {
        [$site, $environment, $source, $candidate] = $this->fixture();
        $candidate['manifest']['mariadb_series'] = '10.9';
        try {
            app(RuntimeUpgrades::class)->reserve($environment, $candidate, $source, $site->organization_id, fn () => null);
            $this->fail('A MariaDB series downgrade was approved.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('runtime', $exception->errors());
        }
        $this->assertDatabaseCount('runtime_upgrade_runs', 0);
        $this->assertTrue($site->environments()->get()->every(fn ($member) => $member->worker_action_pending === null));
        Http::assertNothingSent();
    }

    /**
     * Organization managers must retain their assignment at the durable boundary.
     *
     * @return void
     */
    public function test_organization_assignment_is_rechecked_before_submission(): void
    {
        [$site, $environment, $source, $candidate] = $this->fixture();
        $organization = $site->organization;
        $manager = User::factory()->create(['role' => 'organization_manager']);
        $manager->organizationAssignments()->create(['organization_id' => $organization->id]);
        $this->actingAs($manager, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        $service = app(RuntimeUpgrades::class);
        $run = $service->reserve($environment, $candidate, $source, $organization->id, fn () => null);
        Http::fake(function (Request $request) use ($manager, $source) {
            if (str_ends_with($request->url(), '/v1/worker')) {
                return Http::response(['service' => 'aeris-worker', 'api_version' => '1']);
            }
            if (str_ends_with($request->url(), '/v1/sites/example')) {
                $manager->organizationAssignments()->delete();

                return Http::response($source);
            }
            $this->fail('A worker mutation was sent after the manager was unassigned.');
        });
        $path = "/organizations/{$organization->id}/sites/{$site->id}/environments/{$environment->id}/runtime/{$run->id}/submit";
        $this->post($path)->assertRedirect("/organizations/{$organization->id}/sites/{$site->id}");
        try {
            (new RunRuntimeUpgrade($run->id, $manager->id))->handle($service);
            $this->fail('Queued submission retained revoked organization access.');
        } catch (HttpException $exception) {
            $this->assertSame(404, $exception->getStatusCode());
        }
        $this->assertSame('reserved', $run->fresh()->state);
        $this->assertTrue($site->environments()->get()->every(fn ($member) => $member->worker_action_pending === 'runtime:'.$run->id));
        Http::assertNotSent(fn (Request $request) => $request->method() !== 'GET');
    }

    /**
     * Preserve worker recovery data until private archival is verified and the runtime is settled.
     *
     * @param  bool  $corrupt  Whether the streamed archive differs from the worker digest.
     * @return void
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function test_runtime_snapshot_uses_verified_storage_without_starting_another_backup(bool $corrupt): void
    {
        [$site, $environment, $source, $candidate] = $this->fixture();
        $run = app(RuntimeUpgrades::class)->reserve($environment, $candidate, $source, $site->organization_id, fn () => null);
        $run->update(['state' => 'failed']);
        $backups = app(SiteBackups::class);
        $backup = SiteBackup::findOrFail($run->id);
        $body = 'original runtime safety archive';
        Http::fake(function (Request $request, array $options) use ($run, $body, $corrupt) {
            if ($request->method() === 'POST') {
                $this->fail('Runtime archival must never create a new worker backup.');
            }
            if ($request->method() === 'DELETE') {
                return Http::response('', 204);
            }
            if (str_ends_with($request->url(), '/bundle')) {
                fwrite($options['sink'], $corrupt ? str_repeat('x', strlen($body)) : $body);

                return Http::response('');
            }

            return Http::response(['operation_id' => $run->id, 'site_slug' => 'example', 'state' => 'succeeded',
                'phase' => 'complete', 'size' => strlen($body), 'sha256' => hash('sha256', $body), 'keep_stopped' => true, 'error' => null]);
        });
        if ($corrupt) {
            try {
                $backups->reconcile($backup);
                $this->fail('A corrupt runtime archive was accepted.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('integrity', $exception->getMessage());
            }
            $this->assertNotSame('ready', $backup->fresh()->state);
            Storage::disk('local')->assertMissing('site-backups/'.$backup->id.'.tar.gz');
        } else {
            $backup = $backups->reconcile($backup);
            $this->assertSame('ready', $backup->state);
            $this->assertSame('runtime', $backup->provenance);
            $this->assertSame('local', $backup->storage_disk);
            $this->assertTrue($backup->worker_cleanup_pending);
            $this->assertSame($body, Storage::disk('local')->get('site-backups/'.$backup->id.'.tar.gz'));
            try {
                $backups->delete($backup);
                $this->fail('Recovery snapshot could be deleted before runtime settlement.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('unfinished runtime', $exception->getMessage());
            }
        }
        $this->assertSame('ready', $environment->fresh()->status);
        $this->assertSame('runtime:'.$run->id, $environment->fresh()->worker_action_pending);
        Http::assertNotSent(fn (Request $request) => in_array($request->method(), ['POST', 'DELETE'], true));
        if (! $corrupt) {
            $run->update(['state' => 'succeeded']);
            $backups->cleanupRuntimeWorkerCopy($run);
            $this->assertFalse($backup->fresh()->worker_cleanup_pending);
            Http::assertSent(fn (Request $request) => $request->method() === 'DELETE');
        }
    }

    /**
     * A pending runtime archive waits read-only for the worker rather than creating a replacement.
     *
     * @return void
     */
    public function test_runtime_archival_waits_for_the_original_worker_snapshot(): void
    {
        [, $environment, $source, $candidate] = $this->fixture();
        $run = app(RuntimeUpgrades::class)->reserve($environment, $candidate, $source, $environment->site->organization_id, fn () => null);
        $run->update(['state' => 'queued']);
        Http::fake(['*/backups/'.$run->id => Http::response([], 404)]);
        $backup = app(SiteBackups::class)->reconcile(SiteBackup::findOrFail($run->id));
        $this->assertSame('queued', $backup->state);
        $this->assertSame('waiting_for_runtime_snapshot', $backup->phase);
        Http::assertNotSent(fn (Request $request) => $request->method() !== 'GET');
    }

    /**
     * Background monitoring must not replay a runtime POST after a lost response.
     *
     * @return void
     */
    public function test_background_monitoring_keeps_missing_unknown_operations_fenced_without_replaying_them(): void
    {
        [, $environment, $source, $candidate] = $this->fixture();
        $service = app(RuntimeUpgrades::class);
        $run = $service->reserve($environment, $candidate, $source, $environment->site->organization_id, fn () => null);
        $run->update(['state' => 'unknown', 'phase' => 'unconfirmed']);
        Http::fake(['*/runtime-upgrades/'.$run->id => Http::response([], 404)]);
        $job = new RunRuntimeUpgrade($run->id, auth('web')->id());
        $job->handle($service);
        $job->handle($service);
        $this->assertSame('unknown', $run->fresh()->state);
        $this->assertSame('runtime:'.$run->id, $environment->fresh()->worker_action_pending);
        Http::assertNotSent(fn (Request $request) => $request->method() !== 'GET');
    }

    /**
     * Reject open editing before creating portal fences or scheduling runtime work.
     *
     * @return void
     */
    public function test_open_theme_editing_prevents_runtime_reservation(): void
    {
        [, $environment, $source, $candidate] = $this->fixture();
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([
            '*/v1/worker' => Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'theme_editor_supported' => true]),
            '*/theme-editor' => Http::response(['state' => 'ready', 'theme_path' => '/var/www/html/public/wp-content/themes/example',
                'browser_available' => true, 'desktop_available' => false, 'ssh_host' => 'localhost',
                'error' => null, 'browser_unavailable_reason' => null, 'desktop_unavailable_reason' => null]),
        ]);
        try {
            app(RuntimeUpgrades::class)->reserve($environment, $candidate, $source, $environment->site->organization_id, fn () => null);
            $this->fail('Open theme editing was accepted.');
        } catch (ThemeEditingOpen $exception) {
            $this->assertStringContainsString('Close theme editing', $exception->getMessage());
        }
        $this->assertDatabaseCount('runtime_upgrade_runs', 0);
        $this->assertDatabaseCount('site_backups', 0);
        $this->assertNull($environment->fresh()->worker_action_pending);
        Queue::assertNotPushed(RunRuntimeUpgrade::class);
    }

    /**
     * Construct a confirmed two-environment worker placement and reviewed releases.
     *
     * @return array{Site, SiteEnvironment, array<string, mixed>, array<string, mixed>}
     */
    private function fixture(): array
    {
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example.test', 'token' => str_repeat('w', 32)]);
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example-org']);
        $organization->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        $site = $organization->sites()->create(['slug' => 'example', 'title' => 'Example']);
        $environment = $site->environments()->create(['name' => 'development', 'title' => 'Example', 'worker_site_slug' => 'example',
            'worker_connection_id' => $worker->id, 'worker_claim_confirmed' => true,
            'port' => 18082, 'url' => 'http://localhost:18082', 'status' => 'ready']);
        $site->environments()->create(['name' => 'staging', 'title' => 'Example', 'worker_site_slug' => 'example-staging',
            'worker_connection_id' => $worker->id, 'worker_claim_confirmed' => true,
            'port' => 18083, 'url' => 'http://localhost:18083', 'status' => 'ready']);
        $source = ['slug' => 'example', 'title' => 'Example', 'theme_slug' => 'example', 'environment' => 'development',
            'port' => 18082, 'url' => 'http://localhost:18082', 'status' => 'ready', 'error' => null,
            'runtime_reference' => 'ghcr.io/mirror-and-mountain/aeris-worker-release@sha256:'.str_repeat('a', 64),
            'runtime_version' => 'v1.0.0', 'mariadb_series' => '10.11'];
        $digest = 'sha256:'.str_repeat('b', 64);
        $images = ['mariadb' => 'docker.io/library/mariadb@'.$digest];
        foreach (['runtime', 'development-tools', 'setup', 'ssh', 'editor'] as $name) {
            $images[$name] = 'ghcr.io/mirror-and-mountain/aeris-worker-'.$name.'@'.$digest;
        }
        $candidate = ['reference' => 'ghcr.io/mirror-and-mountain/aeris-worker-release@'.$digest,
            'manifest' => ['schema_version' => 1, 'version' => 'v2.0.0', 'source_commit' => str_repeat('c', 40),
                'site_uid' => 33, 'site_gid' => 33, 'mariadb_series' => '11.4', 'images' => $images]];

        return [$site, $environment->fresh(), $source, $candidate];
    }
}
