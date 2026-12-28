<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use MM\Aeris\Alerts\Models\AlertDelivery;
use MM\Aeris\Alerts\Models\AlertSubscription;
use MM\Aeris\Alerts\Services\AlertDeliveries;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Sites\Jobs\CheckEnvironmentStatus;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Sites\Services\EnvironmentUptime;
use MM\Aeris\Users\Models\User;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Services\AerisWorker;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class EnvironmentUptimeTest extends TestCase
{
    use RefreshDatabase;
    use UsesPortalAuthentication;

    /**
     * Configure authenticated, deterministic status polling without network access.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->signInManager();
        $this->freezeTime();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        config(['services.aeris_worker.local_portal_enabled' => true]);
        Http::preventStrayRequests();
    }

    /**
     * Create a confirmed environment on its own worker.
     *
     * @param  Site|null  $site  Optional existing logical site.
     * @param  string  $name  Environment name.
     * @return SiteEnvironment
     */
    private function environment(?Site $site = null, string $name = 'development'): SiteEnvironment
    {
        $organization = Organization::firstOrCreate(['slug' => 'example-org'], ['name' => 'Example organization']);
        $site ??= $organization->sites()->create(['application' => 'meros', 'title' => 'Example', 'slug' => 'example']);
        $worker = WorkerConnection::create(['name' => $name, 'url' => 'https://'.$name.'.example.test', 'token' => str_repeat('t', 40)]);
        $organization->workerAssignments()->create(['worker_connection_id' => $worker->id]);

        return $site->environments()->create(['name' => $name, 'worker_site_slug' => 'example-'.$name,
            'worker_connection_id' => $worker->id, 'worker_claim_confirmed' => true, 'status' => 'ready',
            'url' => 'http://localhost:18082', 'port' => 18082]);
    }

    /**
     * Supply a valid worker response with retained down and recovery transitions.
     *
     * @param  SiteEnvironment  $environment  Current monitoring preference.
     * @return array<string, mixed>
     */
    private function workerUptime(SiteEnvironment $environment): array
    {
        return ['enabled' => true, 'token' => $environment->uptime_token, 'state' => 'up', 'consecutive_failures' => 0,
            'checked_at' => now()->toIso8601String(), 'sequence' => 2, 'transitions' => [
                ['sequence' => 1, 'state' => 'down', 'at' => now()->subMinutes(2)->toIso8601String()],
                ['sequence' => 2, 'state' => 'up', 'at' => now()->subMinute()->toIso8601String()],
            ]];
    }

    /**
     * Execute one leased status check against the fake worker.
     *
     * @param  SiteEnvironment  $environment  Environment being polled.
     * @return void
     */
    private function check(SiteEnvironment $environment): void
    {
        $lease = (string) Str::uuid();
        SiteEnvironment::whereKey($environment->id)->update(['status_check_lease' => $lease,
            'status_check_expires_at' => now()->addMinutes(5), 'status_check_started_at' => null]);
        (new CheckEnvironmentStatus($environment->id, $lease))->handle();
    }

    /**
     * Preserve opt-in defaults, organisation scope and immutable preference tokens.
     *
     * @return void
     */
    public function test_monitoring_preferences_are_explicit_scoped_and_preserve_preference_tokens(): void
    {
        $environment = $this->environment();
        $this->assertFalse($environment->fresh()->uptime_enabled);
        $this->put("/organizations/{$environment->site->organization_id}/sites/{$environment->site_id}/environments/{$environment->id}/uptime", ['enabled' => 1])
            ->assertRedirect()->assertSessionHasNoErrors();
        $environment->refresh();
        $token = $environment->uptime_token;
        $this->assertTrue(Str::isUuid($token));
        $this->assertTrue($environment->uptime_enabled);
        $this->put("/organizations/{$environment->site->organization_id}/sites/{$environment->site_id}/environments/{$environment->id}/uptime", ['enabled' => 1]);
        $this->assertSame($token, $environment->fresh()->uptime_token);
        $this->get("/organizations/{$environment->site->organization_id}/sites/{$environment->site_id}")->assertOk()->assertSee('Down detection')->assertSee('Awaiting worker configuration');
        $organization = Organization::create(['name' => 'Team', 'slug' => 'team']);
        $this->put("/organizations/{$organization->id}/sites/{$environment->site_id}/environments/{$environment->id}/uptime", ['enabled' => 1])->assertNotFound();
        $viewer = User::create(['name' => 'Viewer', 'email' => 'viewer@example.test', 'password' => 'viewer-password', 'role' => 'view_only']);
        $this->actingAs($viewer)->put("/organizations/{$environment->site->organization_id}/sites/{$environment->site_id}/environments/{$environment->id}/uptime", ['enabled' => 0])->assertForbidden();
    }

    /**
     * Consume outages between polls on distributed placements without duplicate emails.
     *
     * @return void
     */
    public function test_worker_history_is_consumed_once_on_a_different_worker_from_the_root(): void
    {
        $root = $this->environment();
        $environment = $this->environment($root->site, 'production');
        $environment->forceFill(['uptime_enabled' => true, 'uptime_token' => (string) Str::uuid()])->save();
        AlertSubscription::create(['user_id' => auth('web')->id(), 'scope' => 'portal', 'events' => ['environment.down', 'environment.recovered']]);
        $status = $this->workerUptime($environment);
        Http::fake(['production.example.test/v1/sites/*' => Http::response([
            'application' => 'meros', 'slug' => $environment->worker_site_slug, 'title' => 'Example', 'url' => $environment->url,
            'port' => $environment->port, 'status' => 'ready', 'uptime' => $status,
        ])]);
        $this->check($environment);
        $this->check($environment);
        $environment->refresh();
        $this->assertNull($environment->status_check_error);
        $this->assertSame(2, $environment->uptime_sequence);
        $this->assertSame(['environment.down', 'environment.recovered'], AlertDelivery::orderBy('created_at')->pluck('type')->all());
        $this->assertSame('up', EnvironmentUptime::displayState($environment));
        $this->travel(6)->minutes();
        $this->assertSame('unknown', EnvironmentUptime::displayState($environment->fresh()));
    }

    /**
     * Reconcile configuration idempotently and report unsupported workers explicitly.
     *
     * @return void
     */
    public function test_configuration_is_applied_by_the_monitor_and_old_workers_do_not_report_false_outages(): void
    {
        $environment = $this->environment();
        $environment->forceFill(['uptime_enabled' => true, 'uptime_token' => (string) Str::uuid()])->save();
        $response = ['application' => 'meros', 'slug' => $environment->worker_site_slug, 'title' => 'Example', 'url' => $environment->url, 'port' => $environment->port, 'status' => 'ready'];
        $disabled = ['enabled' => false, 'state' => 'disabled', 'sequence' => 0, 'transitions' => [], 'checked_at' => null, 'consecutive_failures' => 0];
        $waiting = $disabled + ['token' => $environment->uptime_token];
        $waiting['enabled'] = true;
        $waiting['state'] = 'waiting';
        Http::fakeSequence()->push($response)->push($response + ['uptime' => $disabled])->push($waiting);
        $this->check($environment);
        $this->assertNotNull($environment->fresh()->uptime_error);
        $this->assertSame('ready', $environment->fresh()->status);
        $this->assertSame(0, AlertDelivery::count());
        $this->check($environment);
        $this->assertNull($environment->fresh()->uptime_error);
        $this->assertSame('waiting', EnvironmentUptime::displayState($environment->fresh()));
        Http::assertSent(fn ($request) => $request->method() === 'PUT' && $request['token'] === $environment->uptime_token
            && $request['expected_url'] === $environment->url && $request['enabled'] === true);
        $this->travel(6)->minutes();
        $this->assertSame('unknown', EnvironmentUptime::displayState($environment->fresh()));
    }

    /**
     * Cancel queued availability emails after down detection is disabled.
     *
     * @return void
     */
    public function test_disabling_monitoring_cancels_queued_alerts(): void
    {
        $environment = $this->environment();
        $environment->forceFill(['uptime_enabled' => true, 'uptime_token' => (string) Str::uuid()])->save();
        AlertSubscription::create(['user_id' => auth('web')->id(), 'scope' => 'portal', 'events' => ['environment.down', 'environment.recovered']]);
        DB::transaction(fn () => app(EnvironmentUptime::class)->apply($environment, ['status' => $this->workerUptime($environment), 'error' => null]));
        $delivery = AlertDelivery::firstOrFail();
        $lease = (string) Str::uuid();
        $delivery->update(['lease' => $lease, 'leased_until' => now()->addMinutes(5)]);
        $this->put("/organizations/{$environment->site->organization_id}/sites/{$environment->site_id}/environments/{$environment->id}/uptime", ['enabled' => 0])->assertSessionHasNoErrors();
        app(AlertDeliveries::class)->send($delivery->id, $lease);
        $this->assertSame('cancelled', $delivery->fresh()->state);
        $this->assertSame('disabled', EnvironmentUptime::displayState($environment->fresh()));
    }

    /**
     * Reject a pending worker observation when the desired setting changes during its request.
     *
     * @return void
     */
    public function test_status_poll_discards_an_in_flight_sample_after_monitoring_is_disabled(): void
    {
        $environment = $this->environment();
        $environment->forceFill(['uptime_enabled' => true, 'uptime_token' => (string) Str::uuid()])->save();
        AlertSubscription::create(['user_id' => auth('web')->id(), 'scope' => 'portal', 'events' => ['environment.down', 'environment.recovered']]);
        $status = $this->workerUptime($environment);
        Http::fake(function () use ($environment, $status) {
            $environment->forceFill(['uptime_enabled' => false, 'uptime_token' => (string) Str::uuid(),
                'status_revision' => $environment->status_revision + 1])->save();

            return Http::response(['application' => 'meros', 'slug' => $environment->worker_site_slug, 'title' => 'Example',
                'url' => $environment->url, 'port' => $environment->port, 'status' => 'ready', 'uptime' => $status]);
        });
        $this->check($environment);
        $this->assertSame(0, AlertDelivery::count());
        $this->assertSame(0, $environment->fresh()->uptime_sequence);
        $this->assertSame('disabled', EnvironmentUptime::displayState($environment->fresh()));
    }

    /**
     * Accept a new worker's independent history and cancel messages about its old placement.
     *
     * @return void
     */
    public function test_monitoring_restarts_history_after_moving_an_environment_to_another_worker(): void
    {
        $environment = $this->environment();
        $environment->forceFill(['uptime_enabled' => true, 'uptime_token' => (string) Str::uuid()])->save();
        AlertSubscription::create(['user_id' => auth('web')->id(), 'scope' => 'portal', 'events' => ['environment.down', 'environment.recovered']]);
        DB::transaction(fn () => app(EnvironmentUptime::class)->apply($environment, ['status' => $this->workerUptime($environment), 'error' => null]));
        $oldDelivery = AlertDelivery::firstOrFail();
        $worker = WorkerConnection::create(['name' => 'Destination', 'url' => 'https://destination.example.test', 'token' => str_repeat('t', 40)]);
        $environment->update(['worker_connection_id' => $worker->id]);
        $this->assertSame('pending', EnvironmentUptime::displayState($environment->fresh()));
        $response = ['application' => 'meros', 'slug' => $environment->worker_site_slug, 'title' => 'Example',
            'url' => $environment->url, 'port' => $environment->port, 'status' => 'ready'];
        $disabled = ['enabled' => false, 'state' => 'disabled', 'sequence' => 0, 'transitions' => [], 'checked_at' => null, 'consecutive_failures' => 0];
        $waiting = array_replace($disabled, ['enabled' => true, 'state' => 'waiting', 'token' => $environment->uptime_token]);
        Http::fakeSequence()->push($response + ['uptime' => $disabled])->push($waiting)
            ->push($response + ['uptime' => $this->workerUptime($environment)]);
        $this->check($environment);
        $this->assertSame(0, $environment->fresh()->uptime_sequence);
        $this->assertNull($environment->fresh()->uptime_error);
        $this->check($environment);
        $this->assertSame(4, AlertDelivery::count());
        $this->assertSame('up', EnvironmentUptime::displayState($environment->fresh()));
        $lease = (string) Str::uuid();
        $oldDelivery->update(['lease' => $lease, 'leased_until' => now()->addMinutes(5)]);
        app(AlertDeliveries::class)->send($oldDelivery->id, $lease);
        $this->assertSame('cancelled', $oldDelivery->fresh()->state);
    }

    /**
     * Reject malformed or future worker history instead of trusting arbitrary event payloads.
     *
     * @param  string  $field  Nested response field to replace.
     * @param  mixed  $value  Invalid field value.
     * @param  string  $error  Expected transport error.
     * @return void
     */
    #[DataProvider('invalidUptimeData')]
    public function test_worker_transport_rejects_malformed_uptime_history(string $field, mixed $value, string $error): void
    {
        $environment = $this->environment();
        $environment->forceFill(['uptime_enabled' => true, 'uptime_token' => (string) Str::uuid()])->save();
        $status = $this->workerUptime($environment);
        data_set($status, $field, $value);
        Http::fake(['*' => Http::response([
            'application' => 'meros', 'slug' => $environment->worker_site_slug, 'title' => 'Example', 'url' => $environment->url,
            'port' => $environment->port, 'status' => 'ready', 'uptime' => $status,
        ])]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($error);
        AerisWorker::forConnection($environment->workerConnection)->getSite($environment->worker_site_slug);
    }

    /**
     * Cover broken transition ordering, invalid identities and untrustworthy timestamps.
     *
     * @return array<string, array{string, mixed, string}>
     */
    public static function invalidUptimeData(): array
    {
        return [
            'sequence gap' => ['transitions.1.sequence', 77, 'invalid down-detection history'],
            'invalid token type' => ['token', [], 'invalid down-detection data'],
            'future check' => ['checked_at', '2999-01-01T00:00:00Z', 'clock is ahead'],
            'invalid date' => ['transitions.0.at', '2026-02-31T00:00:00Z', 'invalid down-detection timestamp'],
        ];
    }
}
