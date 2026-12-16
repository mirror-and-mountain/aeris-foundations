<?php

namespace MM\Aeris\CustomerPortal\Controllers;

use Illuminate\Database\Eloquent\ModelNotFoundException;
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
use MM\Aeris\Support\Models;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class CustomerEnvironmentDomainController extends Controller
{
    /**
     * Show plan inclusion, verified choices and DNS instructions for one managed environment.
     *
     * @param  Request  $request  Authenticated owner or assigned site administrator.
     * @param  string  $organization  Organization identifier.
     * @param  string  $site  Hosting plan's site.
     * @param  int  $environment  Exact environment identifier.
     * @return View Environment-specific domain setup.
     */
    public function show(Request $request, string $organization, string $site, int $environment): View
    {
        $access = app(CustomerAccess::class);
        $membership = $access->membership($request, $organization);
        abort_unless($access->canManage($membership), 403);
        $record = $access->sites($membership)->with('environments', 'rootEnvironment')->findOrFail($site);
        $instance = $record->environments()->findOrFail($environment);
        $billing = PortalSiteRequest::where('organization_id', $organization)->where('site_id', $site)->first();
        $included = $billing === null || app(CustomerDomainEntitlements::class)->included($billing->plan_snapshot, $instance->name);
        $operations = app(SiteEnvironmentOperations::class);
        $resources = CloudflareHostname::with('domain')->where('site_environment_id', $instance->id)->get();

        return view('aeris::customer.environment-domain', [
            'organization' => $membership->organization, 'site' => $record, 'environment' => $instance,
            'isOwner' => $membership->role === 'owner',
            'complimentarySite' => $billing === null,
            'included' => $included, 'billingActive' => $billing === null || $billing->subscription?->billing_status === 'active',
            'canChangeAddress' => $operations->canChangeAddress($record),
            'domains' => $operations->availableCustomDomains($record)->filter(fn ($domain) => $domain->cloudflareHostname === null
                || $domain->cloudflareHostname->site_environment_id === $instance->id),
            'resources' => $resources, 'addresses' => $operations->managedAddressOptions($instance, true),
        ]);
    }

    /**
     * Remove an unused prepared connection after returning to the managed address.
     *
     * @param  Request  $request  Authenticated owner or assigned site administrator and hostname confirmation.
     * @param  string  $organization  Organization identifier.
     * @param  string  $site  Owning site identifier.
     * @param  int  $environment  Exact environment identifier.
     * @param  int  $domain  Prepared claim identifier.
     * @return RedirectResponse Confirmed cleanup or explicit retained uncertainty.
     */
    public function destroy(Request $request, string $organization, string $site, int $environment, int $domain): RedirectResponse
    {
        $data = $request->validate(['confirmation' => ['required', 'string']]);
        $authorize = function () use ($request, $organization, $site, $environment, $domain) {
            $access = app(CustomerAccess::class);
            $org = Models::organization()::query()->lockForUpdate()->findOrFail($organization);
            $membership = $access->membership($request, $organization);
            abort_unless($access->canManage($membership), 403);
            $record = $access->sites($membership)->findOrFail($site);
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
        } catch (HttpExceptionInterface|ModelNotFoundException $exception) {
            throw $exception;
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['domain' => $exception->getMessage()]);
        }

        return back()->with('status', Copy::text('pages.customer-portals.domain-connection-removed'));
    }
}
