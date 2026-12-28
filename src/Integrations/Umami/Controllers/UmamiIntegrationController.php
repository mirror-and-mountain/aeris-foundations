<?php

namespace MM\Aeris\Integrations\Umami\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MM\Aeris\Analytics\Jobs\ReconcileAnalytics;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Integrations\Models\Integration;
use MM\Aeris\Integrations\Umami\Services\Umami;
use MM\Aeris\Support\Copy;

class UmamiIntegrationController extends Controller
{
    /**
     * Show the Umami connection without disclosing the administrator password.
     *
     * @param  Umami  $umami  Resolved Umami connection.
     * @return View
     */
    public function show(Umami $umami): View
    {
        $integration = Integration::where('provider', 'umami')->first();
        $credentials = $umami->credentials();

        return view('aeris::integrations.umami.show', [
            'integration' => $integration,
            'source' => $credentials['source'] ?? 'none',
            'credentials' => $credentials === null ? null : array_diff_key($credentials, ['password' => true]),
        ]);
    }

    /**
     * Save the Umami addresses and encrypted administrator password; a blank password keeps the saved one.
     *
     * @param  Request  $request  Operator input.
     * @return RedirectResponse
     */
    public function update(Request $request): RedirectResponse
    {
        $password = $request->input('password');
        unset($request['password']);
        $data = validator($request->all() + ['password' => $password], [
            'url' => ['required', 'string', 'max:255'],
            'public_url' => ['required', 'string', 'max:255'],
            'username' => ['required', 'string', 'max:255'],
            'password' => ['nullable', 'string', 'max:255'],
        ])->validate();
        $url = rtrim(trim($data['url']), '/');
        $publicUrl = rtrim(trim($data['public_url']), '/');
        $username = trim($data['username']);
        if (! Umami::validInternalUrl($url)) {
            throw ValidationException::withMessages(['url' => Copy::text('pages.integrations.umami.invalid-url')]);
        }
        if (! Umami::validPublicUrl($publicUrl)) {
            throw ValidationException::withMessages(['public_url' => Copy::text('pages.integrations.umami.invalid-public-url')]);
        }
        if (! Umami::validUsername($username)) {
            throw ValidationException::withMessages(['username' => Copy::text('pages.integrations.umami.invalid-username')]);
        }

        DB::transaction(function () use ($data, $url, $publicUrl, $username): void {
            $integration = Integration::where('provider', 'umami')->lockForUpdate()->first()
                ?? new Integration(['provider' => 'umami']);
            $credentials = $integration->credentials ?? [];
            $password = (string) ($data['password'] ?? '');
            if ($password !== '') {
                if (! Umami::validPassword($password)) {
                    throw ValidationException::withMessages(['password' => Copy::text('pages.integrations.umami.invalid-password')]);
                }
                $credentials['password'] = $password;
            }
            if (! filled($credentials['password'] ?? null)) {
                throw ValidationException::withMessages(['password' => Copy::text('pages.integrations.umami.password-required')]);
            }
            $integration->fill([
                'enabled' => true,
                'credentials' => $credentials,
                'settings' => ['url' => $url, 'public_url' => $publicUrl, 'username' => $username],
            ])->saveOrFail();
        });
        ReconcileAnalytics::dispatch();

        return to_route('settings.integrations.umami')->with('status', Copy::text('pages.integrations.umami.saved'));
    }

    /**
     * Confirm Umami answers and accepts the administrator credentials.
     *
     * @param  Umami  $umami  Resolved Umami connection.
     * @return RedirectResponse
     */
    public function check(Umami $umami): RedirectResponse
    {
        $result = $umami->check();
        $integration = Integration::where('provider', 'umami')->first();
        if ($integration?->enabled) {
            $integration->forceFill(['settings' => array_replace($integration->settings ?? [], [
                'check_status' => $result['status'], 'checked_at' => now()->toIso8601String(),
            ])])->save();
        }
        if ($result['status'] === 'ready') {
            ReconcileAnalytics::dispatch();
        }

        return to_route('settings.integrations.umami')->with([
            'status' => Copy::text('pages.integrations.umami.checks.'.$result['status']),
            'status_type' => $result['status'] === 'ready' ? 'success' : 'warning',
        ]);
    }

    /**
     * Remove the saved connection; environment settings, when present, apply again.
     *
     * @return RedirectResponse
     */
    public function destroy(): RedirectResponse
    {
        Integration::where('provider', 'umami')->delete();
        ReconcileAnalytics::dispatch();

        return to_route('settings.integrations.umami')->with('status', Copy::text('pages.integrations.umami.disconnected'));
    }
}
