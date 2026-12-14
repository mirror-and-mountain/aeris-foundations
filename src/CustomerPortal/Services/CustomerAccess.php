<?php

namespace MM\Aeris\CustomerPortal\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use MM\Aeris\CustomerPortal\Models\PortalMembership;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Support\Models;

class CustomerAccess
{
    /**
     * Resolve membership without revealing other organizations.
     *
     * @param  Request  $request  Authenticated customer.
     * @param  int  $organization  Organization identifier.
     * @param  bool  $owner  Require the owner role.
     * @return PortalMembership
     */
    public function membership(Request $request, int $organization, bool $owner = false): PortalMembership
    {
        $membership = PortalMembership::where('organization_id', $organization)
            ->where('portal_user_id', $request->user('customer')->id)->firstOrFail();
        abort_if($owner && $membership->role !== 'owner', 403);

        return $membership;
    }

    /**
     * Lock the organization before checking owner permissions in a mutation.
     *
     * @param  Request  $request  Authenticated customer.
     * @param  int  $organization  Organization identifier.
     * @return Organization
     */
    public function lockOwner(Request $request, int $organization): Organization
    {
        $org = Models::organization()::query()->lockForUpdate()->findOrFail($organization);
        $this->membership($request, $organization, true);

        return $org;
    }

    /**
     * Lock the organization and resolve a site the customer may operate.
     *
     * @param  Request  $request  Authenticated customer.
     * @param  int  $organization  Organization identifier.
     * @param  int|string  $site  Site identifier.
     * @param  bool  $owner  Require the owner role instead of owner or site administrator.
     * @return Site
     */
    public function managedSite(Request $request, int $organization, int|string $site, bool $owner = false): Site
    {
        Models::organization()::query()->lockForUpdate()->findOrFail($organization);
        $membership = $this->membership($request, $organization, $owner);
        abort_unless($this->canManage($membership), 403);

        return $this->sites($membership)->whereKey((int) $site)->lockForUpdate()->firstOrFail();
    }

    /**
     * Report whether a membership may operate sites rather than only view them.
     *
     * @param  PortalMembership  $membership  Customer membership.
     * @return bool
     */
    public function canManage(PortalMembership $membership): bool
    {
        return in_array($membership->role, ['owner', 'site_admin'], true);
    }

    /**
     * Restrict site queries to the membership's own organization and assignments.
     *
     * @param  PortalMembership  $membership  Customer membership.
     * @return Builder<Site>
     */
    public function sites(PortalMembership $membership): Builder
    {
        $query = Site::where('organization_id', $membership->organization_id);
        if ($membership->role === 'site_admin') {
            $query->whereIn('id', $membership->sites()->select('sites.id'));
        } elseif (! in_array($membership->role, ['owner', 'reader'], true)) {
            $query->whereRaw('1 = 0');
        }

        return $query;
    }

    /**
     * Validate role and site assignments against the locked organization.
     *
     * @param  Organization  $organization  Locked organization.
     * @param  string  $role  Requested role.
     * @param  array<int, mixed>  $siteIds  Requested site identifiers.
     * @return array<int, int>
     */
    public function validateSites(Organization $organization, string $role, array $siteIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $siteIds)));
        if (! in_array($role, ['owner', 'reader', 'site_admin'], true)
            || ($role !== 'site_admin' && $ids !== [])
            || count($ids) !== $organization->sites()->whereIn('id', $ids)
                ->whereDoesntHave('rootEnvironment', fn ($query) => $query->where('worker_deletion_pending', true)
                    ->orWhere('worker_action_pending', 'like', 'cleanup:%'))->count()) {
            throw ValidationException::withMessages(['site_ids' => 'Site assignments must belong to this organization and are only available to site administrators.']);
        }

        return $ids;
    }

    /**
     * Prevent removing or demoting the organization's last owner.
     *
     * @param  PortalMembership  $membership  Locked target.
     * @param  string|null  $newRole  New role or null for removal.
     * @return void
     */
    public function assertOwnerRemains(PortalMembership $membership, ?string $newRole): void
    {
        if ($membership->role === 'owner' && $newRole !== 'owner'
            && PortalMembership::where('organization_id', $membership->organization_id)->where('role', 'owner')->count() <= 1) {
            throw ValidationException::withMessages(['role' => 'An organization must retain at least one owner.']);
        }
    }
}
