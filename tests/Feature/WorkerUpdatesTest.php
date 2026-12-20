<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Workers\Jobs\CheckWorkerStatus;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Services\WorkerReleases;
use MM\Aeris\Workers\Services\WorkerUpdates;
use MM\Aeris\Workers\Services\WorkerVersion;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class WorkerUpdatesTest extends TestCase
{
    use RefreshDatabase;
    use UsesPortalAuthentication;

    protected function setUp(): void
    {
        parent::setUp();
        $this->signInManager();
        config(['services.aeris_worker.local_portal_enabled' => true]);
        $this->withSession(['auth.password_confirmed_at' => time()]);
        Http::preventStrayRequests();
    }

    private function worker(): WorkerConnection
    {
        return WorkerConnection::create(['name' => 'East', 'url' => 'https://worker.example.test:8443', 'token' => str_repeat('secret', 8), 'source_version' => 'v0.9.0']);
    }

    /**
     * Keep capacity snapshots typed across manual refreshes and page rendering.
     *
     * @return void
     */
    public function test_manual_status_check_preserves_typed_capacity(): void
    {
        $worker = $this->worker();
        $capacity = $this->workerCapacity();
        $capacity['hostname'] = 'worker.example';
        Http::fake(['*/v1/worker' => Http::response([
            'service' => 'aeris-worker', 'api_version' => '1', 'version' => 'v1.0.0',
            'updates_supported' => false, 'resources' => $capacity,
        ])]);

        for ($check = 0; $check < 2; $check++) {
            $this->post(route('workers.check', $worker))->assertSessionHas('status');
            $this->assertSame($capacity, $worker->fresh()->resource_status);
            $this->assertSame($capacity, json_decode($worker->fresh()->getRawOriginal('resource_status'), true, flags: JSON_THROW_ON_ERROR));
        }
        $this->get(route('workers.show', $worker))->assertOk()
            ->assertSee($capacity['host_id'])->assertSee('worker.example')->assertSee('Configured site allowance')->assertSee('100000m / 100000 MiB');
    }

    /**
     * Show reported host details in their own card without trusting its markup.
     *
     * @return void
     */
    public function test_host_information_is_separate_and_escapes_the_reported_hostname(): void
    {
        $worker = $this->worker();
        $capacity = $this->workerCapacity();
        $capacity['hostname'] = '<worker-host>';
        $worker->update(['resource_status' => $capacity]);
        $response = $this->get(route('workers.show', $worker))->assertOk()
            ->assertSeeInOrder(['Connection status', 'Host information', 'Reported hostname', 'Worker updates'])
            ->assertSee('&lt;worker-host&gt;', false)->assertDontSee('<worker-host>', false)
            ->assertDontSee('A containerized worker may report its container hostname rather than the physical server.')
            ->assertDontSee('Status was last checked with the connection.')
            ->assertDontSee('Separate workers on the same server do not automatically coordinate their resource budgets.');
        $this->assertMatchesRegularExpression('/<\\/article>\\s*<article class="card">\\s*<h2>Host information<\\/h2>/',
            $response->getContent());
        $this->assertMatchesRegularExpression('/Host information<\\/h2>.*?<table class="data-table">.*?Reported hostname.*?&lt;worker-host&gt;.*?<\\/table>/s',
            $response->getContent());
        $this->assertMatchesRegularExpression('/Connection status.*?Test connection.*?Remove connection.*?<\\/article>\\s*<article class="card">\\s*<h2>Host information/s',
            $response->getContent());
    }

    /**
     * Show resource allowances in the host overview.
     *
     * @return void
     */
    public function test_worker_host_information_shows_resource_allowances(): void
    {
        $worker = $this->worker();
        $capacity = array_replace($this->workerCapacity(), [
            'hostname' => 'worker.example',
            'capacity' => ['cpu_millis' => 120000, 'memory_mb' => 120000],
            'overhead' => ['cpu_millis' => 12000, 'memory_mb' => 12000],
            'environments_registered' => 1,
            'environment_limit_supported' => true, 'max_environments' => 3, 'environment_slots_used' => 2,
            'disk_quota_supported' => true, 'disk_budget_mb' => 1000, 'disk_reserved_mb' => 400, 'disk_remaining_mb' => 600,
            'full_site_reservations' => false, 'hybrid_reservations' => true,
            'site_limit' => 1, 'sites_reserved' => 0, 'sites_remaining' => 1,
        ]);
        $worker->update(['resource_status' => $capacity]);

        $this->get(route('workers.show', $worker))->assertOk()
            ->assertSeeInOrder([
                'Reported hostname', 'Name reported by the worker or configured by its operator.',
                'Worker identity', 'Identifier for the worker data directory.',
                'Detected host capacity', 'CPU and memory detected for the container host, subject to worker limits.',
                'Reserved host headroom', 'Minimum CPU and memory kept out of the allowance for host overhead.',
                'Configured site allowance', 'CPU and memory available for environment reservations, after host headroom.',
                'Reserved allowance', 'CPU and memory reserved by environments, not their current usage.',
                'Unreserved allowance', 'Allowance available for additional environment reservations.',
                'Registered environments (including stopped and failed)', 'Environments recorded by this worker, regardless of state.',
                'Environment slots', '2 /', '3', 'Used slots include installed environments and active reservations.',
                'Disk quotas', 'Whether this worker can enforce disk limits for environment sizes.',
                'Disk quota allowance', 'Total disk quota configured for environment reservations.',
                'Reserved disk quota', 'Quota reserved by installed environments, not actual disk usage.',
                'Unreserved disk quota', 'Quota available for additional environments; physical free disk may differ.',
            ]);
        $capacity['disk_quota_supported'] = false;
        $capacity['max_environments'] = 0;
        $worker->update(['resource_status' => $capacity]);
        $this->get(route('workers.show', $worker))->assertOk()
            ->assertSee('Whether this worker can enforce disk limits for environment sizes.')
            ->assertSee('No configured limit')
            ->assertDontSee('Total disk quota configured for environment reservations.');
    }

    /**
     * Apply scheduled observations without serializing capacity a second time.
     *
     * @return void
     */
    public function test_scheduled_status_check_preserves_typed_capacity(): void
    {
        $worker = $this->worker();
        $capacity = $this->workerCapacity();
        $worker->forceFill(['status_check_lease' => 'capacity-check', 'status_check_expires_at' => now()->addMinutes(5)])->saveOrFail();
        Http::fake(['*/v1/worker' => Http::response([
            'service' => 'aeris-worker', 'api_version' => '1', 'version' => 'v1.0.0',
            'updates_supported' => false, 'resources' => $capacity,
        ])]);

        (new CheckWorkerStatus($worker->id, 'capacity-check'))->handle(app(WorkerUpdates::class));

        $this->assertSame($capacity, $worker->fresh()->resource_status);
        $this->assertNull($worker->fresh()->status_check_lease);
        $this->get(route('workers.show', $worker))->assertOk()
            ->assertSee('Configured site allowance')->assertSee('100000m / 100000 MiB');
    }

    /**
     * Report only validated snapshots and make worker failures explicit.
     *
     * @return void
     */
    public function test_worker_usage_is_manual_validated_and_reports_errors(): void
    {
        $worker = $this->worker();
        $this->get(route('workers.show', $worker))->assertOk()->assertSee('Refresh usage');
        Http::assertNothingSent();
        $row = ['slug' => 'example', 'environment' => 'development', 'containers' => 2,
            'cpu_percent' => 110.5, 'memory_bytes' => 1048576, 'memory_limit_bytes' => 2097152, 'secret' => 'discard'];
        Http::fake(['*/v1/worker/usage' => Http::sequence()
            ->push(['environments' => [$row]])
            ->push(['environments' => [$row, $row]])
            ->push(['error' => 'usage_unsupported'], 501)]);
        $this->getJson(route('workers.usage', $worker))->assertOk()->assertJsonPath('environments.0.cpu_percent', 110.5)
            ->assertJsonMissingPath('environments.0.secret');
        $this->getJson(route('workers.usage', $worker))->assertStatus(502)->assertJsonPath('message', 'The worker returned an invalid usage response.');
        $this->getJson(route('workers.usage', $worker))->assertStatus(502)->assertJsonPath('message', 'This worker does not support Docker usage inspection.');
    }

    /**
     * Allow existing double-encoded snapshots to be refreshed from the page.
     *
     * @return void
     */
    public function test_double_encoded_capacity_shows_unverified_until_refreshed(): void
    {
        $worker = $this->worker();
        $capacity = $this->workerCapacity();
        DB::table('worker_connections')->where('id', $worker->id)->update([
            'resource_status' => json_encode(json_encode($capacity, JSON_THROW_ON_ERROR), JSON_THROW_ON_ERROR),
        ]);

        $this->get(route('workers.show', $worker))->assertOk()
            ->assertSee('Host capacity has not been verified. Refresh the worker connection before placement.')
            ->assertDontSee($capacity['host_id']);
        Http::assertNothingSent();

        Http::fake(['*/v1/worker' => Http::response([
            'service' => 'aeris-worker', 'api_version' => '1', 'resources' => $capacity,
        ])]);
        $this->post(route('workers.check', $worker))->assertSessionHas('status');
        $this->assertSame($capacity, $worker->fresh()->resource_status);
        $this->get(route('workers.show', $worker))->assertOk()->assertSee($capacity['host_id']);
    }

    public function test_worker_table_uses_observations_without_any_network_fanout_and_actions_move_to_details(): void
    {
        Http::fake();
        $worker = $this->worker();
        $this->get('/workers')->assertOk()->assertSee('data-table')->assertSee(route('workers.show', $worker))
            ->assertSee('Unknown — never checked')->assertDontSee('v0.9.0')->assertDontSee('Request Cloudflare tunnel');
        $worker->update(['installed_version' => 'v1.0.0', 'connection_status' => 'online', 'checked_at' => now(), 'last_seen_at' => now()]);
        $this->get('/workers')->assertSee('Online at last check')->assertSee('v1.0.0')->assertSee($worker->fresh()->checked_at->toIso8601String());
        $this->travel(6)->minutes();
        $this->get('/workers')->assertSee('Unknown — check stale');
        config(['aeris.cloudflare_provisioning_enabled' => true]);
        $this->get(route('workers.show', $worker))->assertOk()->assertSee('Request Cloudflare tunnel')->assertSee('Remove connection')->assertDontSee($worker->token);
        Http::assertNothingSent();
    }

    /**
     * Hide the documented development limitation while preserving actionable errors.
     *
     * @return void
     */
    public function test_unmanaged_worker_update_reason_is_hidden_and_other_reasons_are_preserved(): void
    {
        $worker = $this->worker();
        $message = 'Updates from the portal require a managed worker installation. Development workers running directly from source are updated from their source checkout.';
        foreach (['remote updates are available only in an installed worker service', 'Remote updates are available only in an installed worker service', $message] as $reason) {
            $worker->update(['updates_supported' => false, 'updates_unavailable_reason' => $reason]);
            $this->get(route('workers.show', $worker))->assertOk()->assertDontSee($message)
                ->assertDontSee('remote updates are available only in an installed worker service');
        }
        $worker->update(['updates_unavailable_reason' => 'The configured Go compiler is unavailable.']);
        $this->get(route('workers.show', $worker))->assertOk()->assertSee('The configured Go compiler is unavailable.');
        Http::assertNothingSent();
    }

    public function test_worker_update_section_shows_check_time_and_action_only_for_available_updates(): void
    {
        $worker = $this->worker();
        $this->get(route('workers.show', $worker))->assertOk()->assertSee('Never checked for updates.')
            ->assertSee('Update support is unknown or unavailable')->assertDontSee('Update available');

        $worker->update(['installed_version' => 'v1.0.0', 'updates_supported' => true, 'update_state' => 'idle']);
        Http::fake(['api.github.com/*' => Http::response([['name' => 'v1.0.0']])]);
        $this->get(route('workers.show', $worker))->assertOk()->assertSee('Checked for updates')
            ->assertSee('seconds ago')->assertDontSee('Update available')->assertDontSee('Update state:')
            ->assertDontSee('Update status checked:')->assertDontSee('No newer eligible version');

        Cache::flush();
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['api.github.com/*' => Http::response([['name' => 'v1.1.0']])]);
        $this->get(route('workers.show', $worker))->assertOk()->assertSee('Update available')
            ->assertSee('v1.1.0')->assertSee(route('workers.updates.store', $worker))
            ->assertSee('Update worker')->assertSee('Type East to confirm');

        $worker->update(['update_state' => 'uncertain', 'update_version' => 'v1.1.0', 'update_error' => 'Update outcome is unconfirmed.']);
        $this->get(route('workers.show', $worker))->assertOk()->assertSee('Update uncertain')
            ->assertSee('Update outcome is unconfirmed.')->assertSee('reload status')
            ->assertDontSee('Update available')->assertDontSee('Update worker');

        $worker->update(['update_state' => 'idle', 'update_error' => null]);
        Cache::flush();
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['api.github.com/*' => Http::response([], 429)]);
        $this->get(route('workers.show', $worker))->assertOk()->assertSee('Checked for updates')
            ->assertSee('GitHub rate limit')->assertDontSee('Update available')->assertDontSee('Update worker');
    }

    /**
     * Explain expiry while offering renewal without exposing credential material.
     *
     * @return void
     */
    public function test_worker_certificate_expiry_links_to_managed_identity_renewal(): void
    {
        $worker = $this->worker();
        $worker->update(['bundle_platform' => 'darwin/arm64', 'tls_expires_at' => now()->addDays(30),
            'tls_identity' => ['ca_cert' => 'private-ca', 'client_cert' => 'client', 'client_key' => 'private-key']]);

        $this->get(route('workers.show', $worker))->assertOk()
            ->assertSee('Certificates expire')->assertSee('Renew worker certificates')
            ->assertSee(route('workers.identity.store', $worker))
            ->assertSee('including after expiry')->assertSee('Prepare renewal')
            ->assertDontSee('Certificate renewal is not yet supported')
            ->assertDontSee('private-key');
    }

    public function test_semver_ordering_handles_prerelease_numeric_identifiers_metadata_and_large_numbers(): void
    {
        $ordered = ['v1.0.0-alpha', 'v1.0.0-alpha.2', 'v1.0.0-alpha.10', 'v1.0.0-beta', 'v1.0.0-rc.1', 'v1.0.0', 'v1.0.1', 'v999999999999999999999.0.0'];
        for ($i = 1; $i < count($ordered); $i++) {
            $this->assertGreaterThan(0, WorkerVersion::compare($ordered[$i], $ordered[$i - 1]));
        }
        $this->assertSame(0, WorkerVersion::compare('v1.2.3+build.2', 'v1.2.3+build.1'));
        $this->assertFalse(WorkerVersion::valid('v1.2.3-01'));
        $this->assertFalse(WorkerVersion::valid('v01.2.3'));
        $this->assertFalse(WorkerVersion::valid('v1.2.3;exit'));
        $this->assertFalse(WorkerVersion::upgrade('v2.0.0-rc.1', 'v1.0.0'));
        $this->assertTrue(WorkerVersion::upgrade('v1.0.0', 'v1.0.0-rc.1'));
    }

    public function test_tag_discovery_is_fixed_cached_filters_invalid_tags_and_handles_rate_limits(): void
    {
        Http::fake(['api.github.com/*' => Http::sequence()->push([
            ['name' => 'main'], ['name' => 'v1.2.0'], ['name' => 'v1.10.0'], ['name' => 'v2.0.0-rc.1'], ['name' => 'v01.0.0'],
        ])->push(['message' => 'private raw diagnostic'], 429)]);
        $releases = app(WorkerReleases::class);
        $tags = $releases->tags();
        $this->assertSame(['v1.10.0', 'v1.2.0'], $releases->upgrades($tags['tags'], 'v1.1.0'));
        $releases->tags();
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => str_starts_with($request->url(), 'https://api.github.com/repos/mirror-and-mountain/aeris-worker/tags?'));
        Cache::flush();
        $limited = $releases->tags();
        $this->assertStringContainsString('rate limit', $limited['error']);
        $this->assertStringNotContainsString('private raw', $limited['error']);
        $this->assertSame([], $limited['tags']);
        $this->assertSame($limited, $releases->tags());
    }

    public function test_update_acceptance_restart_mismatch_and_running_version_confirmation_are_distinct(): void
    {
        $worker = $this->worker();
        $worker->update(['tls_identity' => ['ca_cert' => 'per-worker-ca', 'client_cert' => 'per-worker-client', 'client_key' => 'private-client-key']]);
        $version = 'v1.0.0';
        $state = 'idle';
        $target = null;
        $offline = false;
        Http::fake(function ($request, $options) use (&$version, &$state, &$target, &$offline) {
            if (str_contains($request->url(), 'api.github.com')) {
                return Http::response([['name' => 'v1.1.0'], ['name' => 'v2.0.0-rc.1']]);
            }
            if ($offline) {
                throw new ConnectionException('secret credential-bearing exception');
            }
            $this->assertSame('per-worker-ca', file_get_contents($options['verify']));
            $this->assertSame('per-worker-client', file_get_contents($options['cert']));
            $this->assertSame('private-client-key', file_get_contents($options['ssl_key']));
            if ($request->method() === 'POST') {
                $state = 'accepted';
                $target = $request['version'];

                return Http::response(['state' => 'accepted', 'version' => $target], 202);
            }
            if (str_ends_with($request->url(), '/updates')) {
                return Http::response(['state' => $state, 'version' => $target, 'error' => null]);
            }

            return Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'version' => $version, 'updates_supported' => true]);
        });
        $this->post(route('workers.check', $worker))->assertSessionHas('status');
        $this->assertSame('v1.0.0', $worker->fresh()->installed_version);
        $this->get(route('workers.show', $worker))->assertSee('v1.1.0')->assertDontSee('v2.0.0-rc.1');
        $this->post(route('workers.updates.store', $worker), ['version' => 'v1.1.0', 'confirmation' => 'wrong'])->assertSessionHasErrors('confirmation');
        $this->post(route('workers.updates.store', $worker), ['version' => 'v1.1.0', 'confirmation' => 'East'])->assertSessionHas('status');
        $this->assertSame('accepted', $worker->fresh()->update_state);
        $this->assertSame('v1.0.0', $worker->fresh()->installed_version);
        Http::assertSent(fn ($request) => $request->method() === 'POST' && $request->url() === $worker->url.'/v1/worker/updates'
            && $request['version'] === 'v1.1.0' && $request->hasHeader('Authorization', 'Bearer '.$worker->token));
        $offline = true;
        $this->post(route('workers.check', $worker))->assertSessionHasErrors('worker');
        $this->assertSame('uncertain', $worker->fresh()->update_state);
        $this->assertSame('offline', $worker->fresh()->connection_status);
        $this->get('/workers')->assertSee('connection uncertain')->assertDontSee('secret credential-bearing');
        $offline = false;
        $state = 'succeeded';
        $this->post(route('workers.check', $worker));
        $this->assertSame('uncertain', $worker->fresh()->update_state);
        $version = 'v1.1.0';
        $this->post(route('workers.check', $worker));
        $this->assertSame('succeeded', $worker->fresh()->update_state);
        $this->assertSame('v1.1.0', $worker->fresh()->installed_version);
        $this->get('/workers')->assertSee('Online at last check');
    }

    public function test_unpublished_downgrade_and_prerelease_targets_never_send_update_and_routes_require_privilege(): void
    {
        $worker = $this->worker();
        Http::fake([
            'api.github.com/*' => Http::response([['name' => 'v1.0.0'], ['name' => 'v2.0.0-rc.1']]),
            '*/v1/worker' => Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'version' => 'v1.0.0', 'updates_supported' => true]),
            '*/v1/worker/updates' => Http::response(['state' => 'idle', 'version' => null, 'error' => null]),
        ]);
        foreach (['v1.0.0', 'v9.0.0', 'v2.0.0-rc.1'] as $version) {
            $this->post(route('workers.updates.store', $worker), ['version' => $version, 'confirmation' => 'East'])->assertSessionHasErrors('worker');
        }
        Http::assertNotSent(fn ($request) => $request->method() === 'POST');
        $this->travel(61)->seconds();
        session()->forget('auth.password_confirmed_at');
        $this->post(route('workers.updates.store', $worker), [])->assertRedirect('/confirm-password');
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->requireManagementMfa(true);
        $this->post(route('workers.updates.store', $worker), [])->assertRedirect('/security');
        $this->requireManagementMfa(false);
        $manager = auth('web')->user();
        $manager->update(['role' => PortalRole::ViewOnly]);
        $this->get(route('workers.show', $worker))->assertForbidden();
        $this->post(route('workers.updates.store', $worker), [])->assertForbidden();
    }

    /**
     * Restrict worker usage snapshots to infrastructure managers.
     *
     * @return void
     */
    public function test_worker_usage_requires_management_access(): void
    {
        $worker = $this->worker();
        auth('web')->user()->update(['role' => PortalRole::ViewOnly]);
        $this->getJson(route('workers.usage', $worker))->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_bad_acceptance_and_worker_failure_diagnostics_are_never_success_or_secret_exposure(): void
    {
        $worker = $this->worker();
        $state = 'idle';
        Http::fake(function ($request) use (&$state) {
            if (str_contains($request->url(), 'api.github.com')) {
                return Http::response([['name' => 'v1.1.0']]);
            }
            if ($request->method() === 'POST') {
                $state = 'running';

                return Http::response(['state' => 'accepted', 'version' => 'v9.0.0'], 202);
            }
            if (str_ends_with($request->url(), '/updates')) {
                return Http::response(['state' => $state, 'version' => $state === 'idle' ? null : 'v1.1.0',
                    'error' => $state === 'failed' ? 'PRIVATE KEY secret-worker-token' : null]);
            }

            return Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'version' => 'v1.0.0', 'updates_supported' => true]);
        });
        $this->post(route('workers.updates.store', $worker), ['version' => 'v1.1.0', 'confirmation' => 'East'])->assertSessionHas('status');
        $this->assertSame('uncertain', $worker->fresh()->update_state);
        $this->post(route('workers.check', $worker));
        $this->assertSame('running', $worker->fresh()->update_state);
        $state = 'failed';
        $this->post(route('workers.check', $worker));
        $this->assertSame('failed', $worker->fresh()->update_state);
        $this->assertStringNotContainsString('secret-worker-token', $worker->fresh()->update_error);
        $this->get(route('workers.show', $worker))->assertSee('Worker update failed')->assertDontSee('PRIVATE KEY')->assertDontSee('secret-worker-token');
    }

    public function test_github_pagination_is_bounded_and_network_failure_is_cached(): void
    {
        Http::fake(['api.github.com/*' => Http::response(array_fill(0, 100, ['name' => 'v1.2.3']))]);
        $discovery = app(WorkerReleases::class)->tags();
        $this->assertSame(['v1.2.3'], $discovery['tags']);
        $this->assertStringContainsString('limited to 300 tags', $discovery['error']);
        Http::assertSentCount(3);
        Cache::flush();
        Http::swap(new Factory);
        $attempts = 0;
        Http::fake(function () use (&$attempts) {
            $attempts++;
            throw new ConnectionException('private TLS diagnostic');
        });
        $unavailable = app(WorkerReleases::class)->tags();
        $this->assertStringContainsString('securely', $unavailable['error']);
        $this->assertStringNotContainsString('private TLS diagnostic', $unavailable['error']);
        $this->assertSame($unavailable, app(WorkerReleases::class)->tags());
        $this->assertSame(1, $attempts);
    }

    public function test_nullable_update_targets_cannot_confirm_success_and_malformed_status_blocks_updates(): void
    {
        $worker = $this->worker();
        $status = ['state' => 'succeeded', 'version' => null, 'error' => null];
        Http::fake(function ($request) use (&$status) {
            return str_ends_with($request->url(), '/updates') ? Http::response($status)
                : Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'version' => 'v1.0.0', 'updates_supported' => true]);
        });
        $this->post(route('workers.check', $worker));
        $this->assertSame('uncertain', $worker->fresh()->update_state);
        $status = ['state' => 'fake-success', 'version' => 'v1.1.0', 'error' => null];
        $this->post(route('workers.check', $worker));
        $this->assertSame('uncertain', $worker->fresh()->update_state);
        Http::assertNotSent(fn ($request) => $request->method() === 'POST');
    }

    public function test_explicit_worker_rejections_are_retryable_after_confirmed_idle_status(): void
    {
        $worker = $this->worker();
        $responseCode = 400;
        $requests = 0;
        Http::fake(function ($request) use (&$responseCode, &$requests) {
            if (str_contains($request->url(), 'api.github.com')) {
                return Http::response([['name' => 'v1.1.0']]);
            }
            if ($request->method() === 'POST') {
                $requests++;

                return $responseCode === 202 ? Http::response(['state' => 'accepted', 'version' => 'v1.1.0'], 202)
                    : Http::response(['error' => 'private worker diagnostic'], $responseCode);
            }
            if (str_ends_with($request->url(), '/updates')) {
                return Http::response(['state' => 'idle', 'version' => null, 'error' => null]);
            }

            return Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'version' => 'v1.0.0', 'updates_supported' => true]);
        });
        foreach ([400, 409] as $responseCode) {
            $this->post(route('workers.updates.store', $worker), ['version' => 'v1.1.0', 'confirmation' => 'East'])
                ->assertSessionHasErrors('worker');
            $this->assertSame('rejected', $worker->fresh()->update_state);
            $this->assertStringContainsString('HTTP '.$responseCode, $worker->fresh()->update_error);
            $this->assertStringNotContainsString('private worker diagnostic', $worker->fresh()->update_error);
            $this->post(route('workers.check', $worker));
            $this->assertSame('idle', $worker->fresh()->update_state);
        }
        $responseCode = 202;
        $this->travel(61)->seconds();
        $this->post(route('workers.updates.store', $worker), ['version' => 'v1.1.0', 'confirmation' => 'East'])->assertSessionHas('status');
        $this->assertSame('accepted', $worker->fresh()->update_state);
        $this->assertSame(3, $requests);
    }

    public function test_transport_timeout_stays_fenced_even_when_following_status_is_idle(): void
    {
        $worker = $this->worker();
        $requests = 0;
        Http::fake(function ($request) use (&$requests) {
            if (str_contains($request->url(), 'api.github.com')) {
                return Http::response([['name' => 'v1.1.0']]);
            }
            if ($request->method() === 'POST') {
                $requests++;
                throw new ConnectionException('private request details');
            }
            if (str_ends_with($request->url(), '/updates')) {
                return Http::response(['state' => 'idle', 'version' => null, 'error' => null]);
            }

            return Http::response(['service' => 'aeris-worker', 'api_version' => '1', 'version' => 'v1.0.0', 'updates_supported' => true]);
        });
        $this->post(route('workers.updates.store', $worker), ['version' => 'v1.1.0', 'confirmation' => 'East'])->assertSessionHas('status');
        $this->assertSame('uncertain', $worker->fresh()->update_state);
        $this->post(route('workers.check', $worker));
        $this->assertSame('uncertain', $worker->fresh()->update_state);
        $this->post(route('workers.updates.store', $worker), ['version' => 'v1.1.0', 'confirmation' => 'East'])->assertSessionHasErrors('worker');
        $this->assertSame(1, $requests);
    }
}
