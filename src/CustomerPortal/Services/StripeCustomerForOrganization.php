<?php

namespace MM\Aeris\CustomerPortal\Services;

use Illuminate\Support\Facades\DB;
use MM\Aeris\CustomerPortal\Models\PortalBillingAccount;
use MM\Aeris\CustomerPortal\Models\PortalStripeCustomer;
use MM\Aeris\CustomerPortal\Models\PortalUser;
use MM\Aeris\Support\Models;
use RuntimeException;

class StripeCustomerForOrganization
{
    /**
     * Resolve an organization's customer, reusing only a verified linked person's Stripe identity.
     *
     * @param  int  $organizationId  Organization that will own the billing account.
     * @param  PortalUser  $actor  Verified owner performing the billing action.
     * @return PortalBillingAccount Organization's billing account.
     */
    public function resolve(int $organizationId, PortalUser $actor): PortalBillingAccount
    {
        return DB::transaction(function () use ($organizationId, $actor): PortalBillingAccount {
            $user = PortalUser::whereKey($actor->id)->lockForUpdate()->firstOrFail();
            if ($user->email_verified_at === null) {
                throw new RuntimeException('A verified customer email is required for Stripe billing.');
            }
            $organization = Models::organization()::whereKey($organizationId)->lockForUpdate()->firstOrFail();
            $account = PortalBillingAccount::where('organization_id', $organizationId)->lockForUpdate()->first();
            if ($account) {
                $this->linkVerifiedCustomer($user, $account->stripe_customer_id);

                return $account;
            }

            $email = mb_strtolower($user->email);
            $linked = PortalStripeCustomer::where('portal_user_id', $user->id)
                ->where('verified_email', $email)->first();
            if ($linked) {
                return PortalBillingAccount::create([
                    'organization_id' => $organizationId, 'stripe_customer_id' => $linked->stripe_customer_id,
                ]);
            }

            $key = 'aeris-customer-'.substr(hash_hmac('sha256', (string) $user->id.':'.$email, config('app.key')), 0, 32);
            $details = ['name' => $user->name, 'email' => $user->email];
            if (mb_strlen($organization->name) <= 150) {
                $details['business_name'] = $organization->name;
            } else {
                $details['description'] = 'Organization: '.mb_substr($organization->name, 0, 240);
            }
            $result = app(Stripe::class)->request('POST', '/customers', $details, $key);
            if (! is_string($result['id'] ?? null) || ! preg_match('/\Acus_[A-Za-z0-9]+\z/', $result['id'])) {
                throw new RuntimeException('Stripe returned an invalid customer.');
            }
            PortalStripeCustomer::create([
                'portal_user_id' => $user->id, 'stripe_customer_id' => $result['id'], 'verified_email' => $email,
            ]);

            return PortalBillingAccount::create([
                'organization_id' => $organizationId, 'stripe_customer_id' => $result['id'],
            ]);
        });
    }

    /**
     * Attach a legacy organization customer to its verified owner only when Stripe confirms the email.
     *
     * @param  PortalUser  $user  Verified owner.
     * @param  string  $stripeCustomerId  Existing customer.
     * @return void
     */
    private function linkVerifiedCustomer(PortalUser $user, string $stripeCustomerId): void
    {
        $email = mb_strtolower($user->email);
        $existing = PortalStripeCustomer::where('stripe_customer_id', $stripeCustomerId)->first();
        if ($existing) {
            return;
        }
        if (PortalStripeCustomer::where('portal_user_id', $user->id)->where('verified_email', $email)->exists()) {
            return;
        }
        try {
            $customer = app(Stripe::class)->request('GET', '/customers/'.$stripeCustomerId, requireEnabled: false);
        } catch (RuntimeException) {
            return;
        }
        $isLive = str_starts_with(app(Stripe::class)->credentials(false)['secret_key'], 'sk_live_');
        if (($customer['id'] ?? null) !== $stripeCustomerId || ($customer['deleted'] ?? false) !== false
            || ! is_string($customer['email'] ?? null) || mb_strtolower($customer['email']) !== $email
            || ($customer['livemode'] ?? null) !== $isLive) {
            return;
        }
        PortalStripeCustomer::firstOrCreate(
            ['stripe_customer_id' => $stripeCustomerId],
            ['portal_user_id' => $user->id, 'verified_email' => $email],
        );
    }
}
