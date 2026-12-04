<?php

namespace Tests\Feature;

use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use MM\Aeris\Models\Organization;
use MM\Aeris\Models\User;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class DomainUiTest extends TestCase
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
            'aeris.users_enabled' => true,
            'aeris.cloudflare_provisioning_enabled' => true,
            'services.cloudflare.zone_id' => str_repeat('a', 32),
            'services.cloudflare.write_token' => 'test-write-token',
        ]);
    }

    public function test_customer_sees_compact_connection_and_distinct_validation_records(): void
    {
        [$organization, $domain] = $this->domain(true);
        $resource = $domain->cloudflareHostname()->create([
            'zone_id' => str_repeat('a', 32), 'request_key' => '22222222-2222-4222-8222-222222222222',
            'state' => 'recorded', 'target_hostname' => 'site.example.test',
        ]);
        $resource->forceFill(['remote_id' => '11111111-1111-4111-8111-111111111111'])->save();
        $user = User::factory()->create();
        $organization->users()->attach($user, ['role' => 'owner']);
        $record = ['type' => 'TXT', 'name' => '_acme-challenge.example.com', 'value' => 'proof-one'];
        $this->actingAs($user, 'web')->withSession([
            'user.password_confirmed_at' => time(),
            'cloudflare_validation' => ['domain_id' => $domain->id, 'result' => [
                'status' => 'pending', 'certificate' => 'pending_validation',
                'validation' => [$record, $record, [...$record, 'value' => 'proof-two']],
            ]],
        ]);

        $response = $this->get("/user/organizations/{$organization->id}/domains")->assertOk()
            ->assertSee('site.example.test')->assertSee('Awaiting validation')->assertDontSee('pending_validation')
            ->assertSee('Connection prepared')->assertSee('Not used as a site address.')
            ->assertDontSee('name="site_environment_id"', false)
            ->assertDontSee('Choose a site')->assertDontSee('Connect domain')
            ->assertDontSee('Check the public address after DNS and certificate activation.')
            ->assertDontSee('Routing does not change the WordPress address.')
            ->assertDontSee('contact a portal administrator to disconnect')
            ->assertDontSee('22222222-2222-4222-8222-222222222222');
        $xpath = $this->xpath($response->getContent());
        $this->assertSame(1, $xpath->query("//article//details[not(@open)]/summary[contains(., 'Ownership verified')]")->length);
        $this->assertSame(1, $xpath->query("//article//td/code[text()='proof-one']")->length);
        $this->assertSame(1, $xpath->query("//article//td/code[text()='proof-two']")->length);
        $this->assertSame(2, $xpath->query("//article//td/code[text()='_acme-challenge.example.com']")->length);
    }

    public function test_unverified_domain_shows_proof_as_the_next_action(): void
    {
        [$organization] = $this->domain(false);
        $user = User::factory()->create();
        $organization->users()->attach($user, ['role' => 'owner']);
        $response = $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()])
            ->get("/user/organizations/{$organization->id}/domains")->assertOk();
        $xpath = $this->xpath($response->getContent());
        $this->assertSame(1, $xpath->query('//article/table | //article/div/table')->length);
        $this->assertSame(1, $xpath->query("//article//button[contains(., 'Check ownership')]")->length);
        $this->assertSame(0, $xpath->query("//article//details/summary[contains(., 'Ownership verified')]")->length);
    }

    public function test_persisted_dns_records_survive_refresh_and_another_domains_session_check(): void
    {
        [$organization, $domain] = $this->domain(true);
        $other = $organization->domains()->create(['hostname' => 'other.example.com', 'verification_token' => str_repeat('b', 64)]);
        foreach ([$domain, $other] as $index => $claim) {
            $resource = $claim->cloudflareHostname()->create([
                'zone_id' => str_repeat('a', 32), 'request_key' => sprintf('22222222-2222-4222-8222-%012d', $index + 1),
                'state' => 'recorded', 'target_hostname' => 'site.example.test',
            ]);
            $resource->forceFill(['validation' => [
                'hostname' => $claim->hostname, 'status' => 'active', 'certificate' => 'pending_validation',
                'origin' => 'site.example.test', 'dns_matches' => false,
                'validation' => [['type' => 'TXT', 'name' => '_acme-challenge.'.$claim->hostname, 'value' => 'stored-proof-'.$index]],
            ]])->save();
        }
        $user = User::factory()->create();
        $organization->users()->attach($user, ['role' => 'owner']);
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $path = "/user/organizations/{$organization->id}/domains";
        $this->get($path)->assertOk()->assertSee('stored-proof-0')->assertSee('stored-proof-1');
        $this->withSession(['cloudflare_validation' => ['domain_id' => $other->id, 'result' => [
            'status' => 'active', 'certificate' => 'active', 'validation' => [],
        ]]]);
        $this->get($path)->assertOk()->assertSee('stored-proof-0')->assertSee('stored-proof-1')
            ->assertSee('Awaiting validation')->assertSee('Awaiting DNS changes')
            ->assertDontSee('pending_validation')->assertSee('id="domain-'.$domain->id.'"', false);
    }

    public function test_readiness_requires_matching_validation_and_keeps_environment_return_link(): void
    {
        [$organization, $domain] = $this->domain(true);
        $site = $organization->sites()->create(['title' => 'Prepared site', 'slug' => 'prepared-site']);
        $environment = $site->environments()->create([
            'name' => 'staging', 'worker_site_slug' => 'prepared-site-stage', 'status' => 'ready',
            'url' => 'https://default.example.test', 'worker_claim_confirmed' => true,
        ]);
        $user = User::factory()->create();
        $organization->users()->attach($user, ['role' => 'owner']);
        $this->actingAs($user, 'web')->withSession(['user.password_confirmed_at' => time()]);
        $path = "/user/organizations/{$organization->id}/domains";
        $this->get($path)->assertOk()->assertSee('Select Set up domain in your environment to get its DNS records.')
            ->assertSee('Not ready')->assertDontSee('Ready to use');
        $resource = $domain->cloudflareHostname()->create([
            'zone_id' => str_repeat('a', 32), 'request_key' => '22222222-2222-4222-8222-222222222222',
            'state' => 'recorded', 'target_hostname' => 'default.example.test', 'site_environment_id' => $environment->id,
        ]);
        $resource->forceFill(['validation' => [
            'hostname' => $domain->hostname, 'status' => 'active', 'certificate' => 'active',
            'origin' => 'default.example.test', 'dns_matches' => true, 'validation' => [],
        ]])->save();
        $this->get($path)->assertOk()->assertSee('Not ready')->assertDontSee('Ready to use');
        $resource->forceFill(['validated_at' => now()])->save();
        $this->get($path)->assertOk()->assertSee('Ready to use')->assertDontSee('Not ready')
            ->assertSee("/user/organizations/{$organization->id}/sites/{$site->id}#change-site-address-{$environment->id}", false)
            ->assertSee('Not used as a site address.')->assertDontSee('name="site_environment_id"', false);
        $resource->forceFill(['validation' => [...$resource->validation, 'hostname' => 'different.example.com']])->save();
        $this->get($path)->assertOk()->assertSee('Not ready')->assertDontSee('Ready to use');
        $resource->forceFill(['validation' => [...$resource->validation, 'hostname' => $domain->hostname]])->save();
        $resource->forceFill(['validated_at' => null])->save();
        $this->get($path)->assertOk()->assertSee('Not ready')->assertSee('Matches target')->assertDontSee('Ready to use');
    }

    public function test_domain_page_links_current_and_pending_bindings_without_binding_controls(): void
    {
        [$organization] = $this->domain(true);
        $site = $organization->sites()->create(['title' => 'Bound site', 'slug' => 'bound-site']);
        $environment = $site->environments()->create([
            'name' => 'production', 'worker_site_slug' => 'bound-site', 'status' => 'ready',
            'url' => 'https://example.com', 'worker_claim_confirmed' => true,
        ]);
        $user = User::factory()->create();
        $organization->users()->attach($user, ['role' => 'owner']);
        $manager = $this->signInManager();
        foreach (['/user', '/management'] as $prefix) {
            $this->actingAs($user, 'web')->actingAs($manager, 'management')->withSession([
                'user.password_confirmed_at' => time(), 'auth.password_confirmed_at' => time(),
            ]);
            $this->get("$prefix/organizations/{$organization->id}/domains")->assertOk()
                ->assertSee('Site address')->assertSee('Bound site')
                ->assertSee("$prefix/organizations/{$organization->id}/sites/{$site->id}#change-site-address-{$environment->id}", false)
                ->assertDontSee('name="site_environment_id"', false)->assertDontSee('remove-domain-heading-', false);
        }
        $environment->update(['url' => 'https://default.example.test', 'pending_url' => 'https://example.com']);
        $this->get("/user/organizations/{$organization->id}/domains")->assertOk()
            ->assertSee('Address change pending')->assertDontSee('remove-domain-heading-', false);
    }

    public function test_advanced_recovery_page_and_navigation_are_removed(): void
    {
        $this->signInManager();
        [$organization, $domain] = $this->domain(true);
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->get("/management/organizations/{$organization->id}/domain-tools")->assertNotFound();
        $this->get("/management/organizations/{$organization->id}/domains")->assertOk()
            ->assertDontSee('/domain-tools')->assertDontSee('Advanced domain recovery tools');
        $this->get("/management/organizations/{$organization->id}")->assertOk()
            ->assertDontSee('/domain-tools')->assertDontSee('Domain recovery tools');
    }

    public function test_unused_managed_domain_has_guarded_removal_in_the_main_page(): void
    {
        $this->signInManager();
        [$organization, $domain] = $this->domain(true);
        $domain->cloudflareHostname()->create([
            'zone_id' => str_repeat('a', 32), 'request_key' => '22222222-2222-4222-8222-222222222222', 'state' => 'recorded',
        ]);
        $response = $this->withSession(['auth.password_confirmed_at' => time()])
            ->get("/management/organizations/{$organization->id}/domains")->assertOk();
        $xpath = $this->xpath($response->getContent());
        $dialog = "//dialog[@aria-labelledby='remove-domain-heading-{$domain->id}']";
        $this->assertSame(1, $xpath->query($dialog."[not(@open)]//input[@name='confirmation' and @required]")->length);
        $this->assertSame(1, $xpath->query($dialog."//div[contains(@class, 'form-actions')]/button[@type='submit' and contains(@class, 'button-danger')]")->length);
        $response->assertSee('x-on:keydown.escape.capture.stop.prevent="if (!busy) $refs.confirmRemoval.close()"', false)
            ->assertSee('x-on:submit="if (busy) $event.preventDefault(); else busy = true"', false);
    }

    private function domain(bool $verified): array
    {
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $domain = $organization->domains()->create(['hostname' => 'example.com', 'verification_token' => str_repeat('a', 64)]);
        if ($verified) {
            $domain->forceFill(['verified_hostname' => 'example.com', 'verified_at' => now()])->save();
        }

        return [$organization, $domain];
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument;
        @$document->loadHTML($html);

        return new DOMXPath($document);
    }
}
