<?php

namespace MM\Aeris\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MM\Aeris\Models\PortalSetting;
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
            'palettes' => PortalSetting::PALETTES,
        ]);
    }

    /**
     * Show the portal-wide feature settings.
     */
    public function features(): View
    {
        return view('aeris::settings.edit', [
            'settings' => PortalSetting::current(),
            'palettes' => PortalSetting::PALETTES,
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
                'palette' => ['required', Rule::in(array_keys(PortalSetting::PALETTES))],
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
        try {
            $data = $request->validate([
                'organizations_enabled' => ['required', Rule::in(['default', 'enabled', 'disabled'])],
                'users_enabled' => ['sometimes', 'required', Rule::in(['default', 'enabled', 'disabled'])],
                'local_site_creation_enabled' => ['sometimes', 'required', Rule::in(['default', 'enabled', 'disabled'])],
            ]);
        } catch (ValidationException $exception) {
            throw $exception->redirectTo(route('settings.features'));
        }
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

        return redirect()->route('settings.features')->with('status', 'Feature settings saved.');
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
