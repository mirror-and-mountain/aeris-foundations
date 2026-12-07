<?php

namespace MM\Aeris\Demos\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Services\CreateLocalSite;
use MM\Aeris\Sites\Services\LocalSiteRegistry;
use MM\Aeris\Support\Copy;

class DemoSettingsController extends Controller
{
    /**
     * Provision the singleton source outside the authorization transaction.
     *
     * @param  Request  $request  Source creation request.
     * @param  CreateLocalSite  $creator  Site creation service.
     * @param  LocalSiteRegistry  $registry  Worker confirmation service.
     * @return RedirectResponse
     */
    public function createSource(Request $request, CreateLocalSite $creator, LocalSiteRegistry $registry): RedirectResponse
    {
        $input = $request->all();
        $request->request->remove('theme_repository');
        try {
            $creator->create($input, $registry, true);
        } catch (ValidationException $exception) {
            return redirect()->route('settings.demo')->withErrors($exception->errors());
        }

        return redirect()->route('settings.demo')->with('status', Copy::text('messages.shared.runtime.site-provisioning-started'));
    }

    /**
     * Show the lifetime and database reset settings.
     *
     * @return View
     */
    public function edit(): View
    {
        $settings = PortalSetting::current();
        abort_unless($settings->demo_site_enabled, 404);

        return view('aeris::settings.demo', [
            'settings' => $settings,
            'source' => $settings->demo_source_site_id ? Site::findOrFail($settings->demo_source_site_id) : null,
        ]);
    }

    /**
     * Save demo expiration and exact database table names.
     *
     * @param  Request  $request  Operator settings.
     * @return RedirectResponse
     */
    public function update(Request $request): RedirectResponse
    {
        $settings = PortalSetting::current();
        abort_unless($settings->demo_site_enabled, 404);
        $data = $request->validate([
            'demo_lifetime_seconds' => ['required', 'integer', 'between:1,9223372036'],
            'demo_reset_tables' => ['nullable', 'string', 'max:33000'],
        ]);
        $tables = preg_split('/\R/', $data['demo_reset_tables'] ?? '') ?: [];
        $tables = array_values(array_filter(array_map('trim', $tables), fn (string $table): bool => $table !== ''));
        if (count($tables) > 500 || count(array_unique($tables)) !== count($tables)) {
            throw ValidationException::withMessages(['demo_reset_tables' => Copy::text('pages.settings.demo.invalid-tables')]);
        }
        foreach ($tables as $table) {
            if (! preg_match('/\A[A-Za-z0-9_]{1,64}\z/', $table)) {
                throw ValidationException::withMessages(['demo_reset_tables' => Copy::text('pages.settings.demo.invalid-tables')]);
            }
        }
        $settings->demo_lifetime_seconds = (int) $data['demo_lifetime_seconds'];
        $settings->demo_reset_tables = $tables;
        $settings->saveOrFail();

        return redirect()->route('settings.demo')->with('status', Copy::text('pages.settings.demo.saved'));
    }
}
