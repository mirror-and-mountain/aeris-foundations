<?php

namespace MM\Aeris\Http\Controllers;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MM\Aeris\Models\OrganizationDomain;
use MM\Aeris\Services\CloudflareApi;
use MM\Aeris\Services\CloudflareHostnameManager;
use MM\Aeris\Services\DomainDns;
use MM\Aeris\Services\EnvironmentHostnames;
use MM\Aeris\Services\OrganizationAccess;
use MM\Aeris\Services\RemoveOrganizationDomain;
use MM\Aeris\Support\Copy;
use RuntimeException;

class UserDomainController extends Controller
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

        return view('aeris::user.organization-domains', [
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
     * @return RedirectResponse The preparation result.
     */
    public function prepareCloudflare(Request $request, int $organization, int $domain, OrganizationAccess $access, CloudflareHostnameManager $manager): RedirectResponse
    {
        $data = $request->validate(['site_environment_id' => ['required', 'integer', 'min:1']]);
        try {
            $manager->prepare($organization, $domain, (int) $data['site_environment_id'], $access->actor($request));
        } catch (ModelNotFoundException $exception) {
            throw $exception;
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['domain' => $exception->getMessage().' Any unresolved reservation was retained.']);
        }

        return back()->with('status', Copy::text('messages.user-domain-controller.cloudflare-hostname-requested-check-its-validation-records-a67d4be'));
    }

    /**
     * Retrieve provider validation records for an authorized domain.
     *
     * @param  Request  $request  The authorized request.
     * @param  int  $organization  The organization identifier.
     * @param  int  $domain  The domain identifier.
     * @param  OrganizationAccess  $access  The organization authorization service.
     * @param  CloudflareHostnameManager  $manager  The DNS and certificate checker.
     * @return RedirectResponse The current validation instructions.
     */
    public function checkCloudflare(Request $request, int $organization, int $domain, OrganizationAccess $access, CloudflareHostnameManager $manager): RedirectResponse
    {
        $organization = $access->lockForManagement($organization, $access->actor($request));
        $claim = $organization->domains()->findOrFail($domain);
        try {
            $record = $manager->check($claim);
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['domain' => $exception->getMessage()]);
        }

        return back()->with('cloudflare_validation', ['domain_id' => $claim->id, 'result' => $record->validation])
            ->with('status', Copy::text('sites.environment-card.address-picker.'.($record->readyForUse() ? 'ready' : 'not-ready')))
            ->with('status_type', $record->readyForUse() ? 'success' : 'warning');
    }

    /**
     * Start a DNS ownership challenge without reserving the domain globally.
     *
     * @param  Request  $request
     * @param  int  $organization
     * @param  OrganizationAccess  $access
     * @param  EnvironmentHostnames  $hostnames
     * @return RedirectResponse
     */
    public function store(Request $request, int $organization, OrganizationAccess $access, EnvironmentHostnames $hostnames): RedirectResponse
    {
        $access->lockForManagement($organization, $access->actor($request));
        $data = $request->validate(['hostname' => ['required', 'string', 'max:233']]);
        $hostname = strtolower(trim($data['hostname']));
        if (! $hostnames->validBaseDomain($hostname)) {
            return back()->withErrors(['hostname' => Copy::text('messages.user-domain-controller.enter-a-valid-ascii-domain-name-f791319')])->withInput();
        }
        try {
            DB::transaction(function () use ($request, $organization, $access, $hostname): void {
                $organization = $access->lockForManagement($organization, $access->actor($request));
                if (! app(CloudflareApi::class)->automaticDomains()) {
                    throw ValidationException::withMessages(['hostname' => Copy::text('messages.user-domain-controller.custom-domains-require-a-connected-cloudflare-account-8737909')]);
                }
                if ($organization->domain_limit !== null && $organization->domains()->count() >= $organization->domain_limit) {
                    throw ValidationException::withMessages(['hostname' => Copy::text('messages.user-domain-controller.this-organization-has-reached-its-domain-limit-5e38c49')]);
                }
                $organization->domains()->create([
                    'hostname' => $hostname,
                    'verification_token' => bin2hex(random_bytes(32)),
                ]);
            });
        } catch (UniqueConstraintViolationException $exception) {
            report($exception);

            return back()->withErrors(['hostname' => Copy::text('messages.user-domain-controller.this-organization-already-has-a-claim-for-ea15e35')])->withInput();
        }

        return redirect()->route($request->routeIs('user.*') ? 'user.organizations.domains' : 'organizations.domains', $organization)->with('status', Copy::text('messages.user-domain-controller.domain-added-publish-its-txt-challenge-to-07c004b'));
    }

    /**
     * Verify a DNS challenge and atomically claim the exact domain.
     *
     * @param  Request  $request
     * @param  int  $organization
     * @param  int  $domain
     * @param  OrganizationAccess  $access
     * @param  DomainDns  $dns
     * @return RedirectResponse
     */
    public function verify(Request $request, int $organization, int $domain, OrganizationAccess $access, DomainDns $dns): RedirectResponse
    {
        $claim = DB::transaction(function () use ($request, $organization, $domain, $access): OrganizationDomain {
            $organization = $access->lockForManagement($organization, $access->actor($request));

            return $organization->domains()->findOrFail($domain);
        });
        try {
            $records = $dns->txtRecords('_aeris-verification.'.$claim->hostname);
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['domain' => $exception->getMessage()]);
        }
        $expected = 'aeris-domain-verification='.$claim->verification_token;
        if (! in_array($expected, $records, true)) {
            return back()->withErrors(['domain' => Copy::text('user.organization-domains.ownership-check-pending', ['name' => '_aeris-verification.'.$claim->hostname])]);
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

            return back()->withErrors(['domain' => Copy::text('messages.user-domain-controller.this-exact-domain-is-already-verified-by-6706ec8')]);
        }

        return back()->with('status', Copy::text('messages.user-domain-controller.domain-ownership-verified-dns-routing-and-tls-233d72f'));
    }

    /**
     * Remove an unused domain after confirmed managed-hostname cleanup.
     *
     * @param  Request  $request
     * @param  int  $organization
     * @param  int  $domain
     * @param  RemoveOrganizationDomain  $remover
     * @return RedirectResponse
     */
    public function destroy(Request $request, int $organization, int $domain, RemoveOrganizationDomain $remover, OrganizationAccess $access): RedirectResponse
    {
        $remover->remove($organization, $domain, $access->actor($request));

        return back()->with('status', Copy::text('user.organization-domains.removed'));
    }
}
