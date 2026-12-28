<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Services\AerisWorker;
use RuntimeException;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class WorkerIdentityTest extends TestCase
{
    use RefreshDatabase;
    use UsesPortalAuthentication;

    /**
     * Authenticate a password-confirmed operator against the isolated database.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->signInManager();
        config(['services.aeris_worker.local_portal_enabled' => true]);
        $this->withSession(['auth.password_confirmed_at' => time()]);
        Http::preventStrayRequests();
    }

    /**
     * Create an existing worker without generating an unnecessary test CA.
     *
     * @return WorkerConnection
     */
    private function worker(): WorkerConnection
    {
        return WorkerConnection::create([
            'name' => 'Renewable', 'url' => 'https://worker.example.test:8081',
            'token' => str_repeat('private-token-', 4),
            'tls_identity' => ['ca_cert' => 'old-ca', 'client_cert' => 'old-client', 'client_key' => 'old-private-key'],
            'tls_expires_at' => now()->subDay(),
        ]);
    }

    /**
     * Prepare an actual newly issued identity through the protected route.
     *
     * @param  WorkerConnection  $worker  Existing worker.
     * @return array<string, mixed>
     */
    private function prepare(WorkerConnection $worker): array
    {
        $this->post("/workers/{$worker->id}/identity", ['confirmation' => $worker->name])->assertRedirect();

        return $worker->refresh()->pending_tls_renewal;
    }

    /**
     * Exercise encrypted storage and the single-use host-only download.
     *
     * @return void
     */
    public function test_private_download_retains_active_identity_and_never_contains_the_portal_key(): void
    {
        $worker = $this->worker();
        $old = $worker->tls_identity;
        $pending = $this->prepare($worker);
        $this->assertSame($old, $worker->tls_identity);
        $stored = DB::table('worker_connections')->where('id', $worker->id)->value('pending_tls_renewal');
        $this->assertStringNotContainsString('PRIVATE KEY', $stored);
        $this->assertArrayNotHasKey('pending_tls_renewal', $worker->toArray());
        $this->assertTrue($worker->tls_expires_at->isPast());
        $this->get("/workers/{$worker->id}")->assertOk()->assertSee($pending['sha256'])
            ->assertDontSee('BEGIN PRIVATE KEY')->assertDontSee($worker->token);
        $this->get("/workers/{$worker->id}/identity/download")->assertMethodNotAllowed();
        $this->post("/workers/{$worker->id}/identity/download", ['renewal_id' => (string) Str::uuid()])->assertConflict();
        $download = $this->post("/workers/{$worker->id}/identity/download", ['renewal_id' => $pending['id']])->assertOk()
            ->assertHeader('Content-Type', 'application/json');
        $this->assertStringContainsString('no-store', $download->headers->get('Cache-Control'));
        $bytes = $download->streamedContent();
        $this->assertSame($pending['sha256'], hash('sha256', $bytes));
        $bundle = json_decode($bytes, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(hash('sha256', 'old-ca'), $bundle['previous_ca_sha256']);
        $this->assertArrayHasKey('server_key', $bundle);
        $this->assertArrayNotHasKey('client_key', $bundle);
        $this->assertStringNotContainsString($pending['identity']['client_key'], $bytes);
        $this->assertStringNotContainsString($worker->token, $bytes);
        $this->post("/workers/{$worker->id}/identity/download", ['renewal_id' => $pending['id']])->assertGone();
        $this->assertNull($worker->refresh()->pending_tls_renewal['bundle']);
    }

    /**
     * Reject stale or unauthenticated activation and promote only verified TLS.
     *
     * @return void
     */
    public function test_activation_verifies_the_new_transport_and_preserves_both_identities_on_failure(): void
    {
        $worker = $this->worker();
        $pending = $this->prepare($worker);
        $url = "/workers/{$worker->id}/identity/activate";
        $this->post($url, ['renewal_id' => $pending['id']])->assertConflict();
        $this->post("/workers/{$worker->id}/identity/download", ['renewal_id' => $pending['id']])->assertOk();
        $this->post($url, ['renewal_id' => (string) Str::uuid()])->assertConflict();
        $attempts = 0;
        Http::fake(function ($request, $options) use ($pending, &$attempts) {
            $this->assertSame($pending['identity']['ca_cert'], file_get_contents($options['verify']));
            $this->assertSame($pending['identity']['client_cert'], file_get_contents($options['cert']));
            $this->assertSame($pending['identity']['client_key'], file_get_contents($options['ssl_key']));

            return Http::response(['service' => ++$attempts === 1 ? 'wrong-service' : 'aeris-worker', 'api_version' => '1']);
        });
        $this->post($url, ['renewal_id' => $pending['id']])->assertSessionHasErrors('identity');
        $this->assertSame('old-ca', $worker->refresh()->tls_identity['ca_cert']);
        $this->assertSame($pending['id'], $worker->pending_tls_renewal['id']);
        $this->post($url, ['renewal_id' => $pending['id']])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($pending['identity'], $worker->refresh()->tls_identity);
        $this->assertNull($worker->pending_tls_renewal);
        $this->assertTrue($worker->tls_expires_at->isFuture());
    }

    /**
     * Require old-identity verification before releasing a downloaded renewal.
     *
     * @return void
     */
    public function test_cancellation_after_download_cannot_abandon_an_applied_identity(): void
    {
        $worker = $this->worker();
        $pending = $this->prepare($worker);
        $this->post("/workers/{$worker->id}/identity/download", ['renewal_id' => $pending['id']])->assertOk();
        $attempts = 0;
        Http::fake(function ($request, $options) use (&$attempts) {
            $this->assertSame('old-ca', file_get_contents($options['verify']));

            return ++$attempts === 1 ? Http::response([], 503)
                : Http::response(['service' => 'aeris-worker', 'api_version' => '1']);
        });
        $url = "/workers/{$worker->id}/identity";
        $this->delete($url, ['renewal_id' => $pending['id']])->assertSessionHasErrors('identity');
        $this->assertNotNull($worker->refresh()->pending_tls_renewal);
        $this->delete($url, ['renewal_id' => $pending['id']])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull($worker->refresh()->pending_tls_renewal);
        $this->assertSame('old-ca', $worker->tls_identity['ca_cert']);
    }

    /**
     * Recover a consumed download without losing the cancellation safety fence.
     *
     * @return void
     */
    public function test_reissuing_lost_download_retains_the_same_identity_and_verification_requirement(): void
    {
        $worker = $this->worker();
        $pending = $this->prepare($worker);
        $this->post("/workers/{$worker->id}/identity/download", ['renewal_id' => $pending['id']])->assertOk();
        $downloadedAt = $worker->refresh()->pending_tls_renewal['downloaded_at'];
        $this->travel(2)->days();
        $this->withSession(['auth.password_confirmed_at' => now()->timestamp]);
        $this->post("/workers/{$worker->id}/identity/reissue", ['renewal_id' => $pending['id']])->assertRedirect();
        $replacement = $worker->refresh()->pending_tls_renewal;
        $this->assertSame($pending['identity'], $replacement['identity']);
        $this->assertSame($downloadedAt, $replacement['downloaded_at']);
        $this->assertNotSame($pending['sha256'], $replacement['sha256']);
        $this->post("/workers/{$worker->id}/identity/download", ['renewal_id' => $pending['id']])->assertOk();
        Http::fake(['*' => Http::response([], 503)]);
        $this->delete("/workers/{$worker->id}/identity", ['renewal_id' => $pending['id']])->assertSessionHasErrors('identity');
        $this->assertNotNull($worker->refresh()->pending_tls_renewal);
    }

    /**
     * Fence stale clients, connection edits and removals during maintenance.
     *
     * @return void
     */
    public function test_pending_renewal_fences_existing_clients_and_allows_undownloaded_cancellation(): void
    {
        $worker = $this->worker();
        $client = AerisWorker::forConnection($worker);
        $pending = $this->prepare($worker);
        try {
            $client->operateSite('example', 'stop');
            $this->fail('A stale client dispatched a mutation during maintenance.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('maintenance', $exception->getMessage());
        }
        Http::assertNothingSent();
        try {
            $worker->update(['token' => str_repeat('changed', 8)]);
            $this->fail('A pending identity allowed its underlying token to change.');
        } catch (\LogicException $exception) {
            $this->assertStringContainsString('maintenance', $exception->getMessage());
        }
        $worker->refresh();
        $this->put("/workers/{$worker->id}", ['name' => $worker->name, 'url' => $worker->url, 'password' => str_repeat('n', 32)])->assertConflict();
        $this->delete("/workers/{$worker->id}")->assertSessionHasErrors();
        $this->delete("/workers/{$worker->id}/identity", ['renewal_id' => $pending['id']])->assertRedirect();
        $this->assertNull($worker->refresh()->pending_tls_renewal);
        Http::assertNothingSent();
    }

    /**
     * Do not begin certificate maintenance over pending worker operations.
     *
     * @return void
     */
    public function test_pending_operations_prevent_identity_renewal(): void
    {
        $worker = $this->worker();
        $worker->update(['update_state' => 'accepted']);
        $this->post("/workers/{$worker->id}/identity", ['confirmation' => $worker->name])->assertConflict();
        $this->assertNull($worker->refresh()->pending_tls_renewal);
        $worker->update(['update_state' => 'idle']);
        $site = Site::create(['application' => 'meros', 'slug' => 'busy', 'title' => 'Busy']);
        $site->environments()->create([
            'name' => 'development', 'worker_site_slug' => 'busy', 'worker_connection_id' => $worker->id,
            'port' => 18880, 'url' => 'http://localhost:18880',
            'status' => 'ready', 'worker_claim_confirmed' => true, 'worker_action_pending' => 'backup',
        ]);
        $this->post("/workers/{$worker->id}/identity", ['confirmation' => $worker->name])->assertConflict();
        $this->assertNull($worker->refresh()->pending_tls_renewal);
    }

    /**
     * Restrict worker identity maintenance to super administrators.
     *
     * @return void
     */
    public function test_non_super_admin_users_cannot_prepare_identity_renewals(): void
    {
        $worker = $this->worker();
        $user = auth('web')->user();
        $user->update(['role' => 'view_only']);
        $this->post("/workers/{$worker->id}/identity", ['confirmation' => $worker->name])->assertForbidden();
    }

    /**
     * Leave independently managed public-PKI workers outside bundle renewal.
     *
     * @return void
     */
    public function test_unmanaged_tls_connections_cannot_prepare_an_unrelated_identity(): void
    {
        $worker = $this->worker();
        $worker->update(['tls_identity' => null]);
        $this->postJson("/workers/{$worker->id}/identity", ['confirmation' => $worker->name])->assertUnprocessable();
        $this->assertNull($worker->refresh()->pending_tls_renewal);
    }
}
