<?php

namespace MM\Aeris\Organizations\Controllers;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use MM\Aeris\Api\Models\ApiToken;
use MM\Aeris\Api\Support\ApiResources;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareApi;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareHostnameManager;
use MM\Aeris\Organizations\Services\DomainDns;
use MM\Aeris\Organizations\Services\OrganizationAccess;
use MM\Aeris\Organizations\Services\OrganizationDomainClaims;
use MM\Aeris\Organizations\Services\RemoveOrganizationDomain;
use MM\Aeris\Support\Copy;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class OrganizationDomainController extends Controller
{
    /**
     * List domain claims for an authorized organization administrator.
     *
     * @param  Request  $request
     * @param  string  $organization
     * @param  OrganizationAccess  $access
     * @return View
     */
    public function index(Request $request, string $organization, OrganizationAccess $access): View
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
     * @param  string  $organization  The organization identifier.
     * @param  int  $domain  The verified domain identifier.
     * @param  OrganizationAccess  $access  The organization authorization service.
     * @param  CloudflareHostnameManager  $manager  The custom hostname manager.
     * @return RedirectResponse|JsonResponse The preparation result.
     */
    public function prepareCloudflare(Request $request, string $organization, int $domain, OrganizationAccess $access, CloudflareHostnameManager $manager): RedirectResponse|JsonResponse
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
     * @param  string  $organization  The organization identifier.
     * @param  int  $domain  The domain identifier.
     * @param  OrganizationAccess  $access  The organization authorization service.
     * @param  CloudflareHostnameManager  $manager  The DNS and certificate checker.
     * @return RedirectResponse|JsonResponse The current validation instructions.
     */
    public function checkCloudflare(Request $request, string $organization, int $domain, OrganizationAccess $access, CloudflareHostnameManager $manager): RedirectResponse|JsonResponse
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
     * @param  string  $organization
     * @param  OrganizationAccess  $access
     * @param  OrganizationDomainClaims  $claims
     * @return RedirectResponse|JsonResponse
     */
    public function store(Request $request, string $organization, OrganizationAccess $access, OrganizationDomainClaims $claims): RedirectResponse|JsonResponse
    {
        $access->lockForManagement($organization, $access->actor($request));
        $data = $request->validate(['hostname' => ['required', 'string', 'max:233']]);
        $claim = $claims->create($data['hostname'], fn () => $access->lockForManagement($organization, $access->actor($request)));

        return $this->mutationSuccess($request, Copy::text('messages.domains.management.domain-added-publish-its-txt-challenge-to'),
            route('organizations.domains', $organization), ApiResources::domain($claim), 201);
    }

    /**
     * Verify a DNS challenge and atomically claim the exact domain.
     *
     * @param  Request  $request
     * @param  string  $organization
     * @param  int  $domain
     * @param  OrganizationAccess  $access
     * @param  DomainDns  $dns
     * @param  OrganizationDomainClaims  $claims
     * @return RedirectResponse|JsonResponse
     */
    public function verify(Request $request, string $organization, int $domain, OrganizationAccess $access, DomainDns $dns, OrganizationDomainClaims $claims): RedirectResponse|JsonResponse
    {
        try {
            $result = $claims->verify($domain, fn () => $access->lockForManagement($organization, $access->actor($request)), $dns);
        } catch (ModelNotFoundException $exception) {
            throw $exception;
        } catch (HttpExceptionInterface $exception) {
            throw $exception;
        } catch (RuntimeException $exception) {
            report($exception);

            return $this->mutationError($request, ['domain' => $exception->getMessage()]);
        }
        $claim = $result['claim'];
        if (! $result['matched']) {
            $message = Copy::text('pages.organizations.domains.ownership-check-pending', ['name' => '_aeris-verification.'.$claim->hostname]);
            if ($request->attributes->get(ApiToken::class) instanceof ApiToken) {
                if ($claim->verified_at !== null) {
                    return $this->mutationError($request, ['domain' => $message]);
                }

                return $this->mutationSuccess($request, $message, data: ApiResources::domain($claim));
            }

            return back()->withErrors(['domain' => $message]);
        }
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
     * @param  string  $organization
     * @param  int  $domain
     * @param  RemoveOrganizationDomain  $remover
     * @param  OrganizationAccess  $access
     * @return RedirectResponse|JsonResponse
     */
    public function destroy(Request $request, string $organization, int $domain, RemoveOrganizationDomain $remover, OrganizationAccess $access): RedirectResponse|JsonResponse
    {
        $data = $request->validate(['confirmation' => ['nullable', 'string']]);
        $remover->remove($organization, $domain, $access->actor($request), $data['confirmation'] ?? null);

        return $this->mutationSuccess($request, Copy::text('pages.organizations.domains.removed'), data: ['deleted' => true]);
    }
}
