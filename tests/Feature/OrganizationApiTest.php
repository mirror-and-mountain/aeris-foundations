<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use MM\Aeris\Api\Models\ApiToken;
use MM\Aeris\CustomerPortal\Models\PortalInvitation;
use MM\Aeris\CustomerPortal\Models\PortalUser;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Portal\Models\PortalSetting;
use Tests\TestCase;

class OrganizationApiTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Run the API without remote calls.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.aeris_worker.local_portal_enabled' => true]);
        Http::preventStrayRequests();
    }

    /**
     * Read tokens can list and show organisations; writes need write access.
     *
     * @return void
     */
    public function test_organizations_are_read_created_and_partially_updated_with_matching_abilities(): void
    {
        $organization = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $read = $this->token(['organizations:read']);
        $write = $this->token(['organizations:write']);

        $this->getJson('/api/v1/organizations')->assertUnauthorized();
        $this->withToken($read)->getJson('/api/v1/organizations')->assertOk()
            ->assertJsonPath('object', 'list')->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $organization->id);
        $this->withToken($read)->getJson('/api/v1/organizations/'.$organization->id)->assertOk()->assertJsonPath('slug', 'alpha');
        $this->withToken($read)->postJson('/api/v1/organizations', ['name' => 'Beta', 'slug' => 'beta'])->assertForbidden();
        $this->withToken($this->token(['users:write']))->getJson('/api/v1/organizations')->assertForbidden();

        $created = $this->withToken($write)->postJson('/api/v1/organizations', [
            'name' => 'Beta', 'slug' => 'beta', 'billing' => ['email' => 'billing@beta.test', 'address' => ['country' => 'GB']],
        ])->assertCreated()->assertJsonPath('object', 'organization')
            ->assertJsonPath('billing.email', 'billing@beta.test')->assertJsonPath('billing.address.country', 'GB');
        $this->withToken($write)->postJson('/api/v1/organizations', ['name' => 'Copy', 'slug' => 'beta'])
            ->assertUnprocessable()->assertJsonValidationErrors('slug');

        $this->withToken($write)->patchJson('/api/v1/organizations/'.$created->json('id'), ['name' => 'Beta Ltd'])
            ->assertOk()->assertJsonPath('name', 'Beta Ltd')->assertJsonPath('slug', 'beta')
            ->assertJsonPath('billing.email', 'billing@beta.test');
        $this->withToken($write)->getJson('/api/v1/organizations/01ARZ3NDEKTSV4RRFFQ69G5FAV')->assertNotFound();
        $this->withToken($write)->getJson('/api/v1/sites')->assertNotFound();
    }

    /**
     * Users are added by invitation, created directly, or attached when the account exists.
     *
     * @return void
     */
    public function test_organization_users_are_invited_created_attached_and_updated(): void
    {
        Mail::fake();
        $organization = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $token = $this->token(['users:write']);
        $base = '/api/v1/organizations/'.$organization->id.'/users';

        $this->withToken($token)->getJson($base)->assertNotFound();
        PortalSetting::current()->forceFill(['customer_portals_enabled' => true])->saveOrFail();

        $this->withToken($token)->postJson($base, ['email' => 'Invitee@Example.test', 'role' => 'owner'])
            ->assertStatus(202)->assertJsonPath('object', 'organization_user_invitation')->assertJsonPath('email', 'invitee@example.test');
        $this->assertTrue(PortalInvitation::query()->where('email', 'invitee@example.test')->exists());

        $this->withToken($token)->postJson($base, ['email' => 'direct@example.test', 'role' => 'reader', 'send_invitation' => false])
            ->assertUnprocessable()->assertJsonValidationErrors('name');
        $direct = $this->withToken($token)->postJson($base, [
            'email' => 'direct@example.test', 'role' => 'reader', 'send_invitation' => false, 'name' => 'Direct',
        ])->assertCreated()->assertJsonPath('object', 'organization_user')->assertJsonPath('role', 'reader');

        $existing = PortalUser::create(['name' => 'Existing', 'email' => 'existing@example.test', 'password' => 'example-password']);
        $this->withToken($token)->postJson($base, ['email' => 'existing@example.test', 'role' => 'owner'])
            ->assertCreated()->assertJsonPath('id', $existing->id);
        $this->withToken($token)->postJson($base, ['email' => 'existing@example.test', 'role' => 'owner'])
            ->assertUnprocessable()->assertJsonValidationErrors('email');

        $this->withToken($token)->patchJson($base.'/'.$direct->json('id'), ['name' => 'Renamed', 'role' => 'owner'])
            ->assertOk()->assertJsonPath('name', 'Renamed')->assertJsonPath('role', 'owner')->assertJsonPath('email', 'direct@example.test');
        $this->withToken($token)->getJson($base)->assertOk()->assertJsonPath('total', 2);
        $this->withToken($this->token(['users:read']))->patchJson($base.'/'.$existing->id, ['role' => 'reader'])->assertForbidden();
    }

    /**
     * Issue a token secret.
     *
     * @param  array<string>  $abilities  Granted abilities.
     * @return string
     */
    private function token(array $abilities): string
    {
        return ApiToken::issue('Test', $abilities)['secret'];
    }
}
