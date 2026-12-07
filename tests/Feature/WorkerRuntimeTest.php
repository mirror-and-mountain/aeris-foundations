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
        $digest = 'sha256:'.str_repeat('a', 64);
        $images = ['mariadb' => 'docker.io/library/mariadb@'.$digest];
        foreach (['runtime', 'development-tools', 'setup', 'ssh', 'editor'] as $name) {
            $images[$name] = 'ghcr.io/mirror-and-mountain/aeris-worker-'.$name.'@'.$digest;
        }

        return [
            'reference' => 'ghcr.io/mirror-and-mountain/aeris-worker-release@'.$digest,
            'manifest' => ['schema_version' => 1, 'version' => 'v1.0.0', 'source_commit' => str_repeat('b', 40),
                'site_uid' => 33, 'site_gid' => 33, 'mariadb_series' => '10.11', 'images' => $images],
        ];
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
        $this->get(route('workers.runtime.show', $worker))->assertOk()->assertSee('Existing environments are not upgraded');
        $this->post(route('workers.runtime.resolve', $worker), ['version' => 'v1.0.0'])
            ->assertRedirect(route('workers.runtime.show', $worker))->assertSessionHas('runtime_candidate');
        $this->get(route('workers.runtime.show', $worker))->assertOk()->assertSee('Release to approve')->assertSee($candidate['reference']);
        $this->post(route('workers.runtime.default', $worker), [
            'version' => 'v1.0.0', 'reference' => $candidate['reference'], 'confirmation' => 'wrong',
        ])->assertSessionHasErrors('confirmation');
        $this->assertNull($default);
        $this->post(route('workers.runtime.default', $worker), [
            'version' => 'v1.0.0', 'reference' => $candidate['reference'], 'confirmation' => 'East',
        ])->assertRedirect(route('workers.runtime.show', $worker))->assertSessionHas('status');
        $this->get(route('workers.runtime.show', $worker))->assertOk()->assertSee('v1.0.0')->assertSee($candidate['reference']);
    }

    /**
     * Reject mutable or mismatched worker metadata before presenting a release.
     *
     * @return void
     */
    public function test_transport_rejects_mutable_runtime_image(): void
    {
        $candidate = $this->candidate();
        $candidate['manifest']['images']['runtime'] = 'ghcr.io/mirror-and-mountain/aeris-worker-runtime:latest';
        Http::fake(['*/v1/worker/runtime-releases/resolve' => Http::response($candidate)]);
        $this->expectException(RuntimeException::class);
        (new AerisWorker('https://worker.example.test', str_repeat('a', 32)))->resolveRuntimeRelease('v1.0.0');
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
}
