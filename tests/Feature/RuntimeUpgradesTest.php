<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Sites\Services\RuntimeUpgrades;
use MM\Aeris\Users\Models\User;
use MM\Aeris\Workers\Models\WorkerConnection;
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
        config(['services.aeris_worker.local_portal_enabled' => true]);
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
        $path = "/sites/{$site->id}/environments/{$environment->id}/runtime";
        $this->post($path, ['version' => 'v2.0.0', 'reference' => $candidate['reference'], 'confirmation' => 'example', 'confirmed' => '1'])->assertStatus(409);
        $this->post($path.'/resolve', ['version' => 'v2.0.0'])->assertRedirect($path);
        $this->get($path)->assertOk()->assertSee($candidate['reference']);
        $this->post($path, ['version' => 'v2.0.0', 'reference' => $candidate['reference'], 'confirmation' => 'example', 'confirmed' => '1'])->assertRedirect($path);
        $this->assertTrue($seen);
        $this->get($path)->assertOk()->assertSee('queued')->assertSee('Check operation status');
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
        $run = $service->reserve($environment, $candidate, $source, null, fn () => null);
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
        $run = $service->reserve($environment, $candidate, $source, null, fn () => null);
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
        $run = $service->reserve($environment, $candidate, $source, null, fn () => null);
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
        $run = $service->reserve($environment, $candidate, $source, null, fn () => null);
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
        $run = $service->reserve($environment, $candidate, $source, null, fn () => null);
        $path = "/sites/{$site->id}/environments/{$environment->id}/runtime/{$run->id}/submit";
        $this->actingAs(User::factory()->create(['role' => 'view_only']), 'web');
        $this->post($path)->assertForbidden();
        $this->assertSame('reserved', $run->fresh()->state);
        $this->assertTrue($site->environments()->get()->every(fn ($member) => $member->worker_action_pending === 'runtime:'.$run->id));
        Http::assertNothingSent();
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
        $run = $service->reserve($environment, $candidate, $source, null, fn () => null);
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
            app(RuntimeUpgrades::class)->reserve($environment, $candidate, $source, null, fn () => null);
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
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example-org']);
        $organization->workerAssignments()->create(['worker_connection_id' => $environment->worker_connection_id]);
        $site->forceFill(['organization_id' => $organization->id])->saveOrFail();
        $manager = User::factory()->create(['role' => 'organization_manager']);
        $manager->organizationAssignments()->create(['organization_id' => $organization->id]);
        $this->actingAs($manager, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        config(['aeris.organizations_enabled' => true]);
        $service = app(RuntimeUpgrades::class);
        $run = $service->reserve($environment, $candidate, $source, $organization->id, fn () => null);
        Http::fake(function (Request $request) use ($manager, $source) {
            if (str_ends_with($request->url(), '/v1/sites/example')) {
                $manager->organizationAssignments()->delete();

                return Http::response($source);
            }
            $this->fail('A worker mutation was sent after the manager was unassigned.');
        });
        $path = "/organizations/{$organization->id}/sites/{$site->id}/environments/{$environment->id}/runtime/{$run->id}/submit";
        $this->post($path)->assertNotFound();
        $this->assertSame('reserved', $run->fresh()->state);
        $this->assertTrue($site->environments()->get()->every(fn ($member) => $member->worker_action_pending === 'runtime:'.$run->id));
        Http::assertSentCount(1);
    }

    /**
     * Construct a confirmed two-environment worker placement and reviewed releases.
     *
     * @return array{Site, SiteEnvironment, array<string, mixed>, array<string, mixed>}
     */
    private function fixture(): array
    {
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example.test', 'token' => str_repeat('w', 32)]);
        $site = Site::create(['slug' => 'example', 'title' => 'Example']);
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
