<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use MM\Aeris\Models\Organization;
use MM\Aeris\Models\OrganizationDomain;
use MM\Aeris\Models\User;
use MM\Aeris\Services\DomainDns;
use Mockery;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class CloudflareHostnameTest extends TestCase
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
            'aeris.organizations_enabled' => true,
            'aeris.users_enabled' => true,
            'aeris.cloudflare_provisioning_enabled' => true,
            'services.cloudflare.zone_id' => str_repeat('a', 32),
            'services.cloudflare.write_token' => 'test-write-token',
        ]);
        Http::preventStrayRequests();
    }

    public function test_management_can_create_and_delete_a_verified_hostname(): void
    {
        [$organization, $domain] = $this->verifiedDomain();
        $this->dnsReturns($domain);
        $remoteId = '11111111-1111-4111-8111-111111111111';
        Http::fake([
            'api.cloudflare.com/*' => fn ($request) => $request->method() === 'POST'
                ? Http::response(['success' => true, 'result' => ['id' => $remoteId, 'hostname' => 'example.com']])
                : Http::response(['id' => $remoteId]),
        ]);
        $path = "/management/organizations/{$organization->id}/domains/{$domain->id}/cloudflare";
        $this->post($path)->assertRedirect()->assertSessionHas('status');
        $record = $domain->cloudflareHostname()->firstOrFail();
        $this->assertSame('recorded', $record->state);
        $this->assertSame($remoteId, $record->remote_id);
        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && $request->url() === 'https://api.cloudflare.com/client/v4/zones/'.str_repeat('a', 32).'/custom_hostnames'
            && $request->hasHeader('Authorization', 'Bearer test-write-token')
            && $request['hostname'] === 'example.com' && $request['ssl']['method'] === 'txt'
            && $request['custom_metadata']['aeris_request_id'] === $record->request_key);
        $this->get("/management/organizations/{$organization->id}")->assertSee($remoteId)->assertDontSee('test-write-token');
        $this->delete($path, ['confirmation' => 'wrong'])->assertSessionHasErrors('confirmation');
        $this->delete($path, ['confirmation' => 'example.com'])->assertRedirect()->assertSessionHas('status');
        $this->assertDatabaseCount('cloudflare_hostnames', 0);
        $this->assertDatabaseHas('organization_domains', ['id' => $domain->id]);
        Http::assertSent(fn ($request) => $request->method() === 'DELETE'
            && $request->url() === 'https://api.cloudflare.com/client/v4/zones/'.str_repeat('a', 32).'/custom_hostnames/'.$remoteId);
    }

    public function test_saved_hostname_status_uses_its_original_zone_and_read_token(): void
    {
        [$organization, $domain] = $this->verifiedDomain();
        $id = '11111111-1111-4111-8111-111111111111';
        $record = $domain->cloudflareHostname()->create([
            'zone_id' => str_repeat('a', 32), 'request_key' => '22222222-2222-4222-8222-222222222222', 'state' => 'recorded',
        ]);
        $record->forceFill(['remote_id' => $id])->save();
        config(['aeris.cloudflare_provisioning_enabled' => false, 'services.cloudflare.zone_id' => str_repeat('b', 32), 'services.cloudflare.token' => 'read-token']);
        Http::fake(['api.cloudflare.com/*' => Http::response(['success' => true, 'result' => [
            'id' => $id, 'hostname' => 'example.com', 'status' => 'active', 'ssl' => ['status' => 'pending_validation'],
        ]])]);
        $path = "/management/organizations/{$organization->id}/domains/{$domain->id}/cloudflare/check";
        $this->get("/management/organizations/{$organization->id}")->assertSee('Check Cloudflare status');
        $this->post($path)->assertRedirect()->assertSessionHas('status', 'Cloudflare check for example.com: hostname active; certificate pending_validation. This does not verify DNS or site routing.');
        Http::assertSent(fn ($request) => $request->method() === 'GET'
            && $request->url() === 'https://api.cloudflare.com/client/v4/zones/'.str_repeat('a', 32).'/custom_hostnames/'.$id
            && $request->hasHeader('Authorization', 'Bearer read-token'));
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $this->post("/management/organizations/{$other->id}/domains/{$domain->id}/cloudflare/check")->assertNotFound();
        session()->forget('auth.password_confirmed_at');
        $this->post($path)->assertRedirect('/management/confirm-password');
        Http::assertSentCount(1);
    }

    public function test_hostname_check_rejects_mismatched_provider_identity(): void
    {
        [$organization, $domain] = $this->verifiedDomain();
        $id = '11111111-1111-4111-8111-111111111111';
        $record = $domain->cloudflareHostname()->create([
            'zone_id' => str_repeat('a', 32), 'request_key' => '22222222-2222-4222-8222-222222222222', 'state' => 'recorded',
        ]);
        $record->forceFill(['remote_id' => $id])->save();
        config(['services.cloudflare.token' => 'read-token']);
        Http::fake(['api.cloudflare.com/*' => Http::response(['success' => true, 'result' => [
            'id' => $id, 'hostname' => 'other.example', 'status' => 'active', 'ssl' => ['status' => 'active'],
        ]])]);
        $this->post("/management/organizations/{$organization->id}/domains/{$domain->id}/cloudflare/check")
            ->assertSessionHasErrors('domain');
    }

    public function test_timeout_retains_reservation_and_never_automatically_retries_or_adopts(): void
    {
        [$organization, $domain] = $this->verifiedDomain();
        $this->dnsReturns($domain, 2);
        Http::fake(fn () => throw new ConnectionException('timeout'));
        $path = "/management/organizations/{$organization->id}/domains/{$domain->id}/cloudflare";
        $this->post($path)->assertSessionHasErrors('domain');
        $record = $domain->cloudflareHostname()->firstOrFail();
        $this->assertSame('creating', $record->state);
        $this->assertNull($record->remote_id);
        Http::fake();
        $this->post($path)->assertSessionHasErrors('domain');
        Http::assertNothingSent();
        $this->post("$path/release", ['confirmation' => 'example.com'])->assertSessionHasErrors('inspected');
        $this->post("$path/release", ['confirmation' => 'wrong', 'inspected' => 1])->assertSessionHasErrors('confirmation');
        $this->post("$path/release", ['confirmation' => 'example.com', 'inspected' => 1])->assertRedirect();
        $this->assertDatabaseCount('cloudflare_hostnames', 0);
        Http::assertNothingSent();
    }

    public function test_lost_dns_control_or_unverified_domain_cannot_create_resources(): void
    {
        [$organization, $domain] = $this->verifiedDomain();
        $dns = Mockery::mock(DomainDns::class);
        $dns->shouldReceive('txtRecords')->once()->andReturn([]);
        $this->app->instance(DomainDns::class, $dns);
        Http::fake();
        $path = "/management/organizations/{$organization->id}/domains/{$domain->id}/cloudflare";
        $this->post($path)->assertSessionHasErrors('domain');
        $domain->forceFill(['verified_at' => null, 'verified_hostname' => null])->save();
        $this->post($path)->assertSessionHasErrors('domain');
        $this->assertDatabaseCount('cloudflare_hostnames', 0);
        Http::assertNothingSent();
    }

    public function test_hostname_creation_is_blocked_while_site_deletion_is_unconfirmed(): void
    {
        [$organization, $domain] = $this->verifiedDomain();
        $site = $organization->sites()->make(['slug' => 'example', 'title' => 'Example']);
        $site->organization_domain_id = $domain->id;
        $site->saveOrFail();
        $site->environments()->create(['name' => 'development', 'status' => 'ready', 'worker_deletion_pending' => true]);
        $this->dnsReturns($domain);
        Http::fake();
        $this->post("/management/organizations/{$organization->id}/domains/{$domain->id}/cloudflare")
            ->assertSessionHasErrors('domain');
        $this->assertDatabaseCount('cloudflare_hostnames', 0);
        Http::assertNothingSent();
    }

    public function test_uncertain_deletion_retains_the_original_resource_and_refuses_retry(): void
    {
        [$organization, $domain] = $this->verifiedDomain();
        $record = $domain->cloudflareHostname()->create([
            'zone_id' => str_repeat('a', 32), 'request_key' => '22222222-2222-4222-8222-222222222222', 'state' => 'recorded',
        ]);
        $record->forceFill(['remote_id' => '11111111-1111-4111-8111-111111111111'])->save();
        Http::fake(fn () => throw new ConnectionException('timeout'));
        $path = "/management/organizations/{$organization->id}/domains/{$domain->id}/cloudflare";
        $this->delete($path, ['confirmation' => 'example.com'])->assertSessionHasErrors('domain');
        $this->assertSame('deleting', $record->fresh()->state);
        $this->assertNotNull($record->fresh()->remote_id);
        Http::fake();
        $this->delete($path, ['confirmation' => 'example.com'])->assertSessionHasErrors('domain');
        Http::assertNothingSent();
    }

    public function test_stale_create_response_cannot_confirm_a_replacement_reservation(): void
    {
        [$organization, $domain] = $this->verifiedDomain();
        $this->dnsReturns($domain);
        Http::fake(function () use ($domain) {
            $domain->cloudflareHostname()->delete();
            $domain->cloudflareHostname()->create([
                'zone_id' => str_repeat('a', 32), 'request_key' => '22222222-2222-4222-8222-222222222222', 'state' => 'creating',
            ]);

            return Http::response(['success' => true, 'result' => [
                'id' => '11111111-1111-4111-8111-111111111111', 'hostname' => 'example.com',
            ]]);
        });
        $this->post("/management/organizations/{$organization->id}/domains/{$domain->id}/cloudflare")->assertSessionHasErrors('domain');
        $replacement = $domain->cloudflareHostname()->firstOrFail();
        $this->assertSame('22222222-2222-4222-8222-222222222222', $replacement->request_key);
        $this->assertSame('creating', $replacement->state);
        $this->assertNull($replacement->remote_id);
    }

    public function test_unresolved_cloudflare_resources_prevent_domain_removal(): void
    {
        [$organization, $domain] = $this->verifiedDomain();
        $domain->cloudflareHostname()->create([
            'zone_id' => str_repeat('a', 32), 'request_key' => '22222222-2222-4222-8222-222222222222', 'state' => 'creating',
        ]);
        $user = User::factory()->create();
        $organization->users()->attach($user, ['role' => 'owner']);
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()])
            ->delete("/user/organizations/{$organization->id}/domains/{$domain->id}")->assertSessionHasErrors('domain');
        $this->assertDatabaseHas('organization_domains', ['id' => $domain->id]);
    }

    public function test_provisioning_is_opt_in_and_password_protected(): void
    {
        [$organization, $domain] = $this->verifiedDomain();
        Http::fake();
        $path = "/management/organizations/{$organization->id}/domains/{$domain->id}/cloudflare";
        config(['aeris.cloudflare_provisioning_enabled' => false]);
        $this->post($path)->assertNotFound();
        config(['aeris.cloudflare_provisioning_enabled' => true]);
        session()->forget('auth.password_confirmed_at');
        $this->post($path)->assertRedirect('/management/confirm-password');
        $this->assertDatabaseCount('cloudflare_hostnames', 0);
        Http::assertNothingSent();
    }

    private function verifiedDomain(): array
    {
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $domain = $organization->domains()->create(['hostname' => 'example.com', 'verification_token' => str_repeat('a', 64)]);
        $domain->forceFill(['verified_hostname' => 'example.com', 'verified_at' => now()])->save();

        return [$organization, $domain];
    }

    private function dnsReturns(OrganizationDomain $domain, int $times = 1): void
    {
        $dns = Mockery::mock(DomainDns::class);
        $dns->shouldReceive('txtRecords')->times($times)->with('_aeris-verification.example.com')
            ->andReturn(['aeris-domain-verification='.$domain->verification_token]);
        $this->app->instance(DomainDns::class, $dns);
    }
}
