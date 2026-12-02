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
use MM\Aeris\Services\CloudflareStatus;
use MM\Aeris\Services\DomainDns;
use MM\Aeris\Services\EnvironmentHostnames;
use MM\Aeris\Services\OrganizationAccess;
use MM\Aeris\Services\RemoveOrganizationDomain;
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

        return back()->with('status', 'Cloudflare hostname requested. Check its validation records and configure DNS before confirming a site address change.');
    }

    /**
     * Retrieve provider validation records for an authorized domain.
     *
     * @param  Request  $request  The authorized request.
     * @param  int  $organization  The organization identifier.
     * @param  int  $domain  The domain identifier.
     * @param  OrganizationAccess  $access  The organization authorization service.
     * @param  CloudflareStatus  $status  The provider status reader.
     * @return RedirectResponse The current validation instructions.
     */
    public function checkCloudflare(Request $request, int $organization, int $domain, OrganizationAccess $access, CloudflareStatus $status): RedirectResponse
    {
        $organization = $access->lockForManagement($organization, $access->actor($request));
        $claim = $organization->domains()->findOrFail($domain);
        $record = $claim->cloudflareHostname()->where('state', 'recorded')->whereNotNull('remote_id')->firstOrFail();
        try {
            $result = $status->hostname($record->remote_id, $record->zone_id);
            if ($result['hostname'] !== $claim->hostname
                || ($record->target_hostname !== null && $result['origin'] !== $record->target_hostname)) {
                throw new RuntimeException('Cloudflare returned a different hostname or origin. Inspect the resource before proceeding.');
            }
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['domain' => $exception->getMessage()]);
        }

        return back()->with('cloudflare_validation', ['domain_id' => $claim->id, 'result' => $result]);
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
            return back()->withErrors(['hostname' => 'Enter a valid ASCII domain name.'])->withInput();
        }
        try {
            DB::transaction(function () use ($request, $organization, $access, $hostname): void {
                $organization = $access->lockForManagement($organization, $access->actor($request));
                if ($organization->domain_limit !== null && $organization->domains()->count() >= $organization->domain_limit) {
                    throw ValidationException::withMessages(['hostname' => 'This organization has reached its domain limit. Contact your portal operator.']);
                }
                $organization->domains()->create([
                    'hostname' => $hostname,
                    'verification_token' => bin2hex(random_bytes(32)),
                ]);
            });
        } catch (UniqueConstraintViolationException $exception) {
            report($exception);

            return back()->withErrors(['hostname' => 'This organization already has a claim for that domain.'])->withInput();
        }

        return redirect()->route($request->routeIs('user.*') ? 'user.organizations.domains' : 'organizations.domains', $organization)->with('status', 'Domain added. Publish its TXT challenge to verify ownership.');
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
            return back()->withErrors(['domain' => 'The DNS TXT challenge was not found. Check the record and allow time for DNS propagation.']);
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

            return back()->withErrors(['domain' => 'This exact domain is already verified by another organization.']);
        }

        return back()->with('status', 'Domain ownership verified. DNS routing and TLS are not configured.');
    }

    /**
     * Remove a domain claim without modifying DNS or external resources.
     *
     * @param  Request  $request
     * @param  int  $organization
     * @param  int  $domain
     * @param  RemoveOrganizationDomain  $remover
     * @return RedirectResponse
     */
    public function destroy(Request $request, int $organization, int $domain, RemoveOrganizationDomain $remover): RedirectResponse
    {
        $remover->remove($organization, $domain, $request->user('web'));

        return back()->with('status', 'Domain claim removed. DNS and external resources were not changed.');
    }
}
