<?php

namespace MM\Aeris\Http\Controllers;

use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use MM\Aeris\Models\PortalSetting;
use MM\Aeris\Services\EnvironmentHostnames;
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
        $settings = PortalSetting::current();
        $baseDomain = $settings->baseDomain();
        $hostnames = app(EnvironmentHostnames::class);
        $validBaseDomain = is_string($baseDomain) && $hostnames->validBaseDomain($baseDomain);

        return view('aeris::settings.edit', [
            'settings' => $settings,
            'palettes' => PortalSetting::PALETTES,
            'baseDomain' => $baseDomain,
            'domainExamples' => $validBaseDomain && strlen('stage.example.'.$baseDomain) <= 253 ? [
                'Development' => $hostnames->forSite('example', 'development', $baseDomain),
                'Staging' => $hostnames->forSite('example', 'staging', $baseDomain),
                'Production' => $hostnames->forSite('example', 'production', $baseDomain),
            ] : [],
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
        $data = $request->validate([
            'portal_name' => ['required', 'string', 'max:80'],
            'palette' => ['required', Rule::in(array_keys(PortalSetting::PALETTES))],
            'logo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048', 'dimensions:max_width=4096,max_height=4096', 'prohibited_if:remove_logo,1'],
            'remove_logo' => ['nullable', 'boolean'],
        ]);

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
        $settings->palette = $data['palette'];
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
     * Save the portal-wide feature overrides.
     *
     * @param  Request  $request  The management feature choices.
     * @return RedirectResponse The result notice.
     */
    public function updateFeatures(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'organizations_enabled' => ['required', Rule::in(['default', 'enabled', 'disabled'])],
            'users_enabled' => ['sometimes', 'required', Rule::in(['default', 'enabled', 'disabled'])],
            'local_site_creation_enabled' => ['sometimes', 'required', Rule::in(['default', 'enabled', 'disabled'])],
        ]);
        $settings = PortalSetting::current();
        $settings->id = 1;
        $settings->organizations_enabled = match ($data['organizations_enabled']) {
            'enabled' => true,
            'disabled' => false,
            'default' => null,
        };
        if (array_key_exists('users_enabled', $data)) {
            $settings->users_enabled = match ($data['users_enabled']) {
                'enabled' => true,
                'disabled' => false,
                'default' => null,
            };
        }
        if (array_key_exists('local_site_creation_enabled', $data)) {
            $settings->local_site_creation_enabled = match ($data['local_site_creation_enabled']) {
                'enabled' => true,
                'disabled' => false,
                'default' => null,
            };
        }
        $settings->saveOrFail();

        return redirect()->route('settings.edit')->with('status', 'Feature settings saved.');
    }

    /**
     * Save the optional portal-wide base domain.
     *
     * @param  Request  $request
     * @param  EnvironmentHostnames  $hostnames
     * @return RedirectResponse
     */
    public function updateDomain(Request $request, EnvironmentHostnames $hostnames): RedirectResponse
    {
        if (is_string($request->input('base_domain'))) {
            $request->merge(['base_domain' => strtolower(trim($request->input('base_domain')))]);
        }
        $data = $request->validate([
            'base_domain' => ['nullable', 'string', 'max:253', function (string $attribute, mixed $value, Closure $fail) use ($hostnames): void {
                if (! is_string($value) || ! $hostnames->validBaseDomain($value)) {
                    $fail('Use a valid ASCII base domain, such as sites.example.com.');
                }
            }],
        ]);
        $settings = PortalSetting::current();
        $settings->id = 1;
        $settings->base_domain = $data['base_domain'] ?? null;
        $settings->saveOrFail();

        return redirect()->route('settings.edit')->with('status', 'Domain settings saved. DNS and ingress have not been configured.');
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
