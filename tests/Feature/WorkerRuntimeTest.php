<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Services\AerisWorker;
use RuntimeException;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class WorkerRuntimeTest extends TestCase
{
    use RefreshDatabase;
    use UsesPortalAuthentication;

    /**
     * Configure an authenticated operator and fixed release discovery.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->signInManager();
        config(['services.aeris_worker.local_portal_enabled' => true]);
        $this->withSession(['auth.password_confirmed_at' => time()]);
        Cache::put('aeris.worker-tags.v1', ['tags' => ['v1.0.0'], 'error' => null, 'checked_at' => now()->toIso8601String()], 600);
        Http::preventStrayRequests();
    }

    /**
     * Construct a valid immutable release candidate.
     *
     * @return array{reference: string, manifest: array<string, mixed>}
     */
    private function candidate(): array
    {
        return $this->workerRuntimeCandidate();
    }

    /**
     * Preview and explicitly select an immutable release for future sites.
     *
     * @return void
     */
    public function test_operator_reviews_and_selects_default_runtime_without_changing_existing_sites(): void
    {
        $worker = WorkerConnection::create(['name' => 'East', 'url' => 'https://worker.example.test', 'token' => str_repeat('a', 32)]);
        $candidate = $this->candidate();
        $candidate['manifest']['versions'] = [
            'amd64' => ['php' => '8.4.12', 'wp_cli' => '2.12.0', 'composer' => '2.8.12', 'node' => '22.19.0', 'npm' => '10.9.3'],
            'arm64' => ['php' => '8.4.13', 'wp_cli' => '2.12.0', 'composer' => '2.8.12', 'node' => '22.19.0', 'npm' => '10.9.3'],
        ];
        $default = null;
        Http::fake(function (Request $request) use (&$default, $candidate) {
            if ($request->method() === 'GET' && str_ends_with($request->url(), '/v1/worker/runtime-default')) {
                return Http::response(['release' => $default]);
            }
            if ($request->method() === 'POST' && str_ends_with($request->url(), '/v1/worker/runtime-releases/resolve')) {
                return Http::response($candidate);
            }
            if ($request->method() === 'PUT' && str_ends_with($request->url(), '/v1/worker/runtime-default')) {
                $this->assertSame($candidate['reference'], $request['reference']);
                $this->assertSame('v1.0.0', $request['version']);
                $default = $candidate;

                return Http::response(['release' => $default]);
            }
            $this->fail('Unexpected worker request.');
        });
        $this->get(route('workers.runtime.show', $worker))->assertOk()
            ->assertSee('No runtime is pinned to this worker')
            ->assertSee('Before creating environments on it')
            ->assertSee('Existing environments keep their current runtime');
        $this->post(route('workers.runtime.resolve', $worker), ['version' => 'v1.0.0'])
            ->assertRedirect(route('workers.runtime.show', $worker))->assertSessionHas('runtime_candidate');
        $this->get(route('workers.runtime.show', $worker))->assertOk()
            ->assertSee('Release to approve')->assertSee('Pin runtime for new environments')->assertSee($candidate['reference'])
            ->assertSee('PHP')->assertSee('WP-CLI')->assertSee('Composer')->assertSee('Node.js')->assertSee('npm')
            ->assertSeeInOrder(['<table class="data-table">', '<th scope="row">MariaDB series</th>', '<td colspan="2">10.11</td>', '<th scope="row">PHP</th>'], false)
            ->assertSee('8.4.12')->assertSee('8.4.13')->assertSee('2.12.0')->assertSee('2.8.12')->assertSee('22.19.0')->assertSee('10.9.3');
        $this->post(route('workers.runtime.default', $worker), [
            'version' => 'v1.0.0', 'reference' => $candidate['reference'], 'confirmation' => 'wrong',
        ])->assertSessionHasErrors('confirmation');
        $this->assertNull($default);
        $this->post(route('workers.runtime.default', $worker), [
            'version' => 'v1.0.0', 'reference' => $candidate['reference'], 'confirmation' => 'East',
        ])->assertRedirect(route('workers.runtime.show', $worker))->assertSessionHas('status');
        $this->get(route('workers.runtime.show', $worker))->assertOk()->assertSee('v1.0.0')->assertSee($candidate['reference'])
            ->assertSeeInOrder(['<table class="data-table">', '<th scope="row">MariaDB series</th>', '<td colspan="2">10.11</td>', '<th scope="row">PHP</th>'], false)
            ->assertSee('8.4.12')->assertSee('8.4.13');
    }

    /**
     * Keep release review and default selection independently rate limited.
     *
     * @return void
     */
    public function test_review_requests_do_not_exhaust_default_selection_limit(): void
    {
        $worker = WorkerConnection::create(['name' => 'East', 'url' => 'https://worker.example.test', 'token' => str_repeat('a', 32)]);
        $candidate = $this->candidate();
        Http::fake([
            '*/v1/worker/runtime-releases/resolve' => Http::response($candidate),
            '*/v1/worker/runtime-default' => Http::response(['release' => $candidate]),
        ]);

        for ($i = 0; $i < 3; $i++) {
            $this->post(route('workers.runtime.resolve', $worker), ['version' => 'v1.0.0'])->assertRedirect();
        }
        $this->post(route('workers.runtime.resolve', $worker), ['version' => 'v1.0.0'])->assertStatus(429);

        $input = ['version' => 'v1.0.0', 'reference' => $candidate['reference'], 'confirmation' => 'East'];
        $this->post(route('workers.runtime.default', $worker), $input)->assertSessionHas('status');
        for ($i = 0; $i < 2; $i++) {
            $this->post(route('workers.runtime.default', $worker), $input)->assertSessionHasErrors('runtime');
        }
        $this->post(route('workers.runtime.default', $worker), $input)->assertStatus(429);
    }

    /**
     * Show unavailable metadata for releases published before component versions.
     *
     * @return void
     */
    public function test_older_runtime_release_indicates_component_versions_are_unavailable(): void
    {
        $worker = WorkerConnection::create(['name' => 'East', 'url' => 'https://worker.example.test', 'token' => str_repeat('a', 32)]);
        Http::fake(['*/v1/worker/runtime-default' => Http::response(['release' => $this->candidate()])]);
        $this->get(route('workers.runtime.show', $worker))->assertOk()
            ->assertSeeInOrder(['<table class="data-table">', '<th scope="row">MariaDB series</th>', '<td colspan="2">10.11</td>', '</table>'], false)
            ->assertSee('Other component versions were not recorded for this release.');
    }

    /**
     * Reject invalid or incomplete component versions from the worker.
     *
     * @return void
     */
    public function test_transport_rejects_invalid_component_versions(): void
    {
        $candidate = $this->candidate();
        $candidate['manifest']['versions'] = [
            'amd64' => ['php' => 'latest', 'wp_cli' => '2.12.0', 'composer' => '2.8.12', 'node' => '22.19.0', 'npm' => '10.9.3'],
            'arm64' => ['php' => '8.4.13', 'wp_cli' => '2.12.0', 'composer' => '2.8.12', 'node' => '22.19.0', 'npm' => '10.9.3'],
        ];
        Http::fake(['*/v1/worker/runtime-releases/resolve' => Http::response($candidate)]);
        $this->expectException(RuntimeException::class);
        (new AerisWorker('https://worker.example.test', str_repeat('a', 32)))->resolveRuntimeRelease('v1.0.0');
    }

    /**
     * Reject mutable or mismatched worker metadata before presenting a release.
     *
     * @return void
     */
    public function test_transport_rejects_mutable_runtime_image(): void
    {
        $digest = '@sha256:'.str_repeat('a', 64);
        $mutations = [
            'mutable application image' => fn (array &$manifest) => $manifest['applications']['meros']['runtime'] = 'ghcr.io/mirror-and-mountain/aeris-worker-meros-runtime:latest',
            'image under another application' => fn (array &$manifest) => $manifest['applications']['meros']['setup'] = 'ghcr.io/mirror-and-mountain/aeris-worker-laravel-setup'.$digest,
            'application image as shared' => fn (array &$manifest) => $manifest['images']['ssh'] = 'ghcr.io/mirror-and-mountain/aeris-worker-meros-ssh'.$digest,
            'missing registered application' => function (array &$manifest): void {
                unset($manifest['applications']['meros']);
            },
            'reserved application ID' => fn (array &$manifest) => $manifest['applications']['runtime'] = $manifest['applications']['laravel'],
            'previous schema' => fn (array &$manifest) => $manifest['schema_version'] = 1,
        ];
        $candidate = $this->candidate();
        Http::fake(['*/v1/worker/runtime-releases/resolve' => function () use (&$candidate) {
            return Http::response($candidate);
        }]);
        $worker = new AerisWorker('https://worker.example.test', str_repeat('a', 32));
        $this->assertSame('ghcr.io/mirror-and-mountain/aeris-worker-release'.$digest, $worker->resolveRuntimeRelease('v1.0.0')['reference']);
        foreach ($mutations as $case => $mutate) {
            $candidate = $this->candidate();
            $mutate($candidate['manifest']);
            try {
                $worker->resolveRuntimeRelease('v1.0.0');
                $this->fail("Accepted runtime manifest with $case.");
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * Require approval of the release reviewed for the same worker.
     *
     * @return void
     */
    public function test_default_selection_requires_the_reviewed_release_and_worker(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $worker = WorkerConnection::create(['name' => 'East', 'url' => 'https://worker.example.test', 'token' => str_repeat('a', 32)]);
        $other = WorkerConnection::create(['name' => 'West', 'url' => 'https://other.example.test', 'token' => str_repeat('b', 32)]);
        $candidate = $this->candidate();
        $input = ['version' => 'v1.0.0', 'reference' => $candidate['reference'], 'confirmation' => 'East'];
        Http::fake(['*/v1/worker/runtime-releases/resolve' => Http::response($candidate)]);

        $this->post(route('workers.runtime.default', $worker), $input)->assertSessionHasErrors('runtime');
        $this->post(route('workers.runtime.resolve', $worker), ['version' => 'v1.0.0'])->assertRedirect();
        $this->post(route('workers.runtime.default', $worker), [
            ...$input, 'reference' => 'ghcr.io/mirror-and-mountain/aeris-worker-release@sha256:'.str_repeat('c', 64),
        ])->assertSessionHasErrors('runtime');
        $this->post(route('workers.runtime.default', $other), [
            ...$input, 'confirmation' => 'West',
        ])->assertSessionHasErrors('runtime');
        Http::assertSentCount(1);
    }

    /**
     * Verify the approved upgrade identity and explicit recovery confirmation.
     *
     * @return void
     */
    public function test_runtime_upgrade_transport_uses_the_same_approved_operation(): void
    {
        $candidate = $this->candidate();
        $id = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee';
        $recoveryId = 'bbbbbbbb-cccc-4ddd-8eee-ffffffffffff';
        $status = ['operation_id' => $id, 'site_slug' => 'example', 'backup_id' => $id,
            'reference' => $candidate['reference'], 'version' => 'v1.0.0', 'state' => 'queued',
            'phase' => 'queued', 'error' => null];
        Http::fake(function (Request $request) use ($id, $recoveryId, $candidate, $status) {
            if ($request->method() === 'POST' && str_ends_with($request->url(), '/runtime-upgrades')) {
                $this->assertSame($id, $request['operation_id']);
                $this->assertSame($candidate['reference'], $request['reference']);
                $this->assertTrue($request['confirmed']);
            } elseif ($request->method() === 'POST' && str_ends_with($request->url(), '/recovery')) {
                $this->assertSame($recoveryId, $request['recovery_id']);
                $this->assertTrue($request['confirmed']);

                return Http::response($status + ['recovery_id' => $recoveryId]);
            } else {
                $this->assertSame('GET', $request->method());
                $this->assertStringEndsWith('/runtime-upgrades/'.$id, $request->url());
            }

            return Http::response($status);
        });
        $worker = new AerisWorker('https://worker.example.test', str_repeat('a', 32));
        $this->assertSame($status, $worker->startRuntimeUpgrade('example', $id, 'v1.0.0', $candidate['reference']));
        $this->assertSame($status, $worker->runtimeUpgradeStatus('example', $id, 'v1.0.0', $candidate['reference']));
        $this->assertSame($status + ['recovery_id' => $recoveryId], $worker->recoverRuntimeUpgrade('example', $id, $recoveryId, 'v1.0.0', $candidate['reference']));
    }

    /**
     * Do not accept a status for another backup.
     *
     * @return void
     */
    public function test_runtime_upgrade_transport_rejects_mismatched_status(): void
    {
        $candidate = $this->candidate();
        $id = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee';
        Http::fake(['*/runtime-upgrades/'.$id => Http::response([
            'operation_id' => $id, 'site_slug' => 'example',
            'backup_id' => 'bbbbbbbb-cccc-4ddd-8eee-ffffffffffff',
            'reference' => $candidate['reference'], 'version' => 'v1.0.0',
            'state' => 'succeeded', 'phase' => 'complete', 'outcome' => 'upgraded', 'error' => null,
        ])]);

        $this->expectException(RuntimeException::class);
        (new AerisWorker('https://worker.example.test', str_repeat('a', 32)))
            ->runtimeUpgradeStatus('example', $id, 'v1.0.0', $candidate['reference']);
    }

    /**
     * A recovery response must identify the recovery that was submitted.
     *
     * @return void
     */
    public function test_runtime_recovery_transport_rejects_another_recovery_id(): void
    {
        $candidate = $this->candidate();
        $id = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee';
        Http::fake(['*/recovery' => Http::response([
            'operation_id' => $id, 'site_slug' => 'example', 'backup_id' => $id,
            'reference' => $candidate['reference'], 'version' => 'v1.0.0',
            'state' => 'queued', 'phase' => 'queued recovery', 'error' => null,
            'recovery_id' => 'cccccccc-dddd-4eee-8fff-aaaaaaaaaaaa',
        ])]);

        $this->expectException(RuntimeException::class);
        (new AerisWorker('https://worker.example.test', str_repeat('a', 32)))
            ->recoverRuntimeUpgrade('example', $id, 'bbbbbbbb-cccc-4ddd-8eee-ffffffffffff', 'v1.0.0', $candidate['reference']);
    }

    /**
     * Retain validated immutable runtime metadata from worker site observations.
     *
     * @return void
     */
    public function test_worker_site_includes_validated_runtime_metadata(): void
    {
        $candidate = $this->candidate();
        Http::fake(['*/v1/sites/example' => Http::response([
            'application' => 'meros', 'slug' => 'example', 'title' => 'Example', 'port' => 8080, 'url' => 'http://localhost:8080',
            'status' => 'ready', 'error' => null, 'runtime_reference' => $candidate['reference'],
            'runtime_version' => 'v1.0.0', 'mariadb_series' => '10.11',
        ])]);
        $site = (new AerisWorker('https://worker.example.test', str_repeat('a', 32)))->getSite('example');
        $this->assertSame($candidate['reference'], $site['runtime_reference']);
        $this->assertSame('v1.0.0', $site['runtime_version']);
        $this->assertSame('10.11', $site['mariadb_series']);
    }

    /**
     * Reject mutable runtime references returned for an environment.
     *
     * @return void
     */
    public function test_worker_site_rejects_mutable_runtime_metadata(): void
    {
        Http::fake(['*/v1/sites/example' => Http::response([
            'application' => 'meros', 'slug' => 'example', 'title' => 'Example', 'port' => 8080, 'url' => 'http://localhost:8080',
            'status' => 'ready', 'error' => null, 'runtime_reference' => 'ghcr.io/mirror-and-mountain/aeris-worker-release:latest',
            'runtime_version' => 'v1.0.0', 'mariadb_series' => '10.11',
        ])]);
        $this->expectException(RuntimeException::class);
        (new AerisWorker('https://worker.example.test', str_repeat('a', 32)))->getSite('example');
    }

    /**
     * Require an explicit outcome before treating a worker status as successful.
     *
     * @return void
     */
    public function test_runtime_upgrade_transport_rejects_success_without_an_outcome(): void
    {
        $candidate = $this->candidate();
        $id = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee';
        Http::fake(['*/runtime-upgrades/'.$id => Http::response([
            'operation_id' => $id, 'site_slug' => 'example', 'backup_id' => $id,
            'reference' => $candidate['reference'], 'version' => 'v1.0.0',
            'state' => 'succeeded', 'phase' => 'complete', 'error' => null,
        ])]);
        $this->expectException(RuntimeException::class);
        (new AerisWorker('https://worker.example.test', str_repeat('a', 32)))
            ->runtimeUpgradeStatus('example', $id, 'v1.0.0', $candidate['reference']);
    }
}
