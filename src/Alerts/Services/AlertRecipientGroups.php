<?php

namespace MM\Aeris\Alerts\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use MM\Aeris\Alerts\AlertType;
use MM\Aeris\Alerts\Models\AlertRecipientGroup;
use MM\Aeris\CustomerPortal\Models\PortalMembership;
use MM\Aeris\CustomerPortal\Services\CustomerAccess;
use MM\Aeris\Portal\Models\PortalSetting;

class AlertRecipientGroups
{
    /**
     * Save the shared customer billing group while the organisation is locked.
     *
     * @param  string  $organizationId  Organisation identifier.
     * @param  array{recipients: array<string>, events: array<string>}  $data  Validated preferences.
     * @return void
     */
    public function saveCustomerBilling(string $organizationId, array $data): void
    {
        AlertRecipientGroup::updateOrCreate(['scope' => self::customerBillingScope($organizationId)], [
            'organization_id' => $organizationId, 'portal_membership_id' => null,
            'audience' => 'customer', 'events' => $data['events'], 'recipients' => $data['recipients'],
        ]);
    }

    /**
     * Validate explicit addresses and event selections.
     *
     * @param  Request  $request  Submitted preferences.
     * @param  array<AlertType>  $allowed  Events permitted for this scope.
     * @return array{recipients: array<string>, events: array<string>}
     */
    public function validate(Request $request, array $allowed): array
    {
        $request->validate([
            'recipients' => ['nullable', 'string', 'max:5000'],
            'user_id' => ['prohibited'], 'portal_user_id' => ['prohibited'], 'organization_id' => ['prohibited'],
            'portal_membership_id' => ['prohibited'],
        ]);
        $recipients = preg_split('/[\r\n,;]+/', (string) $request->input('recipients'), -1, PREG_SPLIT_NO_EMPTY);
        $recipients = array_values(array_filter(array_map(fn ($value) => strtolower(trim($value)), $recipients), fn ($value) => $value !== ''));
        $data = ['recipients' => $recipients, 'events' => $request->input('events', [])];

        return Validator::make($data, [
            'recipients' => ['array', 'max:20', 'required_with:events'],
            'recipients.*' => ['required', 'email', 'max:254', 'distinct'],
            'events' => ['array', 'max:'.count($allowed)],
            'events.*' => ['required', 'string', 'distinct', Rule::in(array_column($allowed, 'value'))],
        ])->validate();
    }

    /**
     * Check a recipient against current group selections and authorization.
     *
     * @param  string  $audience  Operator or customer delivery.
     * @param  string  $recipient  Explicit email address.
     * @param  AlertType  $type  Event type.
     * @param  string|null  $organizationId  Event organization.
     * @param  string|null  $siteId  Event site.
     * @return bool
     */
    public function wants(string $audience, string $recipient, AlertType $type, ?string $organizationId, ?string $siteId): bool
    {
        $groups = AlertRecipientGroup::where('audience', $audience)->whereJsonContains('events', $type->value)
            ->whereJsonContains('recipients', $recipient)->get();

        foreach ($groups as $group) {
            if ($this->allows($group, $type, $organizationId, $siteId)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check whether a group currently covers an event and site.
     *
     * @param  AlertRecipientGroup  $group  Configured recipient group.
     * @param  AlertType  $type  Event type.
     * @param  string|null  $organizationId  Event organization.
     * @param  string|null  $siteId  Event site.
     * @return bool
     */
    public function allows(AlertRecipientGroup $group, AlertType $type, ?string $organizationId, ?string $siteId): bool
    {
        if ($group->audience === 'operator') {
            return $group->organization_id === null || (! $type->administration() && $group->organization_id === $organizationId);
        }
        if ($group->audience !== 'customer' || $type->administration() || $organizationId === null
            || $group->organization_id !== $organizationId || ! PortalSetting::current()->customer_portals_enabled) {
            return false;
        }
        if ($type->billing()) {
            return $group->scope === self::customerBillingScope($organizationId) && $this->ownerCanReceive($organizationId);
        }
        if ($siteId === null || ! $group->sites()->whereKey($siteId)->where('sites.organization_id', $organizationId)->exists()) {
            return false;
        }
        if ($group->portal_membership_id === null) {
            return $this->ownerCanReceive($organizationId);
        }
        $membership = $group->membership;
        $user = $membership?->user;

        return $membership?->role === 'site_admin' && $user?->email_verified_at !== null
            && (! $membership->organization->require_customer_mfa || $user->hasEnabledTwoFactorAuthentication())
            && app(CustomerAccess::class)->sites($membership)->whereKey($siteId)->exists();
    }

    /**
     * Check that at least one owner still meets the organisation's verification and MFA policy.
     *
     * @param  string  $organizationId  Organisation identifier.
     * @return bool
     */
    private function ownerCanReceive(string $organizationId): bool
    {
        return PortalMembership::with(['user', 'organization'])->where('organization_id', $organizationId)
            ->where('role', 'owner')->get()->contains(fn (PortalMembership $owner) => $owner->user?->email_verified_at !== null
                && $owner->organization !== null
                && (! $owner->organization->require_customer_mfa || $owner->user->hasEnabledTwoFactorAuthentication()));
    }

    /**
     * Scope for the owners' shared billing alert group.
     *
     * @param  string  $organizationId  Organisation identifier.
     * @return string
     */
    public static function customerBillingScope(string $organizationId): string
    {
        return 'customer-billing:'.$organizationId;
    }

    /**
     * Scope for a member's site alerts: shared by owners, personal for site administrators.
     *
     * @param  PortalMembership  $membership  Customer membership saving the preferences.
     * @param  string  $siteId  Site identifier.
     * @return string
     */
    public static function customerSiteScope(PortalMembership $membership, string $siteId): string
    {
        return $membership->role === 'owner' ? 'customer-site:'.$siteId : 'customer-site-member:'.$membership->id.':'.$siteId;
    }
}
