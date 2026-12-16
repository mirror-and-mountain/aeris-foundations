<?php

namespace MM\Aeris\CustomerPortal\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use MM\Aeris\CustomerPortal\Exceptions\InvalidStripeEvent;
use MM\Aeris\CustomerPortal\Models\PortalBillingAccount;
use MM\Aeris\CustomerPortal\Models\PortalStripeEvent;
use MM\Aeris\CustomerPortal\Models\PortalUser;
use MM\Aeris\Organizations\Services\BillingContact;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\Models;
use RuntimeException;
use Throwable;

class StripeCustomerForOrganization
{
    /**
     * Synchronize a saved contact and return the user-facing result.
     *
     * @param  string  $organizationId  Organisation whose contact changed.
     * @return string Synchronization status message.
     */
    public function syncContactMessage(string $organizationId): string
    {
        try {
            $result = $this->syncContact($organizationId);
        } catch (Throwable $exception) {
            report($exception);

            return Copy::text('messages.organizations.billing-contact-sync-failed');
        }

        return Copy::text('messages.organizations.billing-contact-'.match ($result) {
            'synced' => 'synced', 'shared' => 'shared', default => 'saved',
        });
    }

    /**
     * Resolve an organisation's own Stripe customer, creating it from the billing contact when missing.
     *
     * @param  string  $organizationId  Organisation that owns the billing account.
     * @param  PortalUser  $actor  Verified owner performing the billing action.
     * @return PortalBillingAccount Organisation's billing account.
     */
    public function resolve(string $organizationId, PortalUser $actor): PortalBillingAccount
    {
        $account = DB::transaction(function () use ($organizationId, $actor): PortalBillingAccount {
            $user = PortalUser::whereKey($actor->id)->lockForUpdate()->firstOrFail();
            if ($user->email_verified_at === null) {
                throw new RuntimeException('A verified customer email is required for Stripe billing.');
            }
            $organization = Models::organization()::whereKey($organizationId)->lockForUpdate()->firstOrFail();
            $account = PortalBillingAccount::where('organization_id', $organizationId)->lockForUpdate()->first();
            if ($account) {
                return $account;
            }
            $contact = app(BillingContact::class);
            if (! $contact->complete($organization)) {
                $organization->forceFill([
                    'billing_name' => $organization->billing_name ?: mb_substr($user->name, 0, 100),
                    'billing_email' => $organization->billing_email ?: mb_strtolower($user->email),
                    'billing_contact_updated_at' => now(),
                ])->save();
            }
            $details = $contact->stripeFields($organization);
            if (mb_strlen($organization->name) <= 150) {
                $details['business_name'] = $organization->name;
            } else {
                $details['description'] = 'Organization: '.mb_substr($organization->name, 0, 240);
            }
            $key = 'aeris-organization-customer-'.substr(hash_hmac('sha256',
                $organization->getKey().':'.json_encode($details), config('app.key')), 0, 32);
            $result = app(Stripe::class)->request('POST', '/customers', $details, $key);
            if (! is_string($result['id'] ?? null) || ! preg_match('/\Acus_[A-Za-z0-9]+\z/', $result['id'])) {
                throw new RuntimeException('Stripe returned an invalid customer.');
            }
            $organization->forceFill(['billing_contact_synced_at' => now()])->save();

            return PortalBillingAccount::create([
                'organization_id' => $organizationId, 'stripe_customer_id' => $result['id'],
            ]);
        });
        if ($this->pending($organizationId)) {
            try {
                $this->syncContact($organizationId);
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $account;
    }

    /**
     * Push the organisation's billing contact to its own Stripe customer.
     *
     * @param  string  $organizationId  Organisation whose contact changed.
     * @return string synced, no_customer or shared.
     */
    public function syncContact(string $organizationId): string
    {
        $organization = Models::organization()::findOrFail($organizationId);
        $account = PortalBillingAccount::where('organization_id', $organizationId)->first();
        if ($account === null) {
            return 'no_customer';
        }
        if ($this->shared($account)) {
            return 'shared';
        }
        $result = app(Stripe::class)->request('POST', '/customers/'.$account->stripe_customer_id,
            app(BillingContact::class)->stripeFields($organization, true));
        if (($result['id'] ?? null) !== $account->stripe_customer_id) {
            throw new RuntimeException('Stripe returned a different customer.');
        }
        Models::organization()::whereKey($organizationId)
            ->where(fn ($query) => $query->whereNull('billing_contact_updated_at')
                ->orWhere('billing_contact_updated_at', '<=', $organization->billing_contact_updated_at ?? now()))
            ->update(['billing_contact_synced_at' => now()]);

        return 'synced';
    }

    /**
     * Copy billing contact changes made in Stripe back to the single organisation that owns the customer.
     *
     * @param  array<string, mixed>  $event  Verified Stripe event.
     * @param  array<string, mixed>  $object  Stripe customer object.
     * @param  Stripe  $stripe  Stripe credential context.
     * @return void
     */
    public function applyStripeUpdate(array $event, array $object, Stripe $stripe): void
    {
        $customerId = $object['id'] ?? null;
        if (! is_string($customerId) || ! preg_match('/\Acus_[A-Za-z0-9]+\z/', $customerId)) {
            throw new InvalidStripeEvent('Invalid Stripe customer event.');
        }
        if ($event['livemode'] !== str_starts_with($stripe->credentials(false)['secret_key'], 'sk_live_')) {
            throw new InvalidStripeEvent('Stripe customer event mode mismatch.');
        }
        $accounts = PortalBillingAccount::where('stripe_customer_id', $customerId)->get();
        if ($accounts->count() !== 1) {
            return;
        }
        DB::transaction(function () use ($event, $object, $accounts): void {
            if (PortalStripeEvent::where('event_id', $event['id'])->exists()) {
                return;
            }
            $organization = Models::organization()::whereKey($accounts->first()->organization_id)->lockForUpdate()->first();
            PortalStripeEvent::create(['event_id' => $event['id'], 'event_type' => $event['type'], 'processed_at' => now()]);
            $created = is_int($event['created'] ?? null) ? Carbon::createFromTimestamp($event['created']) : null;
            if ($organization === null || $created === null
                || ($organization->billing_contact_updated_at !== null && $created->lte($organization->billing_contact_updated_at))) {
                return;
            }
            $values = $this->contactFromStripe($object);
            if ($values === []) {
                return;
            }
            $organization->forceFill($values + ['billing_contact_updated_at' => $created, 'billing_contact_synced_at' => now()])->save();
        });
    }

    /**
     * Whether a local billing contact change has not reached Stripe yet.
     *
     * @param  string  $organizationId  Organisation to inspect.
     * @return bool
     */
    public function pending(string $organizationId): bool
    {
        $organization = Models::organization()::find($organizationId);

        return $organization !== null && $organization->billing_contact_updated_at !== null
            && ($organization->billing_contact_synced_at === null
                || $organization->billing_contact_synced_at->lt($organization->billing_contact_updated_at));
    }

    /**
     * Whether an earlier release linked this Stripe customer to more than one organisation.
     *
     * @param  PortalBillingAccount  $account  Organisation billing account.
     * @return bool
     */
    public function shared(PortalBillingAccount $account): bool
    {
        return PortalBillingAccount::where('stripe_customer_id', $account->stripe_customer_id)
            ->where('organization_id', '!=', $account->organization_id)->exists();
    }

    /**
     * Extract valid contact fields from a Stripe customer, ignoring malformed values.
     *
     * @param  array<string, mixed>  $object  Stripe customer object.
     * @return array<string, string|null>
     */
    private function contactFromStripe(array $object): array
    {
        $address = is_array($object['address'] ?? null) ? $object['address'] : [];
        $input = [
            'billing_name' => $object['name'] ?? null, 'billing_email' => $object['email'] ?? null,
            'billing_address_line1' => $address['line1'] ?? null, 'billing_address_line2' => $address['line2'] ?? null,
            'billing_city' => $address['city'] ?? null, 'billing_postal_code' => $address['postal_code'] ?? null,
            'billing_state' => $address['state'] ?? null, 'billing_country' => $address['country'] ?? null,
        ];
        $contact = app(BillingContact::class);
        $validator = Validator::make($input, $contact->rules());
        if ($validator->fails()) {
            return [];
        }

        return $contact->normalize($input);
    }
}
