<?php

namespace MM\Aeris\CustomerPortal\Controllers;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use MM\Aeris\CustomerPortal\Services\CustomerAccess;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareApi;
use MM\Aeris\Organizations\Services\DomainDns;
use MM\Aeris\Organizations\Services\OrganizationDomainClaims;
use MM\Aeris\Organizations\Services\RemoveOrganizationDomain;
use MM\Aeris\Support\Copy;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class CustomerDomainController extends Controller
{
    /**
     * Show an owner's organization-wide ownership challenges.
     *
     * @param  Request  $request  Authenticated customer.
     * @param  string  $organization  Organization identifier.
     * @param  CustomerAccess  $access  Membership boundary.
     * @return View Domain verification page.
     */
    public function index(Request $request, string $organization, CustomerAccess $access): View
    {
        $membership = $access->membership($request, $organization, true);

        return view('aeris::customer.domains', [
            'organization' => $membership->organization,
            'membership' => $membership,
            'domains' => $membership->organization->domains()->with('cloudflareHostname')->orderBy('hostname')->get(),
            'automaticDomains' => app(CloudflareApi::class)->automaticDomains(),
        ]);
    }

    /**
     * Start an ownership challenge for the customer's organization.
     *
     * @param  Request  $request  Submitted domain name.
     * @param  string  $organization  Organization identifier.
     * @param  CustomerAccess  $access  Membership boundary.
     * @param  OrganizationDomainClaims  $claims  Shared ownership challenge service.
     * @return RedirectResponse Domain verification page.
     */
    public function store(Request $request, string $organization, CustomerAccess $access, OrganizationDomainClaims $claims): RedirectResponse
    {
        $access->membership($request, $organization, true);
        $data = $request->validate(['hostname' => ['required', 'string', 'max:233']]);
        $claims->create($data['hostname'], fn () => $access->lockOwner($request, $organization));

        return redirect()->route('customer.domains.index', $organization)
            ->with('status', Copy::text('messages.domains.management.domain-added-publish-its-txt-challenge-to'));
    }

    /**
     * Verify ownership without implying DNS routing or certificate readiness.
     *
     * @param  Request  $request  Authenticated customer.
     * @param  string  $organization  Organization identifier.
     * @param  int  $domain  Organization-scoped claim identifier.
     * @param  CustomerAccess  $access  Membership boundary.
     * @param  OrganizationDomainClaims  $claims  Shared ownership challenge service.
     * @param  DomainDns  $dns  DNS resolver.
     * @return RedirectResponse Ownership check result.
     */
    public function verify(Request $request, string $organization, int $domain, CustomerAccess $access, OrganizationDomainClaims $claims, DomainDns $dns): RedirectResponse
    {
        $access->membership($request, $organization, true);
        try {
            $result = $claims->verify($domain, fn () => $access->lockOwner($request, $organization), $dns);
        } catch (ModelNotFoundException $exception) {
            throw $exception;
        } catch (HttpExceptionInterface $exception) {
            throw $exception;
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['domain' => $exception->getMessage()]);
        }
        if (! $result['matched']) {
            return back()->withErrors(['domain' => Copy::text('pages.organizations.domains.ownership-check-pending', [
                'name' => '_aeris-verification.'.$result['claim']->hostname,
            ])]);
        }

        return back()->with('status', Copy::text('messages.domains.management.domain-ownership-verified-dns-routing-and-tls'));
    }

    /**
     * Remove an unused claim without touching an existing provider resource.
     *
     * @param  Request  $request  Authenticated customer.
     * @param  string  $organization  Organization identifier.
     * @param  int  $domain  Organization-scoped claim identifier.
     * @param  CustomerAccess  $access  Membership boundary.
     * @param  RemoveOrganizationDomain  $remover  Domain removal service.
     * @return RedirectResponse Removal result.
     */
    public function destroy(Request $request, string $organization, int $domain, CustomerAccess $access, RemoveOrganizationDomain $remover): RedirectResponse
    {
        $access->membership($request, $organization, true);
        $remover->removeUnprepared($domain, fn () => $access->lockOwner($request, $organization));

        return back()->with('status', Copy::text('pages.organizations.domains.removed'));
    }
}
