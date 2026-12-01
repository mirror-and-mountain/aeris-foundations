<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use MM\Aeris\Enums\OrganizationRole;
use MM\Aeris\Models\Organization;
use MM\Aeris\Models\User;
use Tests\TestCase;

class OrganizationDomainTest extends TestCase
{
    use RefreshDatabase;

    public function test_users_can_have_roles_in_multiple_organizations_with_separate_site_environments(): void
    {
        $user = User::factory()->create();
        $first = Organization::create(['name' => 'First', 'slug' => 'first']);
        $second = Organization::create(['name' => 'Second', 'slug' => 'second']);
        $first->users()->attach($user, ['role' => OrganizationRole::Owner->value]);
        $second->users()->attach($user, ['role' => OrganizationRole::Viewer->value]);

        $memberships = $user->organizations()->orderBy('organizations.id')->get();
        $this->assertSame(OrganizationRole::Owner, $memberships[0]->pivot->role);
        $this->assertSame(OrganizationRole::Viewer, $memberships[1]->pivot->role);

        $site = $first->sites()->create(['slug' => 'example', 'title' => 'Example']);
        $site->environments()->create(['name' => 'development', 'worker_site_slug' => 'example', 'status' => 'ready']);
        $site->environments()->create(['name' => 'staging', 'status' => 'provisioning']);
        $this->assertSame($first->id, $site->organization->id);
        $this->assertCount(2, $site->environments);
        $this->assertSame('ready', $site->developmentEnvironment->status);
        $this->assertCount(0, $second->sites);
    }
}
