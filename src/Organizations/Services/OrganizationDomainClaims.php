<?php

namespace MM\Aeris\Organizations\Services;

use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareRoute;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareSSHHostname;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareApi;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Organizations\Models\OrganizationDomain;
use MM\Aeris\Sites\Models\SiteAddressClaim;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Sites\Services\EnvironmentHostnames;
use MM\Aeris\Support\Copy;

class OrganizationDomainClaims
{
    /**
     * Create an ownership challenge after rechecking authorization under the organization lock.
     *
     * @param  string  $input  The requested ASCII hostname.
     * @param  Closure(): Organization  $authorize  Lock and authorize the owning organization.
     * @return OrganizationDomain The newly created claim.
     */
    public function create(string $input, Closure $authorize): OrganizationDomain
    {
        $hostname = strtolower(trim($input));
        if (! app(EnvironmentHostnames::class)->validBaseDomain($hostname)) {
            throw ValidationException::withMessages(['hostname' => Copy::text('messages.domains.management.enter-a-valid-ascii-domain-name')]);
        }
        try {
            return DB::transaction(function () use ($authorize, $hostname): OrganizationDomain {
                $organization = $authorize();
                if (! app(CloudflareApi::class)->automaticDomains()) {
                    throw ValidationException::withMessages(['hostname' => Copy::text('messages.domains.management.custom-domains-require-a-connected-cloudflare-account')]);
                }
                if ($organization->domains()->where('hostname', $hostname)->exists()) {
                    throw ValidationException::withMessages(['hostname' => Copy::text('messages.domains.management.this-organization-already-has-a-claim-for')]);
                }
                if (OrganizationDomain::where('verified_hostname', $hostname)->exists()
                    || SiteAddressClaim::where('hostname', $hostname)->exists()
                    || CloudflareRoute::where('hostname', $hostname)->exists()
                    || CloudflareSSHHostname::where('hostname', $hostname)->exists()
                    || SiteEnvironment::where('status', '!=', 'removed')->get(['url', 'pending_url'])
                        ->contains(fn (SiteEnvironment $environment): bool => collect([$environment->url, $environment->pending_url])
                            ->contains(fn ($url): bool => is_string($url) && strtolower(parse_url($url, PHP_URL_HOST) ?? '') === $hostname))) {
                    throw ValidationException::withMessages(['hostname' => Copy::text('messages.domains.management.domain-already-in-use')]);
                }

                return $organization->domains()->create([
                    'hostname' => $hostname,
                    'verification_token' => bin2hex(random_bytes(32)),
                ]);
            });
        } catch (UniqueConstraintViolationException $exception) {
            report($exception);

            throw ValidationException::withMessages(['hostname' => Copy::text('messages.domains.management.this-organization-already-has-a-claim-for')]);
        }
    }

    /**
     * Verify a claim's DNS challenge while fencing changes to the claim and authorization.
     *
     * @param  int  $domain  The organization-scoped claim identifier.
     * @param  Closure(): Organization  $authorize  Lock and authorize the owning organization.
     * @param  DomainDns  $dns  The DNS resolver.
     * @return array{claim: OrganizationDomain, matched: bool} The claim and ownership-check result.
     */
    public function verify(int $domain, Closure $authorize, DomainDns $dns): array
    {
        $claim = DB::transaction(fn (): OrganizationDomain => $authorize()->domains()->findOrFail($domain));
        $records = $dns->txtRecords('_aeris-verification.'.$claim->hostname);
        if (! in_array('aeris-domain-verification='.$claim->verification_token, $records, true)) {
            return ['claim' => $claim, 'matched' => false];
        }
        try {
            DB::transaction(function () use ($domain, $authorize, $claim): void {
                $current = $authorize()->domains()->lockForUpdate()->findOrFail($domain);
                abort_unless($current->hostname === $claim->hostname
                    && hash_equals($current->verification_token, $claim->verification_token), 409);
                $current->verified_hostname = $current->hostname;
                $current->verified_at = now();
                $current->saveOrFail();
            });
        } catch (UniqueConstraintViolationException $exception) {
            report($exception);

            throw ValidationException::withMessages(['domain' => Copy::text('messages.domains.management.this-exact-domain-is-already-verified-by')]);
        }

        return ['claim' => $claim->refresh(), 'matched' => true];
    }
}
