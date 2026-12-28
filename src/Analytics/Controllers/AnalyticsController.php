<?php

namespace MM\Aeris\Analytics\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use MM\Aeris\Analytics\Models\AnalyticsAccount;
use MM\Aeris\Analytics\Services\AnalyticsAccess;
use MM\Aeris\Analytics\Services\AnalyticsReconciler;
use MM\Aeris\CustomerPortal\Services\CustomerAccess;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Integrations\Umami\Services\Umami;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Support\Copy;
use Throwable;

class AnalyticsController extends Controller
{
    private const HANDOFF_CACHE = 'aeris-analytics-handoff:';

    private const HANDOFF_SECONDS = 60;

    /**
     * Create the analytics dashboard controller.
     *
     * @param  Umami  $umami  Umami connection.
     * @param  AnalyticsAccess  $access  Analytics access policy.
     * @param  AnalyticsReconciler  $reconciler  Analytics reconciler.
     * @return void
     */
    public function __construct(private Umami $umami, private AnalyticsAccess $access, private AnalyticsReconciler $reconciler) {}

    /**
     * Open a production environment's analytics dashboard for an operator.
     *
     * @param  Request  $request  Authenticated operator.
     * @param  string  $organization  Organization identifier.
     * @param  string  $site  Site identifier.
     * @param  int  $environment  Environment identifier.
     * @return RedirectResponse
     */
    public function operator(Request $request, string $organization, string $site, int $environment): RedirectResponse
    {
        $record = Site::where('organization_id', $organization)->with('customerRequest.plan')->findOrFail($site);
        abort_if($this->access->operatorSiteLevel($request->user(), $record) === AnalyticsAccess::NONE, 403);

        return $this->open(AnalyticsAccount::OPERATOR, (int) $request->user()->id, $record, $record->environments()->findOrFail($environment));
    }

    /**
     * Open a production environment's analytics dashboard for a customer.
     *
     * @param  Request  $request  Authenticated customer.
     * @param  string  $organization  Organization identifier.
     * @param  string  $site  Site identifier.
     * @param  int  $environment  Environment identifier.
     * @param  CustomerAccess  $customers  Customer site boundary.
     * @return RedirectResponse
     */
    public function customer(Request $request, string $organization, string $site, int $environment, CustomerAccess $customers): RedirectResponse
    {
        $membership = $customers->membership($request, $organization);
        $record = $customers->sites($membership)->with('customerRequest.plan')->findOrFail($site);
        abort_if($this->access->customerLevel($membership) === AnalyticsAccess::NONE, 403);

        return $this->open(AnalyticsAccount::CUSTOMER, (int) $request->user('customer')->id, $record, $record->environments()->findOrFail($environment));
    }

    /**
     * Exchange a one-time handoff code for the dashboard session; called by the analytics proxy.
     *
     * @param  Request  $request  Proxied sign-in request.
     * @return JsonResponse
     */
    public function redeem(Request $request): JsonResponse
    {
        $code = $request->json('code');
        $payload = is_string($code) && preg_match('/\A[A-Za-z0-9]{43}\z/', $code) === 1
            ? Cache::pull(self::HANDOFF_CACHE.hash('sha256', $code)) : null;
        try {
            $session = is_string($payload) ? decrypt($payload) : null;
        } catch (Throwable) {
            $session = null;
        }
        if (! is_array($session) || ! is_string($session['token'] ?? null) || ! is_string($session['website'] ?? null)) {
            return response()->json(['error' => 'expired'], 404)->header('Cache-Control', 'no-store');
        }

        return response()->json(['token' => $session['token'], 'url' => '/websites/'.$session['website']])
            ->header('Cache-Control', 'no-store');
    }

    /**
     * Ensure the dashboard account and website exist, then hand the browser a one-time sign-in code.
     *
     * @param  string  $type  Account type: customer or operator.
     * @param  int  $id  Portal user or operator ID.
     * @param  Site  $site  Logical site.
     * @param  SiteEnvironment  $environment  Production environment.
     * @return RedirectResponse
     */
    private function open(string $type, int $id, Site $site, SiteEnvironment $environment): RedirectResponse
    {
        abort_unless($this->access->offered($site, $environment), 404);
        if (! $this->umami->available()) {
            return back()->withErrors(['analytics' => Copy::text('messages.analytics.unavailable')]);
        }
        try {
            $this->reconciler->provision($site, $environment);
            $environment->refresh();
            $account = $this->reconciler->syncAccount($type, $id, force: true, create: true);
            if ($account === null || $environment->analytics_website_id === null) {
                return back()->withErrors(['analytics' => Copy::text('messages.analytics.unavailable')]);
            }
            $token = $this->reconciler->token($account);
        } catch (Throwable $exception) {
            Log::warning('The analytics dashboard could not be opened.', ['site_id' => $site->id, 'error' => $exception->getMessage()]);

            return back()->withErrors(['analytics' => Copy::text('messages.analytics.unavailable')]);
        }
        $code = Str::random(43);
        Cache::put(self::HANDOFF_CACHE.hash('sha256', $code),
            encrypt(['token' => $token, 'website' => $environment->analytics_website_id]), self::HANDOFF_SECONDS);

        return redirect()->away($this->umami->publicUrl().'/aeris/sign-in#'.$code);
    }
}
