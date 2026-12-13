<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Integrations\Models\Integration;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Organizations\Models\OrganizationDomain;
use MM\Aeris\Organizations\Services\DomainDns;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Users\Models\User;
use Mockery;
use RuntimeException;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class UserDomainsTest extends TestCase
{
    use RefreshDatabase;
    use UsesPortalAuthentication;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortalAuthentication();
        config([
            'services.aeris_worker.local_portal_enabled' => true,
            'services.aeris_worker.url' => 'http://127.0.0.1:8081',
            'aeris.organizations_enabled' => true,
            'aeris.management_require_mfa' => false,
        ]);
        Integration::create(['provider' => 'cloudflare', 'enabled' => true,
            'credentials' => ['token' => 'connected-test-token'],
            'settings' => ['connected' => true, 'account_id' => str_repeat('a', 32), 'domains_enabled' => true]]);
    }

    /**
     * Hide new claims and reject direct requests whenever the domains service is unavailable.
     *
     * @return void
     */
    public function test_new_domains_require_a_connected_and_enabled_domains_service_for_users_and_operators(): void
    {
        [$user, $organization] = $this->organization('owner');
        $manager = $this->signInManager();
        $manager->update(['role' => PortalRole::SuperAdmin]);
        $this->actingAs($user, 'web')->withSession([
            'auth.password_confirmed_at' => time(), 'auth.password_confirmed_at' => time(),
        ]);
        $integration = Integration::firstOrFail();
        foreach ([
            ['enabled' => false, 'settings' => ['connected' => true, 'domains_enabled' => false]],
            ['enabled' => true, 'settings' => ['connected' => true, 'domains_enabled' => false, 'storage_enabled' => true]],
            ['enabled' => true, 'settings' => ['connected' => false, 'domains_enabled' => true]],
        ] as $state) {
            $integration->update($state);
            foreach (['/'] as $prefix) {
                $path = "$prefix/organizations/{$organization->id}/domains";
                $this->get($path)->assertOk()->assertSee('local-only mode')->assertDontSee('name="hostname"', false);
                $this->post($path, ['hostname' => 'example.com'])->assertSessionHasErrors('hostname');
            }
        }
        $integration->delete();
        $path = "/organizations/{$organization->id}/domains";
        $this->get($path)->assertOk()->assertDontSee('name="hostname"', false);
        $this->post($path, ['hostname' => 'example.com'])->assertSessionHasErrors('hostname');
        $this->assertDatabaseCount('organization_domains', 0);
    }

    public function test_owner_can_add_and_verify_a_domain_without_configuring_routing(): void
    {
        [$user, $organization] = $this->organization('owner');
        $this->actingAs($user, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        $path = "/organizations/{$organization->id}/domains";
        $this->post($path, ['hostname' => 'Example.COM'])->assertRedirect($path);
        $claim = OrganizationDomain::firstOrFail();
        $this->assertSame('example.com', $claim->hostname);
        $this->assertNotSame($claim->verification_token, DB::table('organization_domains')->value('verification_token'));
        $this->assertArrayNotHasKey('verification_token', $claim->toArray());
        $this->get($path)->assertOk()->assertSee('_aeris-verification.example.com')
            ->assertSee('aeris-domain-verification='.$claim->verification_token)->assertSee('does not configure DNS routing');

        $dns = Mockery::mock(DomainDns::class);
        $dns->shouldReceive('txtRecords')->once()->with('_aeris-verification.example.com')
            ->andReturn(['unrelated', 'aeris-domain-verification='.$claim->verification_token]);
        $this->app->instance(DomainDns::class, $dns);
        $this->post("$path/{$claim->id}/verify")->assertSessionHas('status');
        $this->assertSame('example.com', $claim->fresh()->verified_hostname);
        $this->assertNotNull($claim->fresh()->verified_at);
        $this->get($path)->assertSee('Ownership verified')->assertSee('TLS are not configured');
    }

    public function test_wrong_record_and_dns_failure_do_not_verify_a_domain(): void
    {
        [$user, $organization] = $this->organization('owner');
        $claim = $organization->domains()->create(['hostname' => 'example.com', 'verification_token' => str_repeat('a', 64)]);
        $this->actingAs($user, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        $dns = Mockery::mock(DomainDns::class);
        $dns->shouldReceive('txtRecords')->once()->with('_aeris-verification.example.com')->andReturn(['aeris-domain-verification=wrong'])->ordered();
        $dns->shouldReceive('txtRecords')->once()->with('_aeris-verification.example.com')->andThrow(new RuntimeException('DNS lookup failed.'))->ordered();
        $this->app->instance(DomainDns::class, $dns);
        $this->post("/organizations/{$organization->id}/domains/{$claim->id}/verify")->assertSessionHasErrors([
            'domain' => 'The ownership TXT record at _aeris-verification.example.com does not yet match. If it was just added or changed, allow time for DNS caches to refresh, then try again.',
        ]);
        $this->post("/organizations/{$organization->id}/domains/{$claim->id}/verify")->assertSessionHasErrors('domain');
        $this->assertNull($claim->fresh()->verified_at);
    }

    public function test_same_domain_can_be_pending_in_multiple_organizations_but_only_one_can_verify(): void
    {
        [$firstUser, $first] = $this->organization('owner');
        [$secondUser, $second] = $this->organization('owner');
        $firstClaim = $first->domains()->create(['hostname' => 'example.com', 'verification_token' => str_repeat('a', 64)]);
        $secondClaim = $second->domains()->create(['hostname' => 'example.com', 'verification_token' => str_repeat('b', 64)]);
        $dns = Mockery::mock(DomainDns::class);
        $dns->shouldReceive('txtRecords')->twice()->andReturn([
            'aeris-domain-verification='.$firstClaim->verification_token,
            'aeris-domain-verification='.$secondClaim->verification_token,
        ]);
        $this->app->instance(DomainDns::class, $dns);
        $this->actingAs($firstUser, 'web')->withSession(['auth.password_confirmed_at' => time()])
            ->post("/organizations/{$first->id}/domains/{$firstClaim->id}/verify")->assertSessionHas('status');
        $this->actingAs($secondUser, 'web')->withSession(['auth.password_confirmed_at' => time()])
            ->post("/organizations/{$second->id}/domains/{$secondClaim->id}/verify")->assertSessionHasErrors('domain');
        $this->assertNull($secondClaim->fresh()->verified_at);
    }

    /**
     * Reject exact verified domain reuse before starting another ownership challenge.
     *
     * @return void
     */
    public function test_adding_a_domain_already_verified_elsewhere_returns_a_clear_error(): void
    {
        [$firstUser, $first] = $this->organization('owner');
        [$secondUser, $second] = $this->organization('owner');
        $claim = $first->domains()->create(['hostname' => 'example.com', 'verification_token' => str_repeat('a', 64)]);
        $claim->forceFill(['verified_hostname' => 'example.com', 'verified_at' => now()])->saveOrFail();
        $this->actingAs($secondUser, 'web')->withSession(['auth.password_confirmed_at' => time()])
            ->post("/organizations/{$second->id}/domains", ['hostname' => ' Example.COM '])
            ->assertSessionHasErrors(['hostname' => 'This domain is already in use. Choose another domain.']);
        $this->assertSame(0, $second->domains()->count());
        Http::assertNothingSent();
    }

    /**
     * Block reuse of an exact active address even for legacy environments without claims.
     *
     * @return void
     */
    public function test_adding_a_domain_already_used_by_an_environment_is_rejected(): void
    {
        [$user, $organization] = $this->organization('owner');
        $site = Site::create(['slug' => 'existing', 'title' => 'Existing']);
        $site->environments()->create(['name' => 'production', 'worker_site_slug' => 'existing',
            'status' => 'ready', 'url' => 'https://example.com']);
        $this->actingAs($user, 'web')->withSession(['auth.password_confirmed_at' => time()])
            ->post("/organizations/{$organization->id}/domains", ['hostname' => 'Example.COM'])
            ->assertSessionHasErrors(['hostname' => 'This domain is already in use. Choose another domain.']);
        $this->assertSame(0, $organization->domains()->count());
        Http::assertNothingSent();
    }

    /**
     * Explain duplicate pending claims even when the organization's quota is full.
     *
     * @return void
     */
    public function test_duplicate_pending_domain_is_reported_before_the_domain_limit(): void
    {
        [$user, $organization] = $this->organization('owner');
        $organization->update(['domain_limit' => 1]);
        $organization->domains()->create(['hostname' => 'example.com', 'verification_token' => str_repeat('a', 64)]);
        $this->actingAs($user, 'web')->withSession(['auth.password_confirmed_at' => time()])
            ->post("/organizations/{$organization->id}/domains", ['hostname' => 'Example.COM'])
            ->assertSessionHasErrors('hostname');
        $this->assertSame(1, $organization->domains()->count());
        Http::assertNothingSent();
    }

    public function test_invalid_names_and_cross_organization_deletions_are_rejected(): void
    {
        [$user, $organization] = $this->organization('admin');
        [, $other] = $this->organization('owner');
        $claim = $other->domains()->create(['hostname' => 'example.com', 'verification_token' => str_repeat('a', 64)]);
        $this->actingAs($user, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        $path = "/organizations/{$organization->id}/domains";
        foreach (['https://example.com', '*.example.com', 'bad_label.example.com'] as $name) {
            $this->post($path, ['hostname' => $name])->assertSessionHasErrors('hostname');
        }
        $this->delete("$path/{$claim->id}", ['confirmation' => $claim->hostname])->assertNotFound();
        $this->assertDatabaseHas('organization_domains', ['id' => $claim->id]);
    }

    public function test_domain_limit_counts_pending_claims_and_is_enforced_per_organization(): void
    {
        [$user, $organization] = $this->organization('owner');
        $organization->update(['domain_limit' => 1]);
        $this->actingAs($user, 'web')->withSession(['auth.password_confirmed_at' => time()]);
        $path = "/organizations/{$organization->id}/domains";
        $this->post($path, ['hostname' => 'first.example.com'])->assertRedirect();
        $first = $organization->domains()->firstOrFail();
        $this->get($path)->assertSee('Domain claims: 1 of 1');
        $this->post($path, ['hostname' => 'second.example.com'])->assertSessionHasErrors('hostname');
        $this->assertSame(1, $organization->domains()->count());
        $this->delete("$path/{$first->id}", ['confirmation' => $first->hostname])->assertRedirect();
        $this->post($path, ['hostname' => 'second.example.com'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('organization_domains', ['organization_id' => $organization->id, 'hostname' => 'second.example.com']);
    }

    private function organization(string $role): array
    {
        $user = User::factory()->create(['role' => 'super_admin']);
        $organization = Organization::create(['name' => 'Example', 'slug' => 'org-'.bin2hex(random_bytes(5))]);

        return [$user, $organization];
    }
}
