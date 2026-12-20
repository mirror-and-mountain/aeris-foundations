<?php

namespace MM\Aeris\Integrations\GitHub\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Integrations\GitHub\Services\GitHubApp;
use MM\Aeris\Integrations\GitHub\Services\InfrastructureActions;
use MM\Aeris\Integrations\Models\Integration;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Services\WorkerPools;

class GitHubIntegrationController extends Controller
{
    /**
     * Show the GitHub App settings and provisioning connectors without disclosing the private key.
     *
     * @param  GitHubApp  $app  Resolved GitHub App credentials.
     * @return View
     */
    public function show(GitHubApp $app): View
    {
        $connectors = $this->connectorsAvailable();
        $integration = Integration::where('provider', 'github')->first();
        $environment = (array) config('aeris.github_infrastructure');

        return view('aeris::integrations.github.show', [
            'integration' => $integration,
            'credentials' => $app->credentials(),
            'connectorsAvailable' => $connectors,
            'connectors' => $connectors ? DB::table('provisioning_connectors')->orderBy('name')->get() : collect(),
            'usage' => $connectors && Schema::hasColumn('provisioning_profiles', 'provisioning_connector_id')
                ? DB::table('provisioning_profiles')->whereNotNull('provisioning_connector_id')
                    ->selectRaw('provisioning_connector_id, count(*) as total')->groupBy('provisioning_connector_id')
                    ->pluck('total', 'provisioning_connector_id')
                : collect(),
            'environmentTarget' => InfrastructureActions::valid($environment) ? $environment : null,
        ]);
    }

    /**
     * Save the App ID, default installation and encrypted signing key; a blank key keeps the saved one.
     *
     * @param  Request  $request  Operator input.
     * @return RedirectResponse
     */
    public function update(Request $request): RedirectResponse
    {
        $key = $request->input('private_key');
        unset($request['private_key']);
        $connectors = $this->connectorsAvailable();
        $data = validator($request->all() + ['private_key' => $key], [
            'app_id' => ['required', 'string', 'regex:/\A[1-9][0-9]{0,19}\z/'],
            'installation_id' => ['required', 'string', 'regex:/\A[1-9][0-9]{0,19}\z/'],
            'private_key' => ['nullable', 'string', 'max:16384'],
            'default_connector_id' => $connectors
                ? ['nullable', 'integer', Rule::exists('provisioning_connectors', 'id')]
                : ['prohibited'],
        ])->validate();

        DB::transaction(function () use ($data): void {
            $integration = Integration::where('provider', 'github')->lockForUpdate()->first()
                ?? new Integration(['provider' => 'github']);
            $credentials = $integration->credentials ?? [];
            $pem = trim((string) ($data['private_key'] ?? ''));
            if ($pem !== '') {
                if (! GitHubApp::validKey($pem)) {
                    throw ValidationException::withMessages(['private_key' => Copy::text('pages.integrations.github.invalid-key')]);
                }
                $credentials['private_key'] = $pem."\n";
            }
            if (! filled($credentials['private_key'] ?? null)) {
                throw ValidationException::withMessages(['private_key' => Copy::text('pages.integrations.github.key-required')]);
            }
            $integration->fill([
                'enabled' => true,
                'credentials' => $credentials,
                'settings' => [
                    'app_id' => $data['app_id'],
                    'installation_id' => $data['installation_id'],
                    'default_connector_id' => isset($data['default_connector_id']) ? (int) $data['default_connector_id'] : null,
                ],
            ])->saveOrFail();
        });

        return to_route('settings.integrations.github')->with('status', Copy::text('pages.integrations.github.saved'));
    }

    /**
     * Confirm the App ID, signing key and default installation with GitHub.
     *
     * @param  GitHubApp  $app  Resolved GitHub App credentials.
     * @return RedirectResponse
     */
    public function check(GitHubApp $app): RedirectResponse
    {
        $result = $app->check();
        $integration = Integration::where('provider', 'github')->first();
        if ($integration?->enabled) {
            $integration->forceFill(['settings' => array_replace($integration->settings ?? [], [
                'check_status' => $result['status'], 'check_app' => $result['app'],
                'check_account' => $result['account'], 'checked_at' => now()->toIso8601String(),
            ])])->save();
        }

        return to_route('settings.integrations.github')->with([
            'status' => Copy::text('pages.integrations.github.checks.'.$result['status'], [
                'app' => $result['app'] ?? '', 'account' => $result['account'] ?? '',
            ]),
            'status_type' => $result['status'] === 'ready' ? 'success' : 'warning',
        ]);
    }

    /**
     * Remove the saved App credentials; connectors are kept and legacy environment settings apply again.
     *
     * @return RedirectResponse
     */
    public function destroy(): RedirectResponse
    {
        Integration::where('provider', 'github')->delete();

        return to_route('settings.integrations.github')->with('status', Copy::text('pages.integrations.github.disconnected'));
    }

    /**
     * Report whether provisioning connectors can be managed here.
     *
     * @return bool
     */
    private function connectorsAvailable(): bool
    {
        return app(WorkerPools::class)->enabled() && Schema::hasTable('provisioning_connectors');
    }
}
