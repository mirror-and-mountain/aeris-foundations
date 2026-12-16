<?php

namespace MM\Aeris\CustomerPortal\Services;

use MM\Aeris\Alerts\AlertType;
use MM\Aeris\CustomerPortal\Models\CustomerAlertSubscription;
use MM\Aeris\CustomerPortal\Models\PortalMembership;
use MM\Aeris\CustomerPortal\Models\PortalUser;
use MM\Aeris\Portal\Models\PortalSetting;

class CustomerAlertSubscriptions
{
    /**
     * Recheck the customer's current preference and authorization for an event.
     *
     * @param  PortalUser  $user  Intended customer recipient.
     * @param  AlertType  $type  Environment event.
     * @param  string|null  $organizationId  Event organization.
     * @param  string|null  $siteId  Event site.
     * @return bool
     */
    public function wants(PortalUser $user, AlertType $type, ?string $organizationId, ?string $siteId): bool
    {
        if ($type->administration() || $organizationId === null || $siteId === null
            || ! $user->email_verified_at || ! PortalSetting::current()->customer_portals_enabled) {
            return false;
        }

        $membership = PortalMembership::where('organization_id', $organizationId)
            ->where('portal_user_id', $user->id)->first();
        if ($membership === null || ! in_array($membership->role, ['owner', 'site_admin'], true)
            || $membership->organization === null
            || ($membership->organization->require_customer_mfa && ! $user->hasEnabledTwoFactorAuthentication())
            || ! app(CustomerAccess::class)->sites($membership)->whereKey($siteId)->exists()) {
            return false;
        }

        $subscription = CustomerAlertSubscription::where('portal_membership_id', $membership->id)->first();

        return $subscription !== null && in_array($type->value, $subscription->events, true)
            && $subscription->sites()->whereKey($siteId)->exists();
    }
}
