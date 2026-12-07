<?php

namespace MM\Aeris\Alerts\Services;

use MM\Aeris\Alerts\AlertType;
use MM\Aeris\Alerts\Models\AlertSubscription;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Support\Models;
use MM\Aeris\Users\Models\User;

class AlertSubscriptions
{
    /**
     * Derive a unique subscription scope, including the nullable portal scope.
     *
     * @param  int|null  $organizationId  Null selects portal-wide alerts.
     * @return string
     */
    public static function scope(?int $organizationId): string
    {
        return $organizationId === null ? 'portal' : 'organization:'.$organizationId;
    }

    /**
     * Recheck access for personal subscriptions without granting management access.
     *
     * @param  User  $user  Current account.
     * @param  int|null  $organizationId  Requested subscription scope.
     * @return bool
     */
    public function canSubscribe(User $user, ?int $organizationId): bool
    {
        if ($organizationId === null) {
            return true;
        }
        if (! PortalSetting::current()->organizationsEnabled() || ! Models::organization()::whereKey($organizationId)->exists()) {
            return false;
        }

        return in_array($user->role, [PortalRole::SuperAdmin, PortalRole::ViewOnly], true)
            || ($user->role === PortalRole::OrganizationManager
                && $user->organizationAssignments()->where('organization_id', $organizationId)->exists());
    }

    /**
     * Check both current permissions and current preferences immediately before delivery.
     *
     * @param  User  $user  Intended recipient.
     * @param  AlertType  $type  Triggered event.
     * @param  int|null  $organizationId  Event ownership.
     * @return bool
     */
    public function wants(User $user, AlertType $type, ?int $organizationId): bool
    {
        if ($type->administration() && $user->role !== PortalRole::SuperAdmin) {
            return false;
        }
        if (! $type->administration() && $user->role !== PortalRole::SuperAdmin
            && ($organizationId === null || ! $this->canSubscribe($user, $organizationId))) {
            return false;
        }

        return AlertSubscription::where('user_id', $user->id)->get()->contains(function (AlertSubscription $subscription) use ($user, $type, $organizationId): bool {
            return in_array($type->value, $subscription->events, true)
                && $this->canSubscribe($user, $subscription->organization_id)
                && ($subscription->organization_id === null
                    || (! $type->administration() && $subscription->organization_id === $organizationId));
        });
    }
}
