<?php

namespace MM\Aeris\Organizations\Controllers;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MM\Aeris\Api\Models\ApiToken;
use MM\Aeris\Api\Support\ApiResources;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareRoute;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareSSHHostname;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareApi;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareHostnameManager;
use MM\Aeris\Organizations\Models\OrganizationDomain;
use MM\Aeris\Organizations\Services\DomainDns;
use MM\Aeris\Organizations\Services\OrganizationAccess;
use MM\Aeris\Organizations\Services\RemoveOrganizationDomain;
use MM\Aeris\Sites\Models\SiteAddressClaim;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Sites\Services\EnvironmentHostnames;
use MM\Aeris\Support\Copy;
use RuntimeException;

class OrganizationDomainController extends Controller
{
    /**
     * List domain claims for an authorized organization administrator.
     *
     * @param  Request  $request
     * @param  int  $organization
     * @param  OrganizationAccess  $access
     * @return View
     */
    public function index(Request $request, int $organization, OrganizationAccess $access): View
    {
        $organization = $access->lockForManagement($organization, $access->actor($request));

        return view('aeris::organizations.domains', [
            'organization' => $organization,
            'domains' => $organization->domains()->with('cloudflareHostname')->orderBy('hostname')->get(),
            'sites' => $organization->sites()->with('environments')->orderBy('title')->get(),
            'automaticDomains' => app(CloudflareApi::class)->automaticDomains(),
        ]);
    }

    /**
     * Prepare verified customer-domain routing for an explicitly selected environment.
     *
     * @param  Request  $request  The authorized request.
     * @param  int  $organization  The organization identifier.
     * @param  int  $domain  The verified domain identifier.
     * @param  OrganizationAccess  $access  The organization authorization service.
     * @param  CloudflareHostnameManager  $manager  The custom hostname manager.
     * @return RedirectResponse|JsonResponse The preparation result.
     */
    public function prepareCloudflare(Request $request, int $organization, int $domain, OrganizationAccess $access, CloudflareHostnameManager $manager): RedirectResponse|JsonResponse
    {
        $data = $request->validate(['site_environment_id' => ['required', 'integer', 'min:1']]);
        try {
            $manager->prepare($organization, $domain, (int) $data['site_environment_id'], $access->actor($request));
        } catch (ModelNotFoundException $exception) {
            throw $exception;
        } catch (RuntimeException $exception) {
            report($exception);

            return $this->mutationError($request, ['domain' => $exception->getMessage().' Any unresolved reservation was retained.']);
        }

        if ($request->attributes->get(ApiToken::class) instanceof ApiToken) {
            return $this->checkCloudflare($request, $organization, $domain, $access, $manager);
        }
        $owner = $access->lockForManagement($organization, $access->actor($request));

        return $this->mutationSuccess($request, Copy::text('messages.domains.management.cloudflare-hostname-requested-check-its-validation-records'),
            data: ApiResources::domain($owner->domains()->findOrFail($domain)));
    }

    /**
     * Retrieve provider validation records for an authorized domain.
     *
     * @param  Request  $request  The authorized request.
     * @param  int  $organization  The organization identifier.
     * @param  int  $domain  The domain identifier.
     * @param  OrganizationAccess  $access  The organization authorization service.
     * @param  CloudflareHostnameManager  $manager  The DNS and certificate checker.
     * @return RedirectResponse|JsonResponse The current validation instructions.
     */
    public function checkCloudflare(Request $request, int $organization, int $domain, OrganizationAccess $access, CloudflareHostnameManager $manager): RedirectResponse|JsonResponse
    {
        $organization = $access->lockForManagement($organization, $access->actor($request));
        $claim = $organization->domains()->findOrFail($domain);
        try {
            $record = $manager->check($claim);
        } catch (RuntimeException $exception) {
            report($exception);

            return $this->mutationError($request, ['domain' => $exception->getMessage()]);
        }

        if ($request->attributes->get(ApiToken::class) instanceof ApiToken) {
            $data = ApiResources::domain($claim->fresh());

            return $this->mutationSuccess($request, $data['message'], data: $data);
        }

        return back()->with('cloudflare_validation', ['domain_id' => $claim->id, 'result' => $record->validation])
            ->with('status', Copy::text('pages.sites.show.environment-card.address-picker.'.($record->readyForUse() ? 'ready' : 'not-ready')))
            ->with('status_type', $record->readyForUse() ? 'success' : 'warning');
    }

    /**
     * Start a DNS ownership challenge without reserving the domain globally.
     *
     * @param  Request  $request
     * @param  int  $organization
     * @param  OrganizationAccess  $access
     * @param  EnvironmentHostnames  $hostnames
     * @return RedirectResponse|JsonResponse
     */
    public function store(Request $request, int $organization, OrganizationAccess $access, EnvironmentHostnames $hostnames): RedirectResponse|JsonResponse
    {
        $access->lockForManagement($organization, $access->actor($request));
        $data = $request->validate(['hostname' => ['required', 'string', 'max:233']]);
        $hostname = strtolower(trim($data['hostname']));
        if (! $hostnames->validBaseDomain($hostname)) {
            throw ValidationException::withMessages(['hostname' => Copy::text('messages.domains.management.enter-a-valid-ascii-domain-name')]);
        }
        try {
            $claim = DB::transaction(function () use ($request, $organization, $access, $hostname): OrganizationDomain {
                $organization = $access->lockForManagement($organization, $access->actor($request));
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
                if ($organization->domain_limit !== null && $organization->domains()->count() >= $organization->domain_limit) {
                    throw ValidationException::withMessages(['hostname' => Copy::text('messages.domains.management.this-organization-has-reached-its-domain-limit')]);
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

        return $this->mutationSuccess($request, Copy::text('messages.domains.management.domain-added-publish-its-txt-challenge-to'),
            route('organizations.domains', $organization), ApiResources::domain($claim), 201);
    }

    /**
     * Verify a DNS challenge and atomically claim the exact domain.
     *
     * @param  Request  $request
     * @param  int  $organization
     * @param  int  $domain
     * @param  OrganizationAccess  $access
     * @param  DomainDns  $dns
     * @return RedirectResponse|JsonResponse
     */
    public function verify(Request $request, int $organization, int $domain, OrganizationAccess $access, DomainDns $dns): RedirectResponse|JsonResponse
    {
        $claim = DB::transaction(function () use ($request, $organization, $domain, $access): OrganizationDomain {
            $organization = $access->lockForManagement($organization, $access->actor($request));

            return $organization->domains()->findOrFail($domain);
        });
        try {
            $records = $dns->txtRecords('_aeris-verification.'.$claim->hostname);
        } catch (RuntimeException $exception) {
            report($exception);

            return $this->mutationError($request, ['domain' => $exception->getMessage()]);
        }
        $expected = 'aeris-domain-verification='.$claim->verification_token;
        if (! in_array($expected, $records, true)) {
            $message = Copy::text('pages.organizations.domains.ownership-check-pending', ['name' => '_aeris-verification.'.$claim->hostname]);
            if ($request->attributes->get(ApiToken::class) instanceof ApiToken) {
                if ($claim->verified_at !== null) {
                    return $this->mutationError($request, ['domain' => $message]);
                }

                return $this->mutationSuccess($request, $message, data: ApiResources::domain($claim));
            }

            return back()->withErrors(['domain' => $message]);
        }
        try {
            DB::transaction(function () use ($request, $organization, $domain, $access, $claim): void {
                $organization = $access->lockForManagement($organization, $access->actor($request));
                $current = $organization->domains()->lockForUpdate()->findOrFail($domain);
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

        $claim->refresh();
        if ($request->attributes->get(ApiToken::class) instanceof ApiToken && $claim->cloudflareHostname?->state === 'recorded') {
            return $this->checkCloudflare($request, $organization, $domain, $access, app(CloudflareHostnameManager::class));
        }

        return $this->mutationSuccess($request, Copy::text('messages.domains.management.domain-ownership-verified-dns-routing-and-tls'),
            data: ApiResources::domain($claim));
    }

    /**
     * Remove an unused domain after confirmed managed-hostname cleanup.
     *
     * @param  Request  $request
     * @param  int  $organization
     * @param  int  $domain
     * @param  RemoveOrganizationDomain  $remover
     * @param  OrganizationAccess  $access
     * @return RedirectResponse|JsonResponse
     */
    public function destroy(Request $request, int $organization, int $domain, RemoveOrganizationDomain $remover, OrganizationAccess $access): RedirectResponse|JsonResponse
    {
        $data = $request->validate(['confirmation' => ['nullable', 'string']]);
        $remover->remove($organization, $domain, $access->actor($request), $data['confirmation'] ?? null);

        return $this->mutationSuccess($request, Copy::text('pages.organizations.domains.removed'), data: ['deleted' => true]);
    }
}
