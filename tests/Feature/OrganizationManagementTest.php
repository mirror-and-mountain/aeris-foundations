<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Integrations\Models\Integration;
use MM\Aeris\Organizations\Livewire\OrganizationManager;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Sites\Models\SiteRecovery;
use MM\Aeris\Users\Models\User;
use MM\Aeris\Workers\Models\WorkerConnection;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class OrganizationManagementTest extends TestCase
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
        ]);
        $this->signInManager();
    }

    /**
     * Keep organizations available without any feature flag or portal override.
     *
     * @return void
     */
    public function test_organizations_are_always_available(): void
    {
        $this->get('/settings')->assertOk()->assertSee('Organizations');
        $this->get('/organizations')->assertOk()->assertSee('Create an organization');
        $organization = Organization::create(['name' => 'Existing organization', 'slug' => 'existing']);
        $this->get('/organizations')->assertOk()->assertSee('Existing organization')
            ->assertSee('href="'.route('organizations.show', $organization).'" aria-label="Manage Existing organization">Manage</a>', false);
    }

    /**
     * Keep operator organization tabs ordered while preserving role and feature visibility.
     *
     * @return void
     */
    public function test_organization_tabs_follow_the_management_order(): void
    {
        $org = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $settings = PortalSetting::current();
        $settings->forceFill(['customer_portals_enabled' => true])->save();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        foreach ([
            [PortalRole::SuperAdmin, true, ['Services', 'Users', 'Mail', 'Domains', 'API', 'Workers', 'Settings']],
            [PortalRole::SuperAdmin, false, ['Services', 'Mail', 'Domains', 'API', 'Workers', 'Settings']],
            [PortalRole::ViewOnly, false, ['Services', 'Mail']],
        ] as [$role, $enabled, $expected]) {
            auth('web')->user()->update(['role' => $role]);
            $settings->forceFill(['customer_portals_enabled' => $enabled])->save();
            $response = $this->get(route('organizations.show', $org))->assertOk();
            $document = new \DOMDocument;
            $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
            $links = (new \DOMXPath($document))->query('//nav[@aria-label="Organization sections"]/a');
            $this->assertSame($expected, array_map(fn ($link): string => trim($link->textContent), iterator_to_array($links)));
        }
    }

    public function test_management_dashboard_tracks_feature_flags_and_organization_site_scope(): void
    {
        config(['aeris.users_enabled' => true]);
        $first = Organization::create(['name' => 'First', 'slug' => 'first']);
        $second = Organization::create(['name' => 'Second', 'slug' => 'second']);
        $first->sites()->create(['application' => 'meros', 'title' => 'First site', 'slug' => 'first-site']);
        $second->sites()->create(['application' => 'meros', 'title' => 'Other site', 'slug' => 'other-site']);
        User::factory()->create();

        $this->get('/')->assertOk()->assertSee('Management dashboard')
            ->assertDontSee('2 organizations')->assertDontSee('2 organization-owned sites')
            ->assertDontSee('Development sites');
        $this->withSession(['auth.password_confirmed_at' => time()])
            ->get("/organizations/{$first->id}")->assertOk()
            ->assertSee('First site')->assertDontSee('Other site')
            ->assertSee('>Services</a>', false)->assertDontSee('class="card stat-card"', false)
            ->assertSee(route('organizations.sites.create', $first))->assertSee(route('organizations.domains', $first))
            ->assertSee('<table class="data-table organization-sites-table">', false)->assertSee('Search sites');

    }

    public function test_worker_dashboard_card_respects_management_access(): void
    {
        WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('a', 32)]);
        $this->get('/')->assertOk()->assertDontSee('Worker connections:')->assertDontSee('Manage workers');
        $this->get('/workers')->assertRedirect('/confirm-password');
        $this->withSession(['auth.password_confirmed_at' => time()])->get('/workers')->assertOk()
            ->assertSee('Retire a worker')->assertSee('sudo aeris decommission');
        auth('web')->user()->update(['role' => PortalRole::ViewOnly]);
        $this->get('/')->assertRedirect('/organizations');
        $this->get('/workers')->assertForbidden();
    }

    public function test_dashboard_shows_cloudflare_connection_and_zone_readiness(): void
    {
        $this->get('/')->assertOk()->assertSee('Cloudflare account not connected.')
            ->assertSee(route('settings.integrations.cloudflare'));

        $integration = Integration::create([
            'provider' => 'cloudflare', 'enabled' => false,
            'settings' => ['connected' => true, 'zone_id' => 'zone', 'zone_verified' => false, 'domains_enabled' => false],
        ]);
        WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('a', 32)]);
        $this->get('/')->assertOk()->assertDontSee('Start setup')->assertSee('Cloudflare account connected.')
            ->assertSee('Site zone verification not recorded')->assertSee('Domains and tunnels are not currently enabled.')
            ->assertDontSee('Site zone verification recorded.');

        $integration->update(['enabled' => true, 'settings' => [
            'connected' => true, 'zone_id' => 'zone', 'zone_verified' => true, 'domains_enabled' => true,
        ]]);
        $this->get('/')->assertOk()->assertSee('Site zone verification recorded.')
            ->assertSee('Domains and tunnels are enabled.');

        $integration->update(['settings' => [
            'connected' => true, 'zone_verified' => true, 'domains_enabled' => true, 'cleanup_pending' => true,
        ]]);
        $this->get('/')->assertOk()->assertSee('Site zone verification not recorded')
            ->assertSee('Domains and tunnels are not currently enabled.');
    }

    public function test_stripe_dashboard_card_requires_customer_services_and_reports_configuration(): void
    {
        $this->get('/')->assertOk()->assertDontSee(route('settings.integrations.stripe'));
        PortalSetting::current()->forceFill(['customer_portals_enabled' => true])->save();
        $this->get('/')->assertOk()->assertSee(route('settings.integrations.stripe'))
            ->assertSee('Stripe credentials are missing, invalid, or disabled.');

        $integration = Integration::create(['provider' => 'stripe', 'enabled' => true, 'credentials' => [
            'secret_key' => 'sk_test_123', 'webhook_secret' => 'whsec_123',
        ]]);
        $this->get('/')->assertOk()->assertSee('Stripe credentials are configured.')
            ->assertSee('Ensure the webhook endpoint is subscribed')->assertDontSee('sk_test_123')
            ->assertDontSee('whsec_123');
        $integration->update(['enabled' => false]);
        $this->get('/')->assertOk()->assertSee('Stripe credentials are missing, invalid, or disabled.');
    }

    public function test_dashboard_setup_links_are_not_exposed_to_other_roles(): void
    {
        PortalSetting::current()->forceFill(['customer_portals_enabled' => true])->save();
        foreach ([PortalRole::OrganizationManager, PortalRole::ViewOnly] as $role) {
            auth('web')->user()->update(['role' => $role]);
            $this->get('/')->assertRedirect('/organizations');
            $this->get('/organizations')->assertOk()->assertDontSee(route('settings.integrations.cloudflare'))
                ->assertDontSee(route('settings.integrations.stripe'));
            $this->withSession(['auth.password_confirmed_at' => time()])
                ->get(route('settings.integrations.cloudflare'))->assertForbidden();
            $this->get(route('settings.integrations.stripe'))->assertForbidden();
        }
    }

    public function test_user_overview_paginates_accounts(): void
    {
        config(['aeris.users_enabled' => true]);
        User::factory()->count(51)->create();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->get('/users')->assertOk()->assertSee('Page 1 of 2')->assertSee('Next');
        $this->get('/users?page=2')->assertOk()->assertSee('Page 2 of 2')->assertSee('Previous');
    }

    public function test_organization_directory_filters_results(): void
    {
        config(['aeris.users_enabled' => true]);
        $first = Organization::create(['name' => 'Acme', 'slug' => 'acme']);
        $second = Organization::create(['name' => 'Bravo', 'slug' => 'bravo']);
        $first->sites()->create(['application' => 'meros', 'title' => 'Site', 'slug' => 'test-site']);
        Livewire::test(OrganizationManager::class)->set('search', 'acme')->assertSee('Acme')->assertDontSee('Bravo');
        Livewire::test(OrganizationManager::class)->set('siteFilter', 'without')->assertSee('Bravo')->assertDontSee('Acme');
    }

    public function test_management_user_can_create_organizations_with_valid_unique_slugs(): void
    {
        Livewire::test(OrganizationManager::class)
            ->set('name', 'Example & Co')
            ->set('slug', 'example-co')
            ->call('create')
            ->assertHasNoErrors()
            ->assertSee('Organization created.')
            ->assertSee('Example &amp; Co', false);
        $this->assertDatabaseHas('organizations', ['name' => 'Example & Co', 'slug' => 'example-co']);

        Livewire::test(OrganizationManager::class)
            ->set('name', 'Duplicate')
            ->set('slug', 'example-co')
            ->call('create')
            ->assertHasErrors(['slug' => 'unique']);
        Livewire::test(OrganizationManager::class)
            ->set('name', '')
            ->set('slug', 'BAD_slug')
            ->call('create')
            ->assertHasErrors(['name' => 'required', 'slug' => 'regex']);
        $this->assertDatabaseCount('organizations', 1);
    }

    public function test_real_livewire_updates_create_organizations(): void
    {
        $page = $this->get('/organizations')->assertOk();
        $this->assertMatchesRegularExpression('/wire:snapshot="([^"]+)"/', $page->getContent());
        preg_match('/wire:snapshot="([^"]+)"/', $page->getContent(), $matches);
        $payload = ['components' => [[
            'snapshot' => html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5),
            'updates' => ['name' => 'Example', 'slug' => 'example'],
            'calls' => [['path' => '', 'method' => 'create', 'params' => []]],
        ]]];

        $this->withHeader('X-Livewire', 'true')->postJson('/livewire/update', $payload)->assertOk();
        $this->assertDatabaseHas('organizations', ['slug' => 'example']);

        $page = $this->get('/organizations')->assertOk();
        preg_match('/wire:snapshot="([^"]+)"/', $page->getContent(), $matches);
        $payload['components'][0]['snapshot'] = html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5);
        $payload['components'][0]['updates'] = ['name' => 'Another', 'slug' => 'another'];
        $this->withHeader('X-Livewire', 'true')->postJson('/livewire/update', $payload)->assertOk();
        $this->assertDatabaseCount('organizations', 2);
    }

    public function test_feature_controls_require_management_authentication_and_mfa(): void
    {
        auth('web')->logout();
        $this->put('/settings/features', ['demo_site_enabled' => 'disabled'])->assertRedirect('/login');
        $this->get('/organizations')->assertRedirect('/login');

        $this->actingAs(User::firstOrFail(), 'web');
        $this->requireManagementMfa(true);
        $this->put('/settings/features', ['demo_site_enabled' => 'disabled'])->assertRedirect('/security');
        $this->get('/organizations')->assertRedirect('/security');
    }

    public function test_manager_can_edit_and_delete_organization_without_user_feature(): void
    {
        config(['aeris.users_enabled' => false]);
        $organization = Organization::create(['name' => 'Original', 'slug' => 'original']);
        $this->get("/organizations/{$organization->id}")->assertRedirect('/confirm-password');
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->get("/organizations/{$organization->id}/settings")->assertOk()->assertSee('Organization details')->assertDontSee('Invite a user');
        $this->put("/organizations/{$organization->id}/details", ['name' => 'Renamed', 'slug' => 'renamed'])->assertRedirect();
        $this->assertDatabaseHas('organizations', ['id' => $organization->id, 'name' => 'Renamed', 'slug' => 'renamed']);
        $this->delete("/organizations/{$organization->id}", ['confirmation' => 'original'])->assertSessionHasErrors('confirmation');
        $this->delete("/organizations/{$organization->id}", ['confirmation' => 'renamed'])->assertRedirect('/organizations');
        $this->assertDatabaseMissing('organizations', ['id' => $organization->id]);
    }

    public function test_organization_deletion_preserves_dependencies_and_user_accounts(): void
    {
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $user = User::factory()->create();
        $user->organizationAssignments()->create(['organization_id' => $organization->id]);
        $site = $organization->sites()->create(['application' => 'meros', 'title' => 'Site', 'slug' => 'site']);
        $domain = $organization->domains()->create(['hostname' => 'example.com', 'verification_token' => str_repeat('a', 64)]);
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $path = "/organizations/{$organization->id}";
        $this->delete($path, ['confirmation' => 'example'])->assertSessionHasErrors('organization');
        $site->delete();
        $this->delete($path, ['confirmation' => 'example'])->assertSessionHasErrors('organization');
        $domain->delete();
        $this->delete($path, ['confirmation' => 'example', 'delete_last_accounts' => 1])->assertSessionHasErrors('delete_last_accounts');
        $this->delete($path, ['confirmation' => 'example'])->assertRedirect('/organizations');
        $this->assertDatabaseHas('users', ['id' => $user->id]);
        $this->assertDatabaseMissing('portal_organization_assignments', ['organization_id' => $organization->id]);
    }

    public function test_organization_limits_are_not_exposed_or_changeable(): void
    {
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example', 'domain_limit' => 1, 'site_limit' => 0]);
        $organization->domains()->create(['hostname' => 'example.com', 'verification_token' => str_repeat('a', 64)]);
        $organization->sites()->create(['application' => 'meros', 'title' => 'Existing', 'slug' => 'existing']);
        $this->withSession(['auth.password_confirmed_at' => time()])
            ->get("/organizations/{$organization->id}/settings")
            ->assertOk()->assertDontSee('Maximum domain claims')->assertDontSee('Maximum organization sites');
        $this->put("/organizations/{$organization->id}/limits", ['domain_limit' => 10, 'site_limit' => 10])->assertNotFound();
        $this->assertSame(1, $organization->fresh()->domain_limit);
        $this->assertSame(0, $organization->fresh()->site_limit);
        $this->assertSame(1, $organization->domains()->count());
        $this->assertSame(1, $organization->sites()->count());
    }

    public function test_manager_can_remove_a_domain_claim_only_after_external_resources_are_resolved(): void
    {
        config(['aeris.users_enabled' => false]);
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $domain = $organization->domains()->create(['hostname' => 'example.com', 'verification_token' => str_repeat('a', 64)]);
        $resource = $domain->cloudflareHostname()->create([
            'zone_id' => str_repeat('a', 32), 'request_key' => '22222222-2222-4222-8222-222222222222', 'state' => 'creating',
        ]);
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $path = "/organizations/{$organization->id}/domains/{$domain->id}";
        $this->delete($path, ['confirmation' => 'wrong'])->assertSessionHasErrors('confirmation');
        $this->delete($path, ['confirmation' => 'example.com'])->assertSessionHasErrors('domain');
        $resource->delete();
        $this->delete($path, ['confirmation' => 'example.com'])->assertRedirect();
        $this->assertDatabaseMissing('organization_domains', ['id' => $domain->id]);
    }

    public function test_worker_assignments_can_be_shared_but_guard_deletion_and_url_changes(): void
    {
        $first = Organization::create(['name' => 'First', 'slug' => 'first']);
        $second = Organization::create(['name' => 'Second', 'slug' => 'second']);
        $worker = WorkerConnection::create(['name' => 'Shared worker', 'url' => 'https://worker.example', 'token' => str_repeat('a', 32), 'server_label' => 'Shared VM']);
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->get("/organizations/{$first->id}/workers")->assertOk()
            ->assertSee('<table class="data-table">', false)->assertSee('No workers assigned.');
        $this->post("/organizations/{$first->id}/workers", ['worker_connection_id' => $worker->id])->assertRedirect();
        $this->post("/organizations/{$first->id}/workers", ['worker_connection_id' => $worker->id])->assertSessionHasErrors('worker_connection_id');
        $this->post("/organizations/{$second->id}/workers", ['worker_connection_id' => $worker->id])->assertRedirect();
        $this->get("/organizations/{$first->id}/workers")->assertOk()
            ->assertSee('<table class="data-table">', false)->assertSee(route('workers.show', $worker))
            ->assertSee('Shared worker')->assertSee('Shared VM')
            ->assertSee(route('organizations.workers.destroy', [$first, $worker->id]))->assertSee('Remove worker assignment')
            ->assertSee('$refs.removeWorker.showModal()', false)
            ->assertDontSee('No workers assigned.');
        $this->delete("/workers/{$worker->id}")->assertSessionHasErrors('worker');
        $this->put("/workers/{$worker->id}", [
            'name' => 'Shared worker', 'url' => 'https://other.example', 'password' => str_repeat('b', 32),
        ])->assertSessionHasErrors('url');
        $this->delete("/organizations/{$first->id}", ['confirmation' => 'first'])->assertSessionHasErrors('organization');
        $this->delete("/organizations/{$first->id}/workers/{$worker->id}")->assertSessionHasErrors('confirmation');
        $this->assertDatabaseHas('organization_worker_assignments', ['organization_id' => $first->id, 'worker_connection_id' => $worker->id]);
        $this->delete("/organizations/{$first->id}/workers/{$worker->id}", ['confirmation' => '1'])->assertSessionHasNoErrors();
        $this->delete("/workers/{$worker->id}")->assertSessionHasErrors('worker');
        $this->delete("/organizations/{$second->id}/workers/{$worker->id}", ['confirmation' => '1'])->assertSessionHasNoErrors();
        $this->delete("/workers/{$worker->id}")->assertRedirect('/workers');
    }

    public function test_worker_assignment_removal_form_submits_confirmation(): void
    {
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('a', 32)]);
        $organization->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $markup = $this->get("/organizations/{$organization->id}/workers")->assertOk()->getContent();
        $document = new \DOMDocument;
        $this->assertTrue($document->loadHTML($markup, LIBXML_NOERROR | LIBXML_NOWARNING));
        $xpath = new \DOMXPath($document);
        $action = route('organizations.workers.destroy', [$organization, $worker->id]);
        $forms = $xpath->query('//form[@action="'.$action.'"]');
        $this->assertCount(1, $forms);
        $inputs = $xpath->query('.//input[@type="hidden" and @name and not(@disabled)]', $forms->item(0));
        $payload = [];
        foreach ($inputs as $input) {
            $payload[$input->getAttribute('name')] = $input->getAttribute('value');
        }
        $this->assertSame('DELETE', $payload['_method'] ?? null);
        $this->assertSame('1', $payload['confirmation'] ?? null);
        $this->post($action, $payload)->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('organization_worker_assignments', ['organization_id' => $organization->id, 'worker_connection_id' => $worker->id]);
    }

    public function test_assignment_cannot_be_removed_while_an_organization_environment_uses_the_worker(): void
    {
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $worker = WorkerConnection::create(['name' => 'Worker', 'url' => 'https://worker.example', 'token' => str_repeat('a', 32)]);
        $organization->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        $site = $organization->sites()->create(['application' => 'meros', 'title' => 'Site', 'slug' => 'site']);
        $environment = $site->environments()->create(['name' => 'development', 'worker_site_slug' => 'site', 'worker_connection_id' => $worker->id,
            'status' => 'provisioning', 'worker_claim_confirmed' => false]);
        $this->withSession(['auth.password_confirmed_at' => time()])->get("/organizations/{$organization->id}/workers")->assertOk()
            ->assertSee('Sites or unfinished site operations still use this worker.')
            ->assertSee('disabled aria-label="Remove worker assignment"', false)
            ->assertDontSee(route('organizations.workers.destroy', [$organization, $worker->id]));
        $this->withSession(['auth.password_confirmed_at' => time()])
            ->delete("/organizations/{$organization->id}/workers/{$worker->id}", ['confirmation' => '1'])->assertSessionHasErrors('worker_connection_id');
        $environment->update(['status' => 'ready', 'worker_claim_confirmed' => true, 'worker_deletion_pending' => true]);
        $this->delete("/organizations/{$organization->id}/workers/{$worker->id}", ['confirmation' => '1'])->assertSessionHasErrors('worker_connection_id');
        $this->delete("/workers/{$worker->id}")->assertSessionHasErrors('worker');
        $this->assertDatabaseHas('organization_worker_assignments', ['organization_id' => $organization->id, 'worker_connection_id' => $worker->id]);
    }

    public function test_worker_assignment_is_blocked_by_organization_recovery_source_and_destination_only(): void
    {
        $organization = Organization::create(['name' => 'Example', 'slug' => 'example']);
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $source = WorkerConnection::create(['name' => 'Source', 'url' => 'https://source.example', 'token' => str_repeat('a', 32)]);
        $destination = WorkerConnection::create(['name' => 'Destination', 'url' => 'https://destination.example', 'token' => str_repeat('b', 32)]);
        foreach ([$source, $destination] as $worker) {
            $organization->workerAssignments()->create(['worker_connection_id' => $worker->id]);
            $other->workerAssignments()->create(['worker_connection_id' => $worker->id]);
        }
        $site = $organization->sites()->create(['application' => 'meros', 'title' => 'Site', 'slug' => 'site']);
        $recovery = SiteRecovery::create(['site_id' => $site->id, 'kind' => 'migration', 'state' => 'unknown',
            'destination_worker_id' => $destination->id, 'environments' => [['worker_id' => $source->id]], 'routing' => []]);
        $this->withSession(['auth.password_confirmed_at' => time()]);
        foreach ([$source, $destination] as $worker) {
            $this->delete("/organizations/{$organization->id}/workers/{$worker->id}", ['confirmation' => '1'])->assertSessionHasErrors('worker_connection_id');
            $this->delete("/organizations/{$other->id}/workers/{$worker->id}", ['confirmation' => '1'])->assertSessionHasNoErrors();
        }
        $this->get("/organizations/{$organization->id}/workers")->assertSee('Sites or unfinished site operations still use this worker.');
        $recovery->update(['state' => 'ready']);
        $this->delete("/organizations/{$organization->id}/workers/{$source->id}", ['confirmation' => '1'])->assertSessionHasNoErrors();
    }

    public function test_worker_assignment_removal_is_scoped_to_its_organization(): void
    {
        $first = Organization::create(['name' => 'First', 'slug' => 'first']);
        $second = Organization::create(['name' => 'Second', 'slug' => 'second']);
        $worker = WorkerConnection::create(['id' => 999, 'name' => 'Assigned worker', 'url' => 'https://worker.example', 'token' => str_repeat('a', 32)]);
        $first->workerAssignments()->create(['worker_connection_id' => $worker->id]);

        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->post("/organizations/{$second->id}/workers", ['worker_connection_id' => 999999])->assertNotFound();
        $this->delete("/organizations/{$second->id}/workers/{$worker->id}")->assertNotFound();
        $this->get("/organizations/{$first->id}/workers")->assertOk()->assertSee('Assigned worker');
        $this->delete("/organizations/{$first->id}/workers/{$worker->id}", ['confirmation' => '1'])->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('organization_worker_assignments', ['organization_id' => $first->id, 'worker_connection_id' => $worker->id]);
    }
}
