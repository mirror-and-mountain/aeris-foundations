<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\PendingMail;
use Illuminate\Support\Facades\Mail;
use MM\Aeris\Mail\OrganizationInvitationMail;
use MM\Aeris\Models\OnboardingRequest;
use MM\Aeris\Models\Organization;
use MM\Aeris\Models\User;
use MM\Aeris\Models\WorkerConnection;
use Mockery;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class OnboardingApiTest extends TestCase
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
            'aeris.onboarding_api_enabled' => true,
            'aeris.onboarding_api_token' => str_repeat('x', 32),
            'mail.default' => 'smtp',
        ]);
    }

    public function test_onboarding_creates_one_organization_assignment_and_owner_invitation(): void
    {
        Mail::fake();
        $worker = WorkerConnection::create(['name' => 'Shared', 'url' => 'https://worker.example', 'token' => str_repeat('w', 32)]);
        $data = $this->input() + ['worker_connection_id' => $worker->id, 'domain_limit' => 3, 'site_limit' => 2];
        $response = $this->headers()->postJson('/api/onboarding/organizations', $data)->assertCreated();
        $organization = Organization::where('slug', 'example')->firstOrFail();
        $response->assertExactJson(['organization_id' => $organization->id, 'state' => 'sent']);
        $this->headers()->getJson('/api/onboarding/organizations/status')->assertOk()
            ->assertExactJson(['organization_id' => $organization->id, 'delivery_state' => 'sent', 'invitation_state' => 'pending'])
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame(3, $organization->domain_limit);
        $this->assertSame(2, $organization->site_limit);
        $this->assertDatabaseHas('organization_worker_assignments', ['organization_id' => $organization->id, 'worker_connection_id' => $worker->id]);
        $this->assertDatabaseHas('organization_invitations', ['organization_id' => $organization->id, 'email' => 'owner@example.test', 'role' => 'owner']);
        $this->assertDatabaseCount('users', 0);
        $this->headers()->postJson('/api/onboarding/organizations', $data)
            ->assertOk()->assertJson(['organization_id' => $organization->id, 'state' => 'sent']);
        $this->headers()->postJson('/api/onboarding/organizations', array_replace($data, ['name' => 'Different']))
            ->assertStatus(409);
        $this->assertDatabaseCount('organizations', 1);
        Mail::assertSent(OrganizationInvitationMail::class, 1);
        $token = null;
        Mail::assertSent(OrganizationInvitationMail::class, function (OrganizationInvitationMail $mail) use (&$token): bool {
            $token = parse_url($mail->invitationUrl, PHP_URL_FRAGMENT);

            return $mail->hasTo('owner@example.test');
        });
        $this->assertIsString($token);
        $this->post('/user/invitation', [
            'token' => $token, 'name' => 'Owner', 'password' => 'a-strong-password', 'password_confirmation' => 'a-strong-password',
        ])->assertRedirect('/login');
        $owner = User::where('email', 'owner@example.test')->firstOrFail();
        $this->assertSame('owner', $owner->organizations()->firstOrFail()->pivot->role->value);
        $this->headers()->postJson('/api/onboarding/organizations', $data)->assertOk()->assertJsonPath('state', 'sent');
        $this->headers()->getJson('/api/onboarding/organizations/status')
            ->assertOk()->assertJsonPath('invitation_state', 'accepted');
    }

    public function test_api_is_feature_gated_authenticated_local_only_and_requires_a_key(): void
    {
        Mail::fake();
        $this->postJson('/api/onboarding/organizations', $this->input())->assertUnauthorized();
        $this->withToken(str_repeat('x', 32))->postJson('/api/onboarding/organizations', $this->input())->assertUnprocessable();
        $this->headers()->withServerVariables(['REMOTE_ADDR' => '192.0.2.1'])
            ->postJson('/api/onboarding/organizations', $this->input())->assertForbidden();
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);
        config(['aeris.onboarding_api_enabled' => false]);
        $this->headers()->postJson('/api/onboarding/organizations', $this->input())->assertNotFound();
        config(['aeris.onboarding_api_enabled' => true, 'aeris.users_enabled' => false]);
        $this->headers()->postJson('/api/onboarding/organizations', $this->input())->assertNotFound();
        $this->assertDatabaseCount('organizations', 0);
        Mail::assertNothingSent();
    }

    public function test_null_site_limit_is_compatible_with_older_onboarding_payloads(): void
    {
        Mail::fake();
        $this->headers()->postJson('/api/onboarding/organizations', $this->input())->assertCreated();
        $this->headers()->postJson('/api/onboarding/organizations', $this->input() + ['site_limit' => null])->assertOk();
        $this->headers()->postJson('/api/onboarding/organizations', $this->input() + ['site_limit' => 1])->assertStatus(409);
        Mail::assertSent(OrganizationInvitationMail::class, 1);
    }

    public function test_api_accepts_a_bearer_request_without_disabling_csrf_for_other_routes(): void
    {
        config(['mail.default' => 'log']);
        $environment = app()->environment();
        app()->instance('env', 'local');
        try {
            $this->headers()->postJson('/api/onboarding/organizations', $this->input())
                ->assertUnprocessable()->assertJsonValidationErrors('owner_email');
            $this->postJson('/management/login', [])->assertStatus(419);
        } finally {
            app()->instance('env', $environment);
        }
    }

    public function test_invalid_bearer_tokens_are_rate_limited(): void
    {
        for ($attempt = 0; $attempt < 30; $attempt++) {
            $this->withToken('invalid')->getJson('/api/onboarding/organizations/status')->assertUnauthorized();
        }
        $this->withToken('invalid')->getJson('/api/onboarding/organizations/status')->assertTooManyRequests();
    }

    public function test_completion_does_not_overwrite_a_review_during_delivery(): void
    {
        $pending = Mockery::mock(PendingMail::class);
        $pending->shouldReceive('send')->once()->andReturnUsing(function (): void {
            OnboardingRequest::query()->update(['state' => 'reviewed']);
        });
        Mail::shouldReceive('to')->once()->andReturn($pending);
        $this->headers()->postJson('/api/onboarding/organizations', $this->input())->assertStatus(409);
        $this->assertSame('reviewed', OnboardingRequest::firstOrFail()->state);
        $this->headers()->postJson('/api/onboarding/organizations', $this->input())
            ->assertOk()->assertJsonPath('state', 'delivery_reviewed');
    }

    public function test_uncertain_delivery_is_not_retried_and_requires_operator_review(): void
    {
        Mail::shouldReceive('to')->once()->andThrow(new TransportException('test transport error'));
        $this->headers()->postJson('/api/onboarding/organizations', $this->input())
            ->assertStatus(503)->assertJsonPath('state', 'delivery_unconfirmed');
        $organization = Organization::where('slug', 'example')->firstOrFail();
        $record = OnboardingRequest::firstOrFail();
        $this->headers()->postJson('/api/onboarding/organizations', $this->input())->assertOk()->assertJsonPath('state', 'delivery_unconfirmed');
        $this->signInManager();
        $this->post("/management/organizations/{$organization->id}/onboarding/{$record->id}/review", ['confirmation' => 'example', 'inspected' => 1])
            ->assertRedirect('/management/confirm-password');
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->delete("/management/organizations/{$organization->id}", ['confirmation' => 'example'])->assertSessionHasErrors('organization');
        $this->post("/management/organizations/{$organization->id}/onboarding/{$record->id}/review", ['confirmation' => 'example', 'inspected' => 1])->assertRedirect();
        $this->headers()->postJson('/api/onboarding/organizations', $this->input())->assertOk()->assertJsonPath('state', 'delivery_reviewed');
        $this->assertDatabaseCount('organization_invitations', 1);
    }

    public function test_replay_does_not_recreate_deleted_or_revoked_resources(): void
    {
        Mail::fake();
        $this->headers()->postJson('/api/onboarding/organizations', $this->input())->assertCreated();
        $organization = Organization::where('slug', 'example')->firstOrFail();
        $organization->invitations()->delete();
        $this->headers()->getJson('/api/onboarding/organizations/status')
            ->assertOk()->assertJsonPath('invitation_state', 'revoked');
        $this->headers()->postJson('/api/onboarding/organizations', $this->input())
            ->assertOk()->assertJsonPath('state', 'invitation_revoked');
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()])
            ->delete("/management/organizations/{$organization->id}", ['confirmation' => 'example'])->assertRedirect();
        $this->headers()->postJson('/api/onboarding/organizations', $this->input())->assertStatus(409);
        $this->headers()->getJson('/api/onboarding/organizations/status')->assertStatus(409);
        $this->assertDatabaseCount('organizations', 0);
        Mail::assertSent(OrganizationInvitationMail::class, 1);
    }

    public function test_status_requires_authentication_and_identifies_expired_invitations(): void
    {
        Mail::fake();
        $this->getJson('/api/onboarding/organizations/status')->assertUnauthorized();
        $this->headers()->getJson('/api/onboarding/organizations/status')->assertNotFound();
        $this->headers()->postJson('/api/onboarding/organizations', $this->input())->assertCreated();
        $invitation = OnboardingRequest::firstOrFail()->invitation;
        $invitation->forceFill(['expires_at' => now()->subSecond()])->saveOrFail();
        $this->headers()->getJson('/api/onboarding/organizations/status')
            ->assertOk()->assertJsonPath('invitation_state', 'expired');
        $this->withHeader('Idempotency-Key', 'other')->getJson('/api/onboarding/organizations/status')->assertNotFound();
        Mail::assertSent(OrganizationInvitationMail::class, 1);
    }

    public function test_missing_worker_or_mail_transport_does_not_create_an_organization(): void
    {
        Mail::fake();
        config(['mail.default' => 'log']);
        $this->headers()->postJson('/api/onboarding/organizations', $this->input())->assertUnprocessable();
        config(['mail.default' => 'smtp']);
        $this->headers()->postJson('/api/onboarding/organizations', $this->input() + ['worker_connection_id' => 999])
            ->assertNotFound();
        $this->assertDatabaseCount('organizations', 0);
        $this->assertDatabaseCount('onboarding_requests', 0);
        Mail::assertNothingSent();
    }

    public function test_conflicting_slug_does_not_create_an_onboarding_record(): void
    {
        Mail::fake();
        Organization::create(['name' => 'Existing', 'slug' => 'example']);
        $this->headers()->postJson('/api/onboarding/organizations', $this->input())
            ->assertUnprocessable()->assertJsonValidationErrors('slug');
        $this->assertDatabaseCount('organizations', 1);
        $this->assertDatabaseCount('onboarding_requests', 0);
        Mail::assertNothingSent();
    }

    private function headers(): self
    {
        return $this->withToken(str_repeat('x', 32))->withHeader('Idempotency-Key', 'purchase-123');
    }

    private function input(): array
    {
        return ['name' => 'Example', 'slug' => 'example', 'owner_email' => 'owner@example.test'];
    }
}
