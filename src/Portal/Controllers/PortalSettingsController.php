<?php

namespace MM\Aeris\Portal\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MM\Aeris\CustomerPortal\Services\CustomerSsh;
use MM\Aeris\CustomerPortal\Services\Stripe;
use MM\Aeris\Demos\Services\DemoFeature;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Portal\Services\InstanceCurrency;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\Models;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PortalSettingsController extends Controller
{
    /**
     * Show the portal branding settings.
     *
     * @return View
     */
    public function edit(): View
    {
        return view('aeris::settings.edit', [
            'settings' => PortalSetting::current(),
            'instanceCurrency' => app(InstanceCurrency::class)->current(),
        ]);
    }

    /**
     * Save the instance-wide billing currency before any sale.
     *
     * @param  Request  $request  Operator input.
     * @param  InstanceCurrency  $currency  Currency policy.
     * @return RedirectResponse
     */
    public function updateCurrency(Request $request, InstanceCurrency $currency): RedirectResponse
    {
        try {
            $data = $request->validate(['currency' => ['required', 'string', 'regex:/\A[A-Za-z]{3}\z/'],
                'expected_currency' => ['required', 'string', 'regex:/\A[A-Z]{3}\z/']]);
            $currency->change(strtoupper($data['currency']), $data['expected_currency']);
        } catch (ValidationException $exception) {
            throw $exception->redirectTo(route('settings.edit'));
        }

        return redirect()->route('settings.edit')->with('status', Copy::text('pages.instance-currency.saved'));
    }

    /**
     * Show the portal-wide feature settings.
     */
    public function features(): View
    {
        return view('aeris::settings.edit', [
            'settings' => PortalSetting::current(),
            'activeTab' => 'features',
        ]);
    }

    /**
     * Save the portal branding and replace or remove its logo when requested.
     *
     * @param  Request  $request
     * @return RedirectResponse
     */
    public function update(Request $request): RedirectResponse
    {
        try {
            $data = $request->validate([
                'portal_name' => ['required', 'string', 'max:80'],
                'support_email' => ['nullable', 'string', 'email:rfc', 'max:254'],
                'support_url' => ['nullable', 'string', 'url:http,https', 'max:2048'],
                'logo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048', 'dimensions:max_width=4096,max_height=4096', 'prohibited_if:remove_logo,1'],
                'remove_logo' => ['nullable', 'boolean'],
            ]);
        } catch (ValidationException $exception) {
            throw $exception->redirectTo(route('settings.edit'));
        }

        $settings = PortalSetting::current();
        $oldLogo = $settings->logo_path;
        $newLogo = null;
        if ($request->hasFile('logo')) {
            $newLogo = $request->file('logo')->store('branding', 'local');
            if ($newLogo === false) {
                throw new RuntimeException('Unable to store the portal logo.');
            }
        }

        $settings->id = 1;
        $settings->portal_name = $data['portal_name'];
        if (array_key_exists('support_email', $data)) {
            $settings->support_email = $data['support_email'];
        }
        if (array_key_exists('support_url', $data)) {
            $settings->support_url = $data['support_url'];
        }
        $settings->logo_path = $newLogo ?? ($request->boolean('remove_logo') ? null : $oldLogo);

        $saved = false;
        try {
            if (! $settings->save()) {
                throw new RuntimeException('Unable to save portal settings.');
            }
            $saved = true;
        } finally {
            if (! $saved && $newLogo !== null) {
                $this->deleteLogo($newLogo);
            }
        }

        if ($oldLogo !== null && $oldLogo !== $settings->logo_path) {
            $this->deleteLogo($oldLogo);
        }

        return redirect()->route('settings.edit')->with('status', 'Portal settings saved.');
    }

    /**
     * Save portal-wide security requirements for management users.
     *
     * @param  Request  $request  The security choices.
     * @return RedirectResponse The result notice.
     */
    public function updateSecurity(Request $request): RedirectResponse
    {
        try {
            $data = $request->validate(['management_require_mfa' => ['required', 'boolean']]);
        } catch (ValidationException $exception) {
            throw $exception->redirectTo(route('settings.edit'));
        }
        $settings = PortalSetting::current();
        $settings->id = 1;
        $settings->management_require_mfa = (bool) $data['management_require_mfa'];
        $settings->saveOrFail();

        return redirect()->route('settings.edit')->with('status', Copy::text('messages.settings.security-saved'));
    }

    /**
     * Save the portal-wide feature overrides.
     *
     * @param  Request  $request  The management feature choices.
     * @return RedirectResponse The result notice.
     */
    public function updateFeatures(Request $request): RedirectResponse
    {
        try {
            $data = $request->validate([
                'demo_site_enabled' => ['sometimes', 'required', Rule::in(['enabled', 'disabled'])],
                'customer_portals_enabled' => ['sometimes', 'required', Rule::in(['enabled', 'disabled'])],
                'wordpress_hosting_enabled' => ['sometimes', 'required', Rule::in(['enabled', 'disabled'])],
            ]);
            $hostingEnabled = isset($data['wordpress_hosting_enabled'])
                ? $data['wordpress_hosting_enabled'] === 'enabled' : (PortalSetting::current()->wordpress_hosting_enabled ?? true);
            $demoEnabled = isset($data['demo_site_enabled'])
                ? $data['demo_site_enabled'] === 'enabled' : (bool) PortalSetting::current()->demo_site_enabled;
            if (! $hostingEnabled && $demoEnabled) {
                throw ValidationException::withMessages(['wordpress_hosting_enabled' => Copy::text('pages.services.wordpress-hosting.demo-requires-hosting')]);
            }
            if (($data['demo_site_enabled'] ?? null) === 'enabled') {
                app(DemoFeature::class)->assertCloudflareReady();
            }
            if (($data['customer_portals_enabled'] ?? null) === 'enabled' && ! PortalSetting::current()->customer_portals_enabled
                && ! app(Stripe::class)->configured()) {
                throw ValidationException::withMessages(['customer_portals_enabled' => Copy::text('messages.customer-portals.stripe-required')]);
            }
        } catch (ValidationException $exception) {
            throw $exception->redirectTo(route('settings.features'));
        }
        $settings = PortalSetting::current();
        $settings->id = 1;
        if (array_key_exists('demo_site_enabled', $data)) {
            $settings->demo_site_enabled = $data['demo_site_enabled'] === 'enabled';
        }
        if (array_key_exists('customer_portals_enabled', $data)) {
            $settings->customer_portals_enabled = $data['customer_portals_enabled'] === 'enabled';
        }
        if (array_key_exists('wordpress_hosting_enabled', $data)) {
            $settings->wordpress_hosting_enabled = $data['wordpress_hosting_enabled'] === 'enabled';
        }
        $settings->saveOrFail();
        if (array_key_exists('customer_portals_enabled', $data) && ! $settings->customer_portals_enabled) {
            $ssh = app(CustomerSsh::class);
            $failed = false;
            foreach (Models::organization()::where('allow_customer_ssh', true)->pluck('id') as $id) {
                $ids = DB::transaction(function () use ($id, $ssh): array {
                    Models::organization()::whereKey($id)->lockForUpdate()->firstOrFail();

                    return $ssh->markOrganization($id);
                });
                foreach ($ids as $environmentId) {
                    $failed = ! $ssh->reconcile($environmentId) || $failed;
                }
            }
            if ($failed) {
                return redirect()->route('settings.features')->withErrors(['ssh' => 'Customer Services were disabled, but SSH revocation is still pending on one or more workers.']);
            }
        }

        return redirect()->route('settings.features')->with('status', 'Feature settings saved.');
    }

    /**
     * Show log retention settings separately from the log viewer.
     *
     * @return View
     */
    public function logs(): View
    {
        return view('aeris::settings.logs', ['settings' => PortalSetting::current()]);
    }

    /**
     * Save the retention period while serializing with scheduled cleanup.
     *
     * @param  Request  $request  Validated operator request.
     * @return RedirectResponse
     */
    public function updateLogs(Request $request): RedirectResponse
    {
        try {
            $data = $request->validate(['log_retention_days' => ['required', 'integer', 'between:1,3650']]);
        } catch (ValidationException $exception) {
            throw $exception->redirectTo(route('settings.logs'));
        }
        Cache::lock('portal-log-retention', 1200)->block(5, function () use ($data): void {
            $settings = PortalSetting::current();
            $settings->id = 1;
            $settings->log_retention_days = (int) $data['log_retention_days'];
            $settings->saveOrFail();
        });

        return redirect()->route('settings.logs')->with('status', 'Log settings saved.');
    }

    /**
     * Serve the current logo through the local portal security boundary.
     *
     * @return StreamedResponse
     */
    public function logo(): StreamedResponse
    {
        $path = PortalSetting::current()->logo_path;
        abort_if($path === null, 404);
        if (! Storage::disk('local')->exists($path)) {
            Log::error('The configured portal logo is missing.', ['path' => $path]);
            abort(404);
        }

        return Storage::disk('local')->response($path, headers: [
            'Cache-Control' => 'private, no-store',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Remove a replaced logo and report storage failures.
     *
     * @param  string  $path
     * @return void
     */
    private function deleteLogo(string $path): void
    {
        if (! Storage::disk('local')->delete($path)) {
            Log::error('Could not remove a previous portal logo.', ['path' => $path]);
        }
    }
}
