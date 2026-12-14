<?php

namespace MM\Aeris\CustomerPortal\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use MM\Aeris\CustomerPortal\Models\PortalSiteRequest;
use MM\Aeris\CustomerPortal\Services\CustomerAccess;
use MM\Aeris\CustomerPortal\Services\CustomerDomainEntitlements;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareHostname;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareHostnameManager;
use MM\Aeris\Sites\Services\SiteEnvironmentOperations;
use MM\Aeris\Support\Copy;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class CustomerEnvironmentDomainController extends Controller
{
    /**
     * Show plan inclusion, verified choices and DNS instructions for one owned environment.
     *
     * @param  Request  $request  Authenticated owner.
     * @param  int  $organization  Organization identifier.
     * @param  int  $site  Hosting plan's site.
     * @param  int  $environment  Exact environment identifier.
     * @return View Environment-specific domain setup.
     */
    public function show(Request $request, int $organization, int $site, int $environment): View
    {
        $membership = app(CustomerAccess::class)->membership($request, $organization, true);
        $record = $membership->organization->sites()->with('environments', 'rootEnvironment')->findOrFail($site);
        $instance = $record->environments()->findOrFail($environment);
        $billing = PortalSiteRequest::where('organization_id', $organization)->where('site_id', $site)->first();
        $included = $billing !== null && app(CustomerDomainEntitlements::class)->included($billing->plan_snapshot, $instance->name);
        $operations = app(SiteEnvironmentOperations::class);
        $resources = CloudflareHostname::with('domain')->where('site_environment_id', $instance->id)->get();

        return view('aeris::customer.environment-domain', [
            'organization' => $membership->organization, 'site' => $record, 'environment' => $instance,
            'included' => $included, 'billingActive' => $billing?->billing_status === 'active',
            'canChangeAddress' => $operations->canChangeAddress($record),
            'domains' => $operations->availableCustomDomains($record)->filter(fn ($domain) => $domain->cloudflareHostname === null
                || $domain->cloudflareHostname->site_environment_id === $instance->id),
            'resources' => $resources, 'addresses' => $operations->managedAddressOptions($instance, true),
        ]);
    }

    /**
     * Remove an unused prepared connection after returning to the managed address.
     *
     * @param  Request  $request  Authenticated owner and hostname confirmation.
     * @param  int  $organization  Organization identifier.
     * @param  int  $site  Owning site identifier.
     * @param  int  $environment  Exact environment identifier.
     * @param  int  $domain  Prepared claim identifier.
     * @return RedirectResponse Confirmed cleanup or explicit retained uncertainty.
     */
    public function destroy(Request $request, int $organization, int $site, int $environment, int $domain): RedirectResponse
    {
        $data = $request->validate(['confirmation' => ['required', 'string']]);
        $authorize = function () use ($request, $organization, $site, $environment, $domain) {
            $org = app(CustomerAccess::class)->lockOwner($request, $organization);
            $record = $org->sites()->findOrFail($site);
            $instance = $record->environments()->lockForUpdate()->findOrFail($environment);
            app(SiteEnvironmentOperations::class)->assertSyncIdle($record);
            app(SiteEnvironmentOperations::class)->assertIdle($instance);
            $options = app(SiteEnvironmentOperations::class)->managedAddressOptions($instance);
            abort_unless(($options[$instance->url] ?? null) === 'vanity' && $instance->pending_url === null, 409);
            $org->domains()->whereHas('cloudflareHostname', fn ($query) => $query
                ->where('site_environment_id', $environment))->findOrFail($domain);

            return $org;
        };
        try {
            app(CloudflareHostnameManager::class)->delete($organization, $domain, $data['confirmation'], authorize: $authorize);
        } catch (HttpExceptionInterface $exception) {
            throw $exception;
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['domain' => $exception->getMessage()]);
        }

        return back()->with('status', Copy::text('pages.customer-portals.domain-connection-removed'));
    }
}
