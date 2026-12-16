<?php

namespace MM\Aeris\Organizations\Services;

use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareRoute;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareHostnameManager;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Organizations\Models\OrganizationDomain;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Models\SiteAddressClaim;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Support\Copy;
use MM\Aeris\Users\Models\User;
use RuntimeException;

class RemoveOrganizationDomain
{
    /**
     * Create the service with its dependencies.
     *
     * @param  OrganizationAccess  $access
     * @param  CloudflareHostnameManager  $hostnames
     * @return void
     */
    public function __construct(private OrganizationAccess $access, private CloudflareHostnameManager $hostnames) {}

    /**
     * Remove a domain claim only after its external resources are resolved.
     *
     * @param  string  $organizationId
     * @param  int  $domainId
     * @param  User|null  $actor
     * @param  string|null  $confirmation
     * @return void
     */
    public function remove(string $organizationId, int $domainId, ?User $actor, ?string $confirmation = null): void
    {
        try {
            Cache::lock('organization-domain:'.$domainId, 240)->block(5, function () use ($organizationId, $domainId, $actor, $confirmation): void {
                $this->removeLocked($organizationId, $domainId, $actor, $confirmation);
            });
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['domain' => Copy::text('pages.organizations.domains.operation-in-progress')]);
        }
    }

    /**
     * Remove an unused claim that has no provider resource, with customer authorization.
     *
     * @param  int  $domainId  Organization-scoped claim identifier.
     * @param  Closure(): Organization  $authorize  Lock and authorize the owning organization.
     * @return void
     */
    public function removeUnprepared(int $domainId, Closure $authorize): void
    {
        try {
            Cache::lock('organization-domain:'.$domainId, 240)->block(5, function () use ($domainId, $authorize): void {
                DB::transaction(function () use ($domainId, $authorize): void {
                    $claim = $authorize()->domains()->lockForUpdate()->findOrFail($domainId);
                    $this->assertUnused($claim);
                    if ($claim->cloudflareHostname()->lockForUpdate()->exists()
                        || SiteAddressClaim::where('hostname', $claim->hostname)->lockForUpdate()->exists()
                        || CloudflareRoute::where('hostname', $claim->hostname)->lockForUpdate()->exists()) {
                        throw ValidationException::withMessages(['domain' => Copy::text('pages.organizations.domains.cleanup-unconfirmed')]);
                    }
                    $claim->deleteOrFail();
                });
            });
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['domain' => Copy::text('pages.organizations.domains.operation-in-progress')]);
        }
    }

    private function removeLocked(string $organizationId, int $domainId, ?User $actor, ?string $confirmation): void
    {
        $claim = DB::transaction(function () use ($organizationId, $domainId, $actor, $confirmation): OrganizationDomain {
            $organization = $this->access->lockForManagement($organizationId, $actor);
            $claim = $organization->domains()->lockForUpdate()->findOrFail($domainId);
            if ($actor === null && $confirmation !== $claim->hostname) {
                throw ValidationException::withMessages(['confirmation' => Copy::text('messages.organizations.domains.removal.enter-the-domain-name-to-confirm-removal')]);
            }
            $this->assertUnused($claim);

            return $claim;
        });

        // Keep the manager's deleting reservation durable if provider cleanup is uncertain.
        if ($claim->cloudflareHostname()->exists()) {
            try {
                $this->hostnames->delete($organizationId, $domainId, $claim->hostname, $actor);
            } catch (RuntimeException $exception) {
                report($exception);
                throw ValidationException::withMessages(['domain' => Copy::text('pages.organizations.domains.cleanup-unconfirmed')]);
            }
        }

        DB::transaction(function () use ($organizationId, $domainId, $actor, $claim): void {
            $organization = $this->access->lockForManagement($organizationId, $actor);
            $current = $organization->domains()->lockForUpdate()->findOrFail($domainId);
            abort_unless($current->hostname === $claim->hostname, 409);
            $this->assertUnused($current);
            if ($current->cloudflareHostname()->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['domain' => Copy::text('pages.organizations.domains.cleanup-unconfirmed')]);
            }
            $current->deleteOrFail();
        });
    }

    private function assertUnused(OrganizationDomain $claim): void
    {
        if (Site::where('organization_domain_id', $claim->id)->lockForUpdate()->exists()) {
            throw ValidationException::withMessages(['domain' => Copy::text('pages.organizations.domains.bound-removal-blocked')]);
        }
        $environments = SiteEnvironment::whereHas('site', fn ($query) => $query->where('organization_id', $claim->organization_id))
            ->lockForUpdate()->get(['id', 'url', 'pending_url']);
        foreach ($environments as $environment) {
            foreach ([$environment->url, $environment->pending_url] as $url) {
                $hostname = strtolower(rtrim(parse_url($url ?? '', PHP_URL_HOST) ?? '', '.'));
                if ($hostname === $claim->hostname || str_ends_with($hostname, '.'.$claim->hostname)) {
                    throw ValidationException::withMessages(['domain' => Copy::text('pages.organizations.domains.bound-removal-blocked')]);
                }
            }
        }
    }
}
