<?php

namespace MM\Aeris\Api\Services;

use Closure;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use MM\Aeris\Api\Models\WebhookDelivery;
use MM\Aeris\Api\Models\WebhookEndpoint;
use MM\Aeris\Api\Models\WebhookEvent;
use MM\Aeris\Api\Support\ApiResources;
use MM\Aeris\CustomerPortal\Models\PortalMembership;
use MM\Aeris\CustomerPortal\Models\PortalUser;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Support\Models;
use RuntimeException;

class WebhookEvents
{
    private const ORGANIZATION_FIELDS = ['name', 'slug', 'site_limit', 'domain_limit', 'billing_name', 'billing_email',
        'billing_address_line1', 'billing_address_line2', 'billing_city', 'billing_postal_code', 'billing_state', 'billing_country'];

    /**
     * Deleted organisation users serialized before their site assignments cascade away.
     *
     * @var array<string, array<int, array<string, mixed>>>
     */
    private static array $deleting = [];

    /**
     * Recently recorded payload hashes, so one transaction touching related records sends one event.
     *
     * @var array<string, string>
     */
    private static array $recent = [];

    /**
     * Observe organisation and organisation user changes from every entry point: UI, customer portal and API.
     *
     * @return void
     */
    public static function observe(): void
    {
        $organization = Models::organization();
        $organization::created(fn (Organization $record) => app(self::class)->queue('organization.created',
            fn () => ($fresh = Models::organization()::find($record->id)) ? ApiResources::organization($fresh) : null));
        $organization::updated(function (Organization $record): void {
            if ($record->wasChanged(self::ORGANIZATION_FIELDS)) {
                app(self::class)->queue('organization.updated',
                    fn () => ($fresh = Models::organization()::find($record->id)) ? ApiResources::organization($fresh) : null);
            }
        });
        $organization::deleting(fn (Organization $record) => self::stash('organization:'.$record->id,
            PortalMembership::query()->with('user')->where('organization_id', $record->id)->get()));
        $organization::deleted(function (Organization $record): void {
            self::release('organization:'.$record->id);
            app(self::class)->queue('organization.deleted', ApiResources::organization($record));
        });

        PortalMembership::created(fn (PortalMembership $membership) => app(self::class)->queue('organization_user.created',
            fn () => self::member($membership->id)));
        PortalMembership::updated(fn (PortalMembership $membership) => app(self::class)->queue('organization_user.updated',
            fn () => self::member($membership->id)));
        PortalMembership::deleting(fn (PortalMembership $membership) => self::stash('membership:'.$membership->id, collect([$membership])));
        PortalMembership::deleted(fn (PortalMembership $membership) => self::release('membership:'.$membership->id));

        PortalUser::updated(function (PortalUser $user): void {
            if ($user->wasChanged(['name', 'email', 'email_verified_at'])) {
                foreach (PortalMembership::query()->where('portal_user_id', $user->id)->pluck('id') as $id) {
                    app(self::class)->queue('organization_user.updated', fn () => self::member($id));
                }
            }
        });
        PortalUser::deleting(fn (PortalUser $user) => self::stash('customer:'.$user->id,
            PortalMembership::query()->where('portal_user_id', $user->id)->get()->each->setRelation('user', $user)));
        PortalUser::deleted(fn (PortalUser $user) => self::release('customer:'.$user->id));
    }

    /**
     * Record an event after the surrounding transaction commits; rolled-back changes send nothing.
     *
     * @param  string  $type  One of WebhookEndpoint::EVENTS.
     * @param  array<string, mixed>|Closure(): (array<string, mixed>|null)  $object  The API resource, or a resolver run after commit.
     * @return void
     */
    public function queue(string $type, array|Closure $object): void
    {
        DB::afterCommit(function () use ($type, $object): void {
            $data = $object instanceof Closure ? $object() : $object;
            if ($data !== null) {
                $this->record($type, $data);
            }
        });
    }

    /**
     * Store one event and a pending delivery for each enabled endpoint subscribed to it.
     *
     * @param  string  $type  One of WebhookEndpoint::EVENTS.
     * @param  array<string, mixed>  $object  The API resource.
     * @return WebhookEvent|null The event, or null when no endpoint subscribes to it.
     */
    public function record(string $type, array $object): ?WebhookEvent
    {
        $key = $type.':'.($object['organization_id'] ?? '').':'.($object['id'] ?? '');
        $hash = hash('sha256', (string) json_encode($object));
        if ((self::$recent[$key] ?? null) === $hash) {
            return null;
        }
        unset(self::$recent[$key]);
        self::$recent[$key] = $hash;
        if (count(self::$recent) > 200) {
            array_shift(self::$recent);
        }
        $endpoints = WebhookEndpoint::query()->where('enabled', true)->whereJsonContains('events', $type)->get();
        if ($endpoints->isEmpty()) {
            return null;
        }
        $event = DB::transaction(function () use ($type, $object, $endpoints): WebhookEvent {
            $id = (string) Str::uuid();
            $event = WebhookEvent::create(['id' => $id, 'type' => $type, 'created_at' => now(), 'payload' => [
                'id' => $id, 'object' => 'event', 'type' => $type, 'api_version' => '1',
                'created_at' => now()->toIso8601String(), 'data' => ['object' => $object],
            ]]);
            foreach ($endpoints as $endpoint) {
                WebhookDelivery::create(['id' => (string) Str::uuid(), 'webhook_endpoint_id' => $endpoint->id,
                    'webhook_event_id' => $event->id, 'state' => 'pending', 'next_attempt_at' => now()]);
            }

            return $event;
        });
        try {
            app(WebhookDeliveries::class)->dispatchDue();
        } catch (Exception $exception) {
            report(new RuntimeException('Webhook events were saved but could not be queued ('.class_basename($exception).'). The webhook scheduler will retry dispatch.'));
        }

        return $event;
    }

    /**
     * Serialize a stored membership, or null when it no longer exists.
     *
     * @param  int  $id  Membership identifier.
     * @return array<string, mixed>|null
     */
    private static function member(int $id): ?array
    {
        $membership = PortalMembership::query()->with('user')->find($id);

        return $membership === null ? null : ApiResources::organizationUser($membership);
    }

    /**
     * Serialize memberships about to be deleted, while their sites and account still exist.
     *
     * @param  string  $key  The deleting record.
     * @param  iterable<PortalMembership>  $memberships  Memberships removed with it.
     * @return void
     */
    private static function stash(string $key, iterable $memberships): void
    {
        self::$deleting[$key] = [];
        foreach ($memberships as $membership) {
            self::$deleting[$key][] = ApiResources::organizationUser($membership);
        }
    }

    /**
     * Queue deletion events once the deleting record is actually removed.
     *
     * @param  string  $key  The deleted record.
     * @return void
     */
    private static function release(string $key): void
    {
        foreach (self::$deleting[$key] ?? [] as $object) {
            app(self::class)->queue('organization_user.deleted', $object);
        }
        unset(self::$deleting[$key]);
    }
}
