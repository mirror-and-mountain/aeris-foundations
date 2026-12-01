<?php

namespace MM\Aeris\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Models\Site;
use MM\Aeris\Models\SiteEnvironment;
use MM\Aeris\Models\User;

class RemoveOrganizationDomain
{
    /**
     * Create the service with its dependencies.
     *
     * @param  OrganizationAccess  $access
     * @return void
     */
    public function __construct(private OrganizationAccess $access) {}

    /**
     * Remove a domain claim only after its external resources are resolved.
     *
     * @param  int  $organizationId
     * @param  int  $domainId
     * @param  User|null  $actor
     * @param  string|null  $confirmation
     * @return void
     */
    public function remove(int $organizationId, int $domainId, ?User $actor, ?string $confirmation = null): void
    {
        DB::transaction(function () use ($organizationId, $domainId, $actor, $confirmation): void {
            $organization = $this->access->lockForManagement($organizationId, $actor);
            $claim = $organization->domains()->lockForUpdate()->findOrFail($domainId);
            if ($actor === null && $confirmation !== $claim->hostname) {
                throw ValidationException::withMessages(['confirmation' => 'Enter the domain name to confirm removal.']);
            }
            if ($claim->cloudflareHostname()->exists()) {
                throw ValidationException::withMessages(['domain' => 'Resolve the Cloudflare resource before removing this domain claim.']);
            }
            if (Site::where('organization_domain_id', $claim->id)->exists()) {
                throw ValidationException::withMessages(['domain' => 'Resolve the site using this domain before removing its claim.']);
            }
            if (SiteEnvironment::whereHas('site', fn ($query) => $query->where('organization_id', $organizationId))
                ->where(function ($query) use ($claim): void {
                    foreach (['url', 'pending_url'] as $column) {
                        $query->orWhere($column, 'https://'.$claim->hostname)->orWhere($column, 'like', 'https://%.'.$claim->hostname);
                    }
                })->exists()) {
                throw ValidationException::withMessages(['domain' => 'Resolve environments using or switching to this domain before removing its claim.']);
            }
            $claim->deleteOrFail();
        });
    }
}
