<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use MM\Aeris\Organizations\Models\Organization;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class OrganizationUlidsTest extends TestCase
{
    use RefreshDatabase;
    use UsesPortalAuthentication;

    /**
     * Organizations and sites persist ULIDs and remain reachable through their management routes.
     *
     * @return void
     */
    public function test_organization_and_site_identifiers_are_persistent_ulids(): void
    {
        $this->setUpPortalAuthentication();
        config(['services.aeris_worker.local_portal_enabled' => true]);
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $organization = Organization::create(['name' => 'ULID organization', 'slug' => 'ulid-organization']);
        $site = $organization->sites()->create(['application' => 'meros', 'title' => 'ULID site', 'slug' => 'ulid-site']);
        $this->assertTrue(Str::isUlid($organization->id));
        $this->assertTrue(Str::isUlid($site->id));
        $this->assertSame($organization->id, $site->fresh()->organization_id);
        $this->assertSame($site->id, $site->fresh()->id);
        $this->get(route('organizations.show', $organization))->assertOk()->assertSee('ULID site');
        $this->get(route('organizations.sites.show', [$organization, $site]))->assertOk()->assertSee('ULID site');
    }
}
