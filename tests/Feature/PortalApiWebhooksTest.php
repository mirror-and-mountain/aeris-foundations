<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use MM\Aeris\Api\Jobs\DeliverWebhook;
use MM\Aeris\Api\Models\ApiToken;
use MM\Aeris\Api\Models\WebhookDelivery;
use MM\Aeris\Api\Models\WebhookEndpoint;
use MM\Aeris\Api\Models\WebhookEvent;
use MM\Aeris\Api\Services\WebhookDeliveries;
use MM\Aeris\Api\Services\WebhookDestination;
use MM\Aeris\Organizations\Models\Organization;
use RuntimeException;
use Tests\TestCase;

class PortalApiWebhooksTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Keep callbacks and queue attempts isolated from running services.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.aeris_worker.local_portal_enabled' => true,
            'aeris.webhook_queue_connection' => 'database', 'queue.connections.database.retry_after' => 90]);
        Http::preventStrayRequests();
        Queue::fake();
    }

    public function test_subscriptions_are_independent_scoped_and_never_implicitly_grant_site_read_access(): void
    {
        $owner = Organization::create(['name' => 'Owner', 'slug' => 'owner']);
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $key = ApiToken::issue('Client', ['sites:read', 'webhooks:write'], $owner->id);
        $this->withToken($key['secret']);
        $input = ['label' => 'Client callbacks', 'url' => 'https://1.1.1.1/callbacks',
            'events' => ['environment.provisioned', 'environment.stopped']];
        $created = $this->postJson('/api/v1/webhooks', $input)->assertCreated()->assertJsonMissingPath('data.signing_secret');
        $secret = $created->json('secret');
        $endpoint = WebhookEndpoint::sole();
        $this->assertSame($owner->id, $endpoint->organization_id);
        $this->assertNotSame($secret, $endpoint->getRawOriginal('signing_secret'));
        $this->getJson('/api/v1/webhooks')->assertOk()->assertDontSee($secret);
        $this->postJson('/api/v1/webhooks', $input + ['organization_id' => $other->id])->assertNotFound();
        $this->patchJson("/api/v1/webhooks/{$endpoint->id}", ['label' => 'Renamed', 'organization_id' => $other->id])
            ->assertOk()->assertJsonPath('data.organization_id', $owner->id);
        $newSecret = $this->postJson("/api/v1/webhooks/{$endpoint->id}/rotate", ['confirmation' => true])->assertOk()->json('secret');
        $this->assertNotSame($secret, $newSecret);
        $this->withToken(ApiToken::issue('Manage without site access', ['webhooks:write'], $owner->id)['secret']);
        $this->postJson('/api/v1/webhooks', $input)->assertForbidden();
        $this->patchJson("/api/v1/webhooks/{$endpoint->id}", ['url' => 'https://8.8.8.8/steal'])->assertForbidden();
        $this->postJson("/api/v1/webhooks/{$endpoint->id}/rotate", ['confirmation' => true])->assertForbidden();
        $this->withToken(ApiToken::issue('Other', ['webhooks:write', 'sites:read'], $other->id)['secret']);
        $this->getJson('/api/v1/webhooks')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/webhooks/{$endpoint->id}/deliveries")->assertNotFound();
        $this->deleteJson("/api/v1/webhooks/{$endpoint->id}", ['confirmation' => true])->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_outbox_is_atomic_and_fanout_does_not_cross_organisation_boundaries_or_report_observation_errors_as_failures(): void
    {
        $owner = Organization::create(['name' => 'Owner', 'slug' => 'owner']);
        $other = Organization::create(['name' => 'Other', 'slug' => 'other']);
        $owned = $this->endpoint($owner->id);
        $portal = $this->endpoint();
        $foreign = $this->endpoint($other->id);
        $site = $owner->sites()->create(['application' => 'meros', 'title' => 'Site', 'slug' => 'site']);
        $environment = $site->environments()->create(['name' => 'production', 'status' => 'provisioning',
            'worker_claim_confirmed' => true, 'port' => 18080, 'url' => 'https://site.example.com']);
        try {
            DB::transaction(function () use ($environment): void {
                $environment->update(['status' => 'ready']);
                $this->assertSame(1, WebhookEvent::count());
                throw new RuntimeException('Roll back the state change and event together.');
            });
        } catch (RuntimeException $exception) {
            $this->assertSame('Roll back the state change and event together.', $exception->getMessage());
        }
        $this->assertSame('provisioning', $environment->fresh()->status);
        $this->assertSame(0, WebhookEvent::count());
        $this->assertSame(0, WebhookDelivery::count());
        $environment = $environment->fresh();
        $environment->update(['status' => 'ready']);
        $event = WebhookEvent::sole();
        $this->assertSame('environment.provisioned', $event->type);
        $this->assertSame('https://site.example.com', $event->payload['data']['environment']['links']['site']);
        $this->assertSame([$owned->id, $portal->id], WebhookDelivery::orderBy('webhook_endpoint_id')->pluck('webhook_endpoint_id')->all());
        $this->assertDatabaseMissing('webhook_deliveries', ['webhook_endpoint_id' => $foreign->id]);
        $environment->update(['status_check_error' => 'An observation timed out.']);
        $this->assertSame(1, WebhookEvent::count());
        $environment->update(['worker_action_pending' => 'stop']);
        $environment->update(['worker_action_pending' => null, 'status' => 'stopped']);
        $this->assertSame(1, WebhookEvent::where('type', 'environment.stopped')->count());
        $environment->deleteOrFail();
        $deleted = WebhookEvent::where('type', 'environment.deleted')->sole()->payload['data']['environment'];
        $this->assertFalse($deleted['runtime_ready']);
        $this->assertNull($deleted['links']['site']);
    }

    public function test_http_failures_retry_with_stable_identifiers_and_current_secret_signing_exact_bytes(): void
    {
        $endpoint = $this->endpoint();
        $delivery = $this->delivery($endpoint);
        $bodies = [];
        Http::fake(function ($request) use (&$bodies, $delivery, $endpoint) {
            $signature = $request->header('X-Aeris-Signature')[0];
            preg_match('/\At=(\d+),v1=([a-f0-9]{64})\z/', $signature, $matches);
            $this->assertSame(hash_hmac('sha256', $matches[1].'.'.$request->body(), $endpoint->fresh()->signing_secret), $matches[2]);
            $this->assertSame($delivery->id, $request->header('X-Aeris-Delivery-Id')[0]);
            $bodies[] = $request->body();

            return Http::response('', count($bodies) === 1 ? 503 : 204);
        });
        $service = app(WebhookDeliveries::class);
        $this->assertSame(1, $service->dispatchDue());
        Queue::assertPushed(DeliverWebhook::class);
        $lease = $delivery->fresh()->lease;
        $service->deliver($delivery->id, $lease);
        $this->assertSame('pending', $delivery->fresh()->state);
        $this->assertSame(1, $delivery->fresh()->attempts);
        $service->deliver($delivery->id, $lease);
        Http::assertSentCount(1);
        $endpoint->forceFill(['signing_secret' => 'rotated-test-signing-secret'])->save();
        $this->travel(61)->seconds();
        $this->assertSame(1, $service->dispatchDue());
        $service->deliver($delivery->id, $delivery->fresh()->lease);
        $this->assertSame('delivered', $delivery->fresh()->state);
        $this->assertSame(2, $delivery->fresh()->attempts);
        $this->assertSame($bodies[0], $bodies[1]);
        $this->withToken(ApiToken::issue('Inspect', ['webhooks:read'])['secret']);
        $this->getJson("/api/v1/webhooks/{$endpoint->id}/deliveries")->assertOk()
            ->assertJsonPath('data.0.state', 'delivered')->assertJsonMissingPath('data.0.payload');
    }

    public function test_abandoned_leases_are_recovered_and_deleted_or_disabled_subscriptions_do_not_send(): void
    {
        $endpoint = $this->endpoint();
        $delivery = $this->delivery($endpoint);
        $service = app(WebhookDeliveries::class);
        $service->dispatchDue();
        $old = $delivery->fresh()->lease;
        $delivery->update(['leased_until' => now()->subSecond()]);
        $service->dispatchDue();
        $new = $delivery->fresh()->lease;
        $this->assertNotSame($old, $new);
        $service->deliver($delivery->id, $old);
        $endpoint->update(['enabled' => false]);
        $service->deliver($delivery->id, $new);
        $this->assertSame('cancelled', $delivery->fresh()->state);
        $this->withToken(ApiToken::issue('Retry', ['sites:read', 'webhooks:write'])['secret']);
        $this->postJson("/api/v1/webhooks/{$endpoint->id}/deliveries/{$delivery->id}/retry")->assertConflict();
        $endpoint->update(['enabled' => true]);
        $this->postJson("/api/v1/webhooks/{$endpoint->id}/deliveries/{$delivery->id}/retry")->assertAccepted();
        $pending = $delivery->fresh()->lease;
        $endpoint->deleteOrFail();
        $service->deliver($delivery->id, $pending);
        $this->assertModelMissing($delivery);
        Http::assertNothingSent();
    }

    public function test_destination_policy_blocks_rebinding_private_and_special_networks_and_pins_public_dns(): void
    {
        $destination = new class extends WebhookDestination
        {
            public array $ips = ['8.8.8.8'];

            protected function addresses(string $host): array
            {
                return $this->ips;
            }
        };
        $options = $destination->options('https://receiver.example/callback');
        $this->assertSame(['receiver.example:443:8.8.8.8'], $options['curl'][CURLOPT_RESOLVE]);
        $this->assertFalse($options['allow_redirects']);
        $this->assertSame('', $options['proxy']);
        foreach (['127.0.0.1', '10.0.0.1', '169.254.169.254', '100.64.0.1', '192.0.2.1', '198.51.100.1',
            '203.0.113.1', '::1', '::ffff:127.0.0.1', '64:ff9b::7f00:1', '2002:7f00:1::'] as $private) {
            $destination->ips = ['8.8.8.8', $private];
            try {
                $destination->options('https://receiver.example/callback');
                $this->fail('Unsafe DNS address was accepted: '.$private);
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('unsafe address', $exception->getMessage());
            }
        }
        config(['aeris.webhook_local_origins' => ['http://127.0.0.1:3000']]);
        $destination->options('http://127.0.0.1:3000/callback');
        foreach (['http://127.0.0.1:3001/callback', 'https://user:password@receiver.example/path',
            'https://receiver.example/path?secret=hidden', 'https://receiver.example/#fragment',
            'https://2130706433/path', 'https://0x7f000001/path', 'https://127.1/path', 'https://0177.0.0.1/path',
            'https://receiver.example./path'] as $invalid) {
            try {
                $destination->options($invalid);
                $this->fail('Unsafe URL was accepted.');
            } catch (RuntimeException $exception) {
                $this->assertNotSame('', $exception->getMessage());
            }
        }
        config(['aeris.access_mode' => 'hosted']);
        $this->expectException(RuntimeException::class);
        $destination->options('http://127.0.0.1:3000/callback');
    }

    public function test_retry_limit_also_applies_to_crashed_attempts_and_redirects_never_count_as_success(): void
    {
        $endpoint = $this->endpoint();
        $delivery = $this->delivery($endpoint);
        $delivery->update(['attempts' => 7]);
        Http::fake(['*' => Http::response('', 302, ['Location' => 'http://127.0.0.1/private'])]);
        $service = app(WebhookDeliveries::class);
        $this->assertSame(1, $service->dispatchDue());
        $service->deliver($delivery->id, $delivery->fresh()->lease);
        $this->assertSame('failed', $delivery->fresh()->state);
        $this->assertSame(8, $delivery->fresh()->attempts);
        $this->assertNull($delivery->fresh()->next_attempt_at);
        $this->assertSame(0, $service->dispatchDue());
        Http::assertSentCount(1);
        $delivery->update(['state' => 'pending', 'lease' => (string) Str::uuid(),
            'leased_until' => now()->subSecond(), 'next_attempt_at' => now()]);
        $this->assertSame(0, $service->dispatchDue());
        $this->assertSame('failed', $delivery->fresh()->state);
        Http::assertSentCount(1);
    }

    /**
     * Create an independent subscription without making HTTP requests.
     *
     * @param  string|null  $organizationId  Organization ULID, or null for portal-wide delivery.
     * @return WebhookEndpoint
     */
    private function endpoint(?string $organizationId = null): WebhookEndpoint
    {
        $endpoint = new WebhookEndpoint(['organization_id' => $organizationId, 'label' => 'Client',
            'url' => 'https://1.1.1.1/callback', 'events' => WebhookEndpoint::EVENTS, 'enabled' => true]);
        $endpoint->forceFill(['signing_secret' => 'test-only-signing-secret'])->saveOrFail();

        return $endpoint;
    }

    /**
     * Seed one immutable outbox entry for transport and recovery tests.
     *
     * @param  WebhookEndpoint  $endpoint  The owning subscription.
     * @return WebhookDelivery
     */
    private function delivery(WebhookEndpoint $endpoint): WebhookDelivery
    {
        $id = (string) Str::uuid();
        WebhookEvent::create(['id' => $id, 'organization_id' => $endpoint->organization_id,
            'type' => 'environment.provisioned', 'payload' => ['id' => $id, 'type' => 'environment.provisioned', 'data' => ['site_id' => 123]],
            'created_at' => now()]);

        return WebhookDelivery::create(['id' => (string) Str::uuid(), 'webhook_endpoint_id' => $endpoint->id,
            'webhook_event_id' => $id, 'state' => 'pending', 'next_attempt_at' => now()]);
    }
}
