<?php

namespace MM\Aeris\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MM\Aeris\Models\CloudflareDeployment;
use MM\Aeris\Models\Integration;
use MM\Aeris\Models\WorkerConnection;
use MM\Aeris\Services\CloudflareApi;
use MM\Aeris\Services\CloudflareOperationException;
use MM\Aeris\Services\EnvironmentHostnames;

class IntegrationController extends Controller
{
    /**
     * List supported optional service integrations.
     *
     * @return View The integration directory.
     */
    public function index(): View
    {
        return view('aeris::integrations.index', ['cloudflare' => Integration::where('provider', 'cloudflare')->first()]);
    }

    /**
     * Display account settings without exposing saved credentials.
     *
     * @return View The Cloudflare integration form.
     */
    public function cloudflare(): View
    {
        return view('aeris::integrations.cloudflare', [
            'integration' => Integration::where('provider', 'cloudflare')->first(),
            'deployments' => CloudflareDeployment::with('routes')->get(),
            'workers' => WorkerConnection::orderBy('name')->get(['id', 'name']),
        ]);
    }

    /**
     * Store encrypted credentials and explicit automatic-routing preferences.
     *
     * @param  Request  $request  The management request.
     * @param  EnvironmentHostnames  $hostnames  The DNS name validator.
     * @return RedirectResponse The result notice.
     */
    public function saveCloudflare(Request $request, EnvironmentHostnames $hostnames): RedirectResponse
    {
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'token' => ['nullable', 'string', 'max:4096', 'not_regex:/[\x00-\x20\x7f]/'],
            'write_token' => ['nullable', 'string', 'max:4096', 'not_regex:/[\x00-\x20\x7f]/'],
            'account_id' => ['required_if:enabled,1', 'nullable', 'regex:/\A[a-f0-9]{32}\z/i'],
            'zone_id' => ['required_if:enabled,1', 'nullable', 'regex:/\A[a-f0-9]{32}\z/i'],
            'base_domain' => ['nullable', 'string', 'max:253'],
            'automatic_domains' => ['required', 'boolean'],
        ]);
        if (filled($data['base_domain'] ?? null) && ! $hostnames->validBaseDomain($data['base_domain'])) {
            throw ValidationException::withMessages(['base_domain' => 'Enter a lowercase ASCII domain in the selected Cloudflare zone.']);
        }
        if ($request->boolean('automatic_domains') && (! $request->boolean('enabled') || blank($data['base_domain'] ?? null))) {
            throw ValidationException::withMessages(['automatic_domains' => 'Enable Cloudflare and configure a base domain before enabling automatic domains.']);
        }
        $integration = Integration::firstOrNew(['provider' => 'cloudflare']);
        $credentials = $integration->credentials ?? [];
        foreach (['token', 'write_token'] as $key) {
            if (filled($data[$key] ?? null)) {
                $credentials[$key] = $data[$key];
            }
        }
        if ($request->boolean('enabled') && blank($credentials['token'] ?? null)) {
            throw ValidationException::withMessages(['token' => 'Enter a Cloudflare API token.']);
        }
        $credentials['write_token'] = $credentials['write_token'] ?? $credentials['token'] ?? null;
        if ($integration->exists && CloudflareDeployment::exists()
            && (($integration->settings['account_id'] ?? null) !== ($data['account_id'] ?? null)
                || ($integration->settings['zone_id'] ?? null) !== ($data['zone_id'] ?? null))) {
            throw ValidationException::withMessages(['account_id' => 'Remove managed tunnels and routes before changing the Cloudflare account or zone.']);
        }
        $integration->fill([
            'enabled' => $request->boolean('enabled'),
            'credentials' => $credentials,
            'settings' => [
                'account_id' => strtolower($data['account_id'] ?? ''),
                'zone_id' => strtolower($data['zone_id'] ?? ''),
                'base_domain' => $data['base_domain'] ?? null,
                'automatic_domains' => $request->boolean('automatic_domains'),
                'instance_id' => $integration->settings['instance_id'] ?? (string) Str::uuid(),
            ],
        ])->saveOrFail();

        return back()->with('status', 'Cloudflare integration saved. Existing DNS and unmanaged tunnels were not changed.');
    }

    /**
     * Verify account and zone access without performing provider mutations.
     *
     * @param  CloudflareApi  $api  The configured provider client.
     * @return RedirectResponse The connection result.
     */
    public function checkCloudflare(CloudflareApi $api): RedirectResponse
    {
        try {
            $account = $api->identifier($api->setting('account_id'), '/\A[a-f0-9]{32}\z/i');
            $zone = $api->identifier($api->setting('zone_id'), '/\A[a-f0-9]{32}\z/i');
            $result = $api->request('GET', "/zones/$zone");
            $base = $api->setting('base_domain');
            if (($result['id'] ?? null) !== $zone || ($result['account']['id'] ?? null) !== $account
                || ! is_string($result['name'] ?? null)
                || (filled($base) && $base !== $result['name'] && ! str_ends_with($base, '.'.$result['name']))) {
                throw new CloudflareOperationException('The zone, account and configured base domain do not match.');
            }
        } catch (CloudflareOperationException $exception) {
            report($exception);

            return back()->withErrors(['integration' => $exception->getMessage()]);
        }

        return back()->with('status', 'Cloudflare zone access verified. Tunnel and DNS write permissions are checked when those operations run.');
    }
}
