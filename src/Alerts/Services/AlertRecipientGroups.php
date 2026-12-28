<?php

namespace MM\Aeris\Alerts\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use MM\Aeris\Alerts\AlertCategory;
use MM\Aeris\Alerts\AlertType;
use MM\Aeris\Alerts\Models\AlertRecipientGroup;
use MM\Aeris\CustomerPortal\Models\PortalMembership;
use MM\Aeris\CustomerPortal\Services\CustomerAccess;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Support\Models;

class AlertRecipientGroups
{
    /**
     * Save a recipient group and, for site groups, its single covered site.
     *
     * Existing selections the screen did not offer, such as site events while Web Hosting is disabled, are kept.
     *
     * @param  string  $scope  Unique group scope.
     * @param  array{recipients: array<string>, events: array<string>, offered: array<string>}  $data  Validated preferences.
     * @param  array<string, mixed>  $attributes  Audience, organisation and membership ownership.
     * @param  string|null  $siteId  Covered site for site-scoped groups.
     * @return AlertRecipientGroup
     */
    public function save(string $scope, array $data, array $attributes, ?string $siteId = null): AlertRecipientGroup
    {
        $hidden = array_filter(AlertRecipientGroup::where('scope', $scope)->first()?->events ?? [],
            fn ($event) => AlertType::tryFrom((string) $event) !== null && ! in_array($event, $data['offered'], true));
        $group = AlertRecipientGroup::updateOrCreate(['scope' => $scope], $attributes + [
            'events' => array_values(array_unique([...$data['events'], ...$hidden])), 'recipients' => $data['recipients'],
        ]);
        if ($siteId !== null) {
            $group->sites()->sync([$siteId]);
        }

        return $group;
    }

    /**
     * Resolve recipients for operator notifications that are always sent.
     *
     * Portal-wide recipients from Settings → Mail take precedence; without them every super administrator is notified.
     *
     * @return array<string>
     */
    public function operatorRequiredRecipients(): array
    {
        $recipients = AlertRecipientGroup::where('scope', self::operatorPortalScope())->first()?->recipients;
        if (is_array($recipients) && $recipients !== []) {
            return array_values($recipients);
        }

        return Models::user()::where('role', PortalRole::SuperAdmin->value)->whereNotNull('email')
            ->pluck('email')->map(fn ($email) => strtolower($email))->unique()->values()->all();
    }

    /**
     * Resolve recipients for customer notifications that are always sent.
     *
     * The billing email receives Stripe's billing emails too; without it, verified owners are notified.
     *
     * @param  string|null  $organizationId  Billed organisation.
     * @return array<string>
     */
    public function customerRequiredRecipients(?string $organizationId): array
    {
        if ($organizationId === null || ! PortalSetting::current()->customer_portals_enabled) {
            return [];
        }
        $organization = Models::organization()::find($organizationId);
        if ($organization === null) {
            return [];
        }
        if (filled($organization->billing_email)) {
            return [strtolower($organization->billing_email)];
        }

        return PortalMembership::with('user')->where('organization_id', $organizationId)->where('role', 'owner')->get()
            ->map(fn (PortalMembership $owner) => $owner->user?->email_verified_at !== null ? strtolower($owner->user->email) : null)
            ->filter()->unique()->values()->all();
    }

    /**
     * Validate explicit addresses and event selections.
     *
     * @param  Request  $request  Submitted preferences.
     * @param  array<AlertType>  $allowed  Events permitted for this scope.
     * @return array{recipients: array<string>, events: array<string>, offered: array<string>}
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
        ])->validate() + ['offered' => array_column($allowed, 'value')];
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
        if (($audience === 'operator' && $type->operatorRequired() && in_array($recipient, $this->operatorRequiredRecipients(), true))
            || ($audience === 'customer' && $type->customerRequired() && in_array($recipient, $this->customerRequiredRecipients($organizationId), true))) {
            return true;
        }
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
            return $group->scope === self::operatorPortalScope()
                || ($organizationId !== null && $type->category()->site() && $group->organization_id === $organizationId
                    && $group->scope === self::operatorOrganizationScope($organizationId));
        }
        if ($group->audience !== 'customer' || $type->administration() || $organizationId === null
            || $group->organization_id !== $organizationId || ! PortalSetting::current()->customer_portals_enabled) {
            return false;
        }
        if ($type->billing()) {
            return false;
        }
        if ($group->scope === self::customerOrganizationScope($organizationId)) {
            return $this->ownerCanReceive($organizationId) && ($siteId === null
                ? $type->category() === AlertCategory::Organization
                : Site::whereKey($siteId)->where('organization_id', $organizationId)->exists());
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
     * Scope for portal-wide operator recipients.
     *
     * @return string
     */
    public static function operatorPortalScope(): string
    {
        return 'operator:portal';
    }

    /**
     * Scope for operator recipients of one organisation's site notifications.
     *
     * @param  string  $organizationId  Organisation identifier.
     * @return string
     */
    public static function operatorOrganizationScope(string $organizationId): string
    {
        return 'operator:'.$organizationId;
    }

    /**
     * Scope for the owners' shared notifications covering the whole organisation.
     *
     * @param  string  $organizationId  Organisation identifier.
     * @return string
     */
    public static function customerOrganizationScope(string $organizationId): string
    {
        return 'customer-organization:'.$organizationId;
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
