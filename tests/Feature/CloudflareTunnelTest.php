<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use MM\Aeris\Models\WorkerConnection;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class CloudflareTunnelTest extends TestCase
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
            'aeris.cloudflare_provisioning_enabled' => true,
            'services.cloudflare.account_id' => str_repeat('b', 32),
            'services.cloudflare.write_token' => 'test-write-token',
        ]);
        Http::preventStrayRequests();
    }

    public function test_worker_tunnel_can_be_created_and_deleted_without_exposing_a_token(): void
    {
        $worker = $this->worker();
        $id = '11111111-1111-4111-8111-111111111111';
        Http::fake(['api.cloudflare.com/*' => fn ($request) => $request->method() === 'POST'
            ? Http::response(['success' => true, 'result' => [
                'id' => $id, 'name' => $request['name'], 'account_tag' => str_repeat('b', 32), 'token' => 'secret-tunnel-token',
            ]])
            : Http::response(['success' => true, 'result' => ['id' => $id]])]);
        $path = "/management/workers/{$worker->id}/cloudflare-tunnel";
        $this->post($path)->assertRedirect()->assertSessionHas('status');
        $record = $worker->cloudflareTunnel()->firstOrFail();
        $this->assertSame('recorded', $record->state);
        $this->assertSame($id, $record->remote_id);
        $this->assertStringNotContainsString('secret-tunnel-token', json_encode(DB::connection()->table('cloudflare_tunnels')->first()));
        $this->get("/management/workers/{$worker->id}")->assertSee($record->name)->assertSee('No connector, DNS or routing')
            ->assertDontSee('secret-tunnel-token')->assertDontSee('test-write-token');
        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && $request->url() === 'https://api.cloudflare.com/client/v4/accounts/'.str_repeat('b', 32).'/cfd_tunnel'
            && $request['name'] === $record->name && $request['config_src'] === 'cloudflare'
            && $request->hasHeader('Authorization', 'Bearer test-write-token'));
        $this->delete($path, ['confirmation' => 'wrong'])->assertSessionHasErrors('confirmation');
        $this->delete($path, ['confirmation' => $record->name])->assertRedirect()->assertSessionHas('status');
        $this->assertSame(0, DB::connection()->table('cloudflare_tunnels')->count());
        Http::assertSent(fn ($request) => $request->method() === 'DELETE'
            && $request->url() === 'https://api.cloudflare.com/client/v4/accounts/'.str_repeat('b', 32).'/cfd_tunnel/'.$id);
    }

    public function test_saved_tunnel_status_uses_its_original_account_and_read_token(): void
    {
        $worker = $this->worker();
        $id = '11111111-1111-4111-8111-111111111111';
        $record = $worker->cloudflareTunnel()->create([
            'account_id' => str_repeat('b', 32), 'request_key' => '22222222-2222-4222-8222-222222222222',
            'name' => 'aeris-test-tunnel', 'state' => 'recorded',
        ]);
        $record->forceFill(['remote_id' => $id])->save();
        config(['aeris.cloudflare_provisioning_enabled' => false, 'services.cloudflare.account_id' => str_repeat('a', 32), 'services.cloudflare.token' => 'read-token']);
        Http::fake(['api.cloudflare.com/*' => Http::response(['success' => true, 'result' => [
            'id' => $id, 'name' => 'aeris-test-tunnel', 'status' => 'healthy', 'token' => 'do-not-display',
        ]])]);
        $path = "/management/workers/{$worker->id}/cloudflare-tunnel/check";
        $this->get("/management/workers/{$worker->id}")->assertSee('Check Cloudflare status')->assertDontSee('read-token');
        $this->post($path)->assertRedirect()->assertSessionHas('status', 'Cloudflare check for aeris-test-tunnel: tunnel healthy. This does not verify DNS or site routing.');
        Http::assertSent(fn ($request) => $request->method() === 'GET'
            && $request->url() === 'https://api.cloudflare.com/client/v4/accounts/'.str_repeat('b', 32).'/cfd_tunnel/'.$id
            && $request->hasHeader('Authorization', 'Bearer read-token'));
        session()->forget('auth.password_confirmed_at');
        $this->post($path)->assertRedirect('/management/confirm-password');
        Http::assertSentCount(1);
    }

    public function test_tunnel_check_rejects_mismatched_provider_identity(): void
    {
        $worker = $this->worker();
        $id = '11111111-1111-4111-8111-111111111111';
        $record = $worker->cloudflareTunnel()->create([
            'account_id' => str_repeat('b', 32), 'request_key' => '22222222-2222-4222-8222-222222222222',
            'name' => 'aeris-test-tunnel', 'state' => 'recorded',
        ]);
        $record->forceFill(['remote_id' => $id])->save();
        config(['services.cloudflare.token' => 'read-token']);
        Http::fake(['api.cloudflare.com/*' => Http::response(['success' => true, 'result' => [
            'id' => $id, 'name' => 'different-tunnel', 'status' => 'healthy',
        ]])]);
        $this->post("/management/workers/{$worker->id}/cloudflare-tunnel/check")->assertSessionHasErrors('worker');
    }

    public function test_uncertain_tunnel_creation_blocks_retry_worker_removal_and_repointing(): void
    {
        $worker = $this->worker();
        Http::fake(fn () => throw new ConnectionException('timeout'));
        $path = "/management/workers/{$worker->id}/cloudflare-tunnel";
        $this->post($path)->assertSessionHasErrors('worker');
        $record = $worker->cloudflareTunnel()->firstOrFail();
        $this->assertSame('creating', $record->state);
        $this->assertNull($record->remote_id);
        Http::fake();
        $this->post($path)->assertSessionHasErrors('worker');
        $this->delete("/management/workers/{$worker->id}")->assertSessionHasErrors('worker');
        $this->put("/management/workers/{$worker->id}", [
            'name' => 'Worker', 'url' => 'https://other.example', 'password' => str_repeat('c', 32),
        ])->assertSessionHasErrors('url');
        $this->post("$path/release", ['confirmation' => $record->name])->assertSessionHasErrors('inspected');
        $this->post("$path/release", ['confirmation' => $record->name, 'inspected' => 1])->assertRedirect();
        $this->assertSame(0, DB::connection()->table('cloudflare_tunnels')->count());
        $this->assertNotNull($worker->fresh());
        Http::assertNothingSent();
    }

    public function test_tunnel_requests_require_opt_in_and_password_confirmation(): void
    {
        $worker = $this->worker();
        $path = "/management/workers/{$worker->id}/cloudflare-tunnel";
        Http::fake();
        config(['aeris.cloudflare_provisioning_enabled' => false]);
        $this->post($path)->assertNotFound();
        config(['aeris.cloudflare_provisioning_enabled' => true]);
        session()->forget('auth.password_confirmed_at');
        $this->post($path)->assertRedirect('/management/confirm-password');
        $this->assertSame(0, DB::connection()->table('cloudflare_tunnels')->count());
        Http::assertNothingSent();
    }

    public function test_tunnel_deletion_timeout_preserves_the_resource_and_blocks_retry(): void
    {
        $worker = $this->worker();
        $record = $worker->cloudflareTunnel()->create([
            'account_id' => str_repeat('b', 32), 'request_key' => '22222222-2222-4222-8222-222222222222',
            'name' => 'aeris-test-tunnel', 'state' => 'recorded',
        ]);
        $record->forceFill(['remote_id' => '11111111-1111-4111-8111-111111111111'])->save();
        Http::fake(fn () => throw new ConnectionException('timeout'));
        $path = "/management/workers/{$worker->id}/cloudflare-tunnel";
        $this->delete($path, ['confirmation' => 'aeris-test-tunnel'])->assertSessionHasErrors('worker');
        $this->assertSame('deleting', $record->fresh()->state);
        Http::fake();
        $this->delete($path, ['confirmation' => 'aeris-test-tunnel'])->assertSessionHasErrors('worker');
        Http::assertNothingSent();
    }

    public function test_stale_create_response_cannot_confirm_a_replacement_tunnel_reservation(): void
    {
        $worker = $this->worker();
        Http::fake(function ($request) use ($worker) {
            $worker->cloudflareTunnel()->delete();
            $worker->cloudflareTunnel()->create([
                'account_id' => str_repeat('b', 32), 'request_key' => '22222222-2222-4222-8222-222222222222',
                'name' => 'aeris-replacement', 'state' => 'creating',
            ]);

            return Http::response(['success' => true, 'result' => [
                'id' => '11111111-1111-4111-8111-111111111111', 'name' => $request['name'],
            ]]);
        });
        $this->post("/management/workers/{$worker->id}/cloudflare-tunnel")->assertSessionHasErrors('worker');
        $replacement = $worker->cloudflareTunnel()->firstOrFail();
        $this->assertSame('aeris-replacement', $replacement->name);
        $this->assertSame('creating', $replacement->state);
        $this->assertNull($replacement->remote_id);
    }

    private function worker(): WorkerConnection
    {
        return WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('a', 32)]);
    }
}
