<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use MM\Aeris\Api\Models\WebhookDelivery;
use MM\Aeris\Api\Models\WebhookEndpoint;
use MM\Aeris\Api\Models\WebhookEvent;
use MM\Aeris\CustomerPortal\Models\PortalUser;
use MM\Aeris\Organizations\Models\Organization;
use RuntimeException;
use Tests\Concerns\UsesPortalAuthentication;
use Tests\TestCase;

class WebhooksTest extends TestCase
{
    use RefreshDatabase;
    use UsesPortalAuthentication;

    /**
     * Run without remote calls.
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
     * Subscribed endpoints receive committed organisation and user events, including deletions.
     *
     * @return void
     */
    public function test_events_are_recorded_after_commit_for_subscribed_endpoints(): void
    {
        $all = $this->endpoint(WebhookEndpoint::EVENTS);
        $this->endpoint(['organization.created'], enabled: false);
        $usersOnly = $this->endpoint(['organization_user.created']);

        try {
            DB::transaction(function (): void {
                Organization::create(['name' => 'Rolled back', 'slug' => 'rolled-back']);
                throw new RuntimeException('rollback');
            });
        } catch (RuntimeException) {
        }
        $this->assertSame(0, WebhookEvent::query()->count());

        $organization = Organization::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $customer = PortalUser::create(['name' => 'Customer', 'email' => 'customer@example.test', 'password' => 'example-password']);
        $customer->memberships()->create(['organization_id' => $organization->id, 'role' => 'owner']);
        $organization->update(['name' => 'Alpha Ltd']);
        $organization->update(['site_limit' => $organization->site_limit]);
        $organization->delete();

        $this->assertSame([
            'organization.created', 'organization_user.created', 'organization.updated', 'organization_user.deleted', 'organization.deleted',
        ], WebhookEvent::query()->orderBy('created_at')->orderBy('id')->get()->sortBy(fn ($event) => array_search($event->type, [
            'organization.created', 'organization_user.created', 'organization.updated', 'organization_user.deleted', 'organization.deleted',
        ], true))->pluck('type')->values()->all());
        $created = WebhookEvent::query()->where('type', 'organization.created')->sole();
        $this->assertSame('event', $created->payload['object']);
        $this->assertSame($organization->id, $created->payload['data']['object']['id']);
        $deletedUser = WebhookEvent::query()->where('type', 'organization_user.deleted')->sole();
        $this->assertSame('customer@example.test', $deletedUser->payload['data']['object']['email']);
        $this->assertSame(5, WebhookDelivery::query()->where('webhook_endpoint_id', $all->id)->count());
        $this->assertSame(1, WebhookDelivery::query()->where('webhook_endpoint_id', $usersOnly->id)->count());
    }

    /**
     * Super admins create endpoints, reveal and roll the signing secret, and retry failed deliveries.
     *
     * @return void
     */
    public function test_settings_manage_endpoints_secrets_and_retries(): void
    {
        $this->requireManagementMfa(false);
        $this->signInManager();
        $this->withSession(['auth.password_confirmed_at' => time()]);

        $this->get(route('settings.webhooks'))->assertOk()->assertSee('No webhook endpoints');
        $this->post(route('settings.webhooks.store'), ['url' => 'http://93.184.216.34/hook', 'events' => ['organization.created']])
            ->assertSessionHasErrors('url');
        $this->post(route('settings.webhooks.store'), ['url' => 'https://93.184.216.34/hook', 'events' => ['site.created']])
            ->assertSessionHasErrors('events.0');
        $response = $this->post(route('settings.webhooks.store'), [
            'url' => 'https://93.184.216.34/hook', 'label' => 'CRM', 'events' => ['organization_user.created', 'organization.created'],
        ]);
        $endpoint = WebhookEndpoint::query()->sole();
        $response->assertRedirect(route('settings.webhooks.show', $endpoint->id));
        $this->assertSame(['organization.created', 'organization_user.created'], $endpoint->events);
        $this->assertMatchesRegularExpression('/\Aaeris_wh_[a-f0-9]{64}\z/', $endpoint->signing_secret);
        $this->get(route('settings.webhooks.show', $endpoint->id))->assertOk()->assertSee('CRM')->assertDontSee($endpoint->signing_secret);

        $this->postJson(route('settings.webhooks.secret', $endpoint->id))->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('secret', $endpoint->signing_secret);
        $this->post(route('settings.webhooks.roll', $endpoint->id))->assertSessionHasErrors('confirmation');
        $this->post(route('settings.webhooks.roll', $endpoint->id), ['confirmation' => '1'])->assertSessionHasNoErrors();
        $this->assertNotSame($endpoint->signing_secret, $endpoint->fresh()->signing_secret);

        $event = WebhookEvent::create(['id' => (string) Str::uuid(), 'type' => 'organization.created', 'payload' => [], 'created_at' => now()]);
        $failed = WebhookDelivery::create(['id' => (string) Str::uuid(), 'webhook_endpoint_id' => $endpoint->id,
            'webhook_event_id' => $event->id, 'state' => 'failed', 'attempts' => 8, 'error' => 'Timed out']);
        $other = WebhookEvent::create(['id' => (string) Str::uuid(), 'type' => 'organization.created', 'payload' => [], 'created_at' => now()]);
        $delivered = WebhookDelivery::create(['id' => (string) Str::uuid(), 'webhook_endpoint_id' => $endpoint->id,
            'webhook_event_id' => $other->id, 'state' => 'delivered', 'attempts' => 1]);
        $this->get(route('settings.webhooks.show', $endpoint->id))->assertOk()->assertSee('Timed out')
            ->assertSee(route('settings.webhooks.retry', [$endpoint->id, $failed->id]));
        $this->post(route('settings.webhooks.retry', [$endpoint->id, $delivered->id]))->assertSessionHasErrors('delivery');
        $this->post(route('settings.webhooks.retry', [$endpoint->id, $failed->id]))->assertSessionHasNoErrors();
        $this->assertSame(['pending', 0, null], [$failed->fresh()->state, $failed->fresh()->attempts, $failed->fresh()->error]);

        $this->patch(route('settings.webhooks.update', $endpoint->id), ['enabled' => '0'])->assertSessionHasNoErrors();
        $this->assertFalse($endpoint->fresh()->enabled);
        $this->post(route('settings.webhooks.retry', [$endpoint->id, $delivered->id]))->assertSessionHasErrors('delivery');
        $this->delete(route('settings.webhooks.destroy', $endpoint->id), ['confirmation' => '1'])->assertRedirect(route('settings.webhooks'));
        $this->assertSame(0, WebhookEndpoint::query()->count());
    }

    /**
     * Create an endpoint.
     *
     * @param  array<string>  $events  Subscribed events.
     * @param  bool  $enabled  Whether it receives events.
     * @return WebhookEndpoint
     */
    private function endpoint(array $events, bool $enabled = true): WebhookEndpoint
    {
        $endpoint = new WebhookEndpoint(['label' => '', 'url' => 'https://93.184.216.34/hook', 'events' => $events, 'enabled' => $enabled]);
        $endpoint->forceFill(['signing_secret' => 'aeris_wh_'.str_repeat('a', 64)])->saveOrFail();

        return $endpoint;
    }
}
