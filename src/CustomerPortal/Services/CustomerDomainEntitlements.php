<?php

namespace MM\Aeris\CustomerPortal\Services;

use Illuminate\Http\Request;
use MM\Aeris\CustomerPortal\Models\PortalSiteRequest;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Support\Models;

class CustomerDomainEntitlements
{
    /**
     * Read domain inclusion from immutable terms, without granting an unpurchased legacy add-on.
     *
     * @param  array<string, mixed>  $terms  Recorded hosting-plan terms.
     * @param  string  $environment  Environment name.
     * @return bool Whether one custom domain is included.
     */
    public function included(array $terms, string $environment): bool
    {
        if (! isset($terms['environments'][$environment])) {
            return false;
        }
        if (array_key_exists('included_domains', $terms)) {
            return is_array($terms['included_domains']) && in_array($environment, $terms['included_domains'], true);
        }

        return ($terms['domain_prices'][$environment][$terms['period'] ?? ''] ?? null) === 0;
    }

    /**
     * Recheck site access and any hosting-plan entitlement, allowing complimentary sites without a plan link.
     *
     * @param  Request  $request  Authenticated owner or assigned site administrator request.
     * @param  SiteEnvironment  $environment  Exact environment being connected.
     * @return Organization Locked organization.
     */
    public function authorize(Request $request, SiteEnvironment $environment): Organization
    {
        $access = app(CustomerAccess::class);
        $organization = Models::organization()::query()->lockForUpdate()->findOrFail((string) $request->route('organization'));
        $membership = $access->membership($request, $organization->id);
        abort_unless($access->canManage($membership), 403);
        $site = $access->sites($membership)->findOrFail($request->route('site'));
        $current = $site->environments()->findOrFail($environment->id);
        $billing = PortalSiteRequest::where('organization_id', $organization->id)->where('site_id', $site->id)
            ->lockForUpdate()->first();
        if ($billing !== null) {
            abort_unless($this->included($billing->plan_snapshot, $current->name)
                && $billing->subscription?->billing_status === 'active'
                && ($billing->subscription->stripe_subscription_id !== null || $billing->subscription->isComplimentary()), 403);
        }
        app(CustomerBillingGate::class)->assertCanStart($site->id);

        return $organization;
    }
}
