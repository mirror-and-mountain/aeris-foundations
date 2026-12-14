<?php

namespace MM\Aeris\Integrations\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MM\Aeris\Features\Features;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Integrations\Cloudflare\Exceptions\CloudflareOperationException;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareDeployment;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareHostname;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareRoute;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareTunnel;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareApi;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareCleanup;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareEmail;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareR2Storage;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareRouting;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareSettingsLock;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareStatus;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareWorkerCompatibility;
use MM\Aeris\Integrations\Models\Integration;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Sites\Models\SiteRecovery;
use MM\Aeris\Sites\Services\EnvironmentHostnames;
use MM\Aeris\Support\Copy;
use MM\Aeris\Workers\Models\WorkerConnection;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class IntegrationController extends Controller
{
    /**
     * List supported optional service integrations.
     *
     * @return View The integration directory.
     */
    public function index(): View
    {
        return view('aeris::integrations.index', ['providers' => app(Features::class)->integrations(),
            'connections' => Integration::all()->keyBy('provider')]);
    }

    /**
     * Display account settings without exposing saved credentials.
     *
     * @return View The Cloudflare integration form.
     */
    public function cloudflare(): View
    {
        $integration = Integration::where('provider', 'cloudflare')->first();
        $selection = $integration?->settings['backup_storage'] ?? 'aeris';
        $profileId = $integration?->settings['r2_profile_id'] ?? null;
        if ($selection === 'r2') {
            $selection = 'aeris-r2:'.(is_string($profileId) ? $profileId : '');
        }

        return view('aeris::integrations.cloudflare.index', [
            'integration' => $integration,
            'connected' => $integration?->connected() ?? false,
            'zoneReady' => $this->cloudflareZoneReady($integration),
            'domainsInUse' => $this->cloudflareDomainsInUse($integration),
            'zoneLocked' => $this->cloudflareZoneLocked($integration),
            'r2Locations' => $integration ? app(CloudflareR2Storage::class)->verifiedLocations($integration) : [],
            'r2Default' => is_string($selection) ? $selection : 'invalid',
            'deployments' => $deployments = CloudflareDeployment::with('routes')->get(),
            'tunnelHealth' => $this->cloudflareTunnelHealth($deployments),
            'workers' => WorkerConnection::orderBy('name')->get(),
            'workerEnvironmentCounts' => SiteEnvironment::selectRaw('worker_connection_id, COUNT(*) AS total')
                ->groupBy('worker_connection_id')->pluck('total', 'worker_connection_id'),
        ]);
    }

    /**
     * Read each recorded tunnel's provider state so deleted or disconnected tunnels are visible.
     *
     * @param  Collection<int, CloudflareDeployment>  $deployments  Recorded worker tunnels.
     * @return array<int, string> Health keyed by deployment ID: missing, connected, down, degraded, inactive or unknown.
     */
    private function cloudflareTunnelHealth(Collection $deployments): array
    {
        $health = [];
        foreach ($deployments as $deployment) {
            if ($deployment->tunnel_id === null || ! in_array($deployment->state, ['configured', 'running'], true)) {
                continue;
            }
            try {
                $tunnel = app(CloudflareStatus::class)->tunnel($deployment->tunnel_id, $deployment->account_id);
                $health[$deployment->id] = $tunnel['deleted'] ? 'missing'
                    : (in_array($tunnel['status'], ['healthy', 'down', 'degraded', 'inactive'], true) ? ($tunnel['status'] === 'healthy' ? 'connected' : $tunnel['status']) : 'unknown');
            } catch (RuntimeException $exception) {
                report($exception);
                $health[$deployment->id] = str_contains($exception->getMessage(), 'HTTP 404') ? 'missing' : 'unknown';
            }
        }

        return $health;
    }

    /**
     * Refresh a worker's cloudflared compatibility without creating provider resources.
     *
     * @param  Request  $request  Management compatibility request.
     * @param  WorkerConnection  $worker  Registered worker.
     * @param  CloudflareWorkerCompatibility  $compatibility  Shared worker checks.
     * @return RedirectResponse|JsonResponse The refreshed table or a safe site-creation observation.
     */
    public function checkCloudflareWorker(Request $request, WorkerConnection $worker, CloudflareWorkerCompatibility $compatibility): RedirectResponse|JsonResponse
    {
        $result = $compatibility->check($worker);
        if ($request->expectsJson()) {
            return response()->json($result, $result['compatible'] === null ? 503 : 200)->header('Cache-Control', 'no-store');
        }

        return $result['compatible'] === null
            ? back()->withErrors(['worker' => $result['message']])
            : back()->with('status', $result['message']);
    }

    /**
     * Assign addressing policy without silently changing existing site addresses.
     *
     * @param  Request  $request  Superadministrator's explicit worker mode.
     * @param  WorkerConnection  $worker  Registered worker.
     * @param  CloudflareApi  $api  Domain-service availability.
     * @param  CloudflareRouting  $routing  Guarded tunnel setup.
     * @param  CloudflareWorkerCompatibility  $compatibility  Fresh connector verification.
     * @return RedirectResponse Confirmed assignment or an actionable error.
     */
    public function saveCloudflareWorker(Request $request, WorkerConnection $worker, CloudflareApi $api, CloudflareRouting $routing, CloudflareWorkerCompatibility $compatibility): RedirectResponse
    {
        $data = $request->validate(['mode' => ['required', 'in:local,cloudflare']]);
        try {
            if (SiteRecovery::where('destination_worker_id', $worker->id)->whereIn('state', ['queued', 'running', 'unknown', 'failed'])->exists()) {
                throw new CloudflareOperationException(Copy::text('pages.workers.routing.errors.recovery-active'));
            }
            if ($data['mode'] === 'cloudflare') {
                if (! $api->automaticDomains()) {
                    throw new CloudflareOperationException(Copy::text('pages.workers.routing.errors.service-disabled'));
                }
                if (! is_string($api->setting('zone_name')) || ! app(EnvironmentHostnames::class)->validBaseDomain($api->setting('zone_name'))) {
                    throw new CloudflareOperationException(Copy::text('pages.workers.routing.errors.zone-unverified'));
                }
                $routing->ensureWorkerTunnel($worker->id);
                $compatibility->check($worker->fresh());
            }
            app(CloudflareSettingsLock::class)->synchronized(fn () => DB::transaction(function () use ($worker, $api, $data): void {
                $current = WorkerConnection::lockForUpdate()->findOrFail($worker->id);
                if (SiteRecovery::where('destination_worker_id', $current->id)->whereIn('state', ['queued', 'running', 'unknown', 'failed'])->exists()) {
                    throw new CloudflareOperationException(Copy::text('pages.workers.routing.errors.recovery-active'));
                }
                if ($data['mode'] === 'cloudflare') {
                    if (! $api->automaticDomains()) {
                        throw new CloudflareOperationException(Copy::text('pages.workers.routing.errors.service-disabled'));
                    }
                    $deployment = CloudflareDeployment::where('worker_connection_id', $current->id)->lockForUpdate()->first();
                    if ($current->cloudflare_compatible !== true || $current->cloudflare_checked_at === null
                        || $current->cloudflare_checked_at->lt(now()->subMinutes(5))
                        || $deployment?->tunnel_id === null || ! in_array($deployment->state, ['configured', 'running'], true)
                        || $deployment->account_id !== $api->setting('account_id') || $deployment->zone_id !== $api->setting('zone_id')
                        || ! ($current->cloudflare_connector_status['running'] ?? false)
                        || ($current->cloudflare_connector_status['tunnel_id'] ?? null) !== $deployment->tunnel_id) {
                        throw new CloudflareOperationException(Copy::text('pages.workers.routing.errors.connector-unconfirmed'));
                    }
                } elseif (CloudflareRoute::whereHas('deployment', fn ($query) => $query->where('worker_connection_id', $current->id))->exists()
                    || CloudflareHostname::whereHas('environment', fn ($query) => $query->where('worker_connection_id', $current->id))->exists()
                    || SiteEnvironment::where('worker_connection_id', $current->id)->where(function ($query): void {
                        $query->where('url', 'like', 'https://%')->orWhere('pending_url', 'like', 'https://%');
                    })->exists()) {
                    throw new CloudflareOperationException(Copy::text('pages.workers.routing.errors.in-use'));
                }
                $current->forceFill(['cloudflare_enabled' => $data['mode'] === 'cloudflare'])->saveOrFail();
            }), 'worker', 'pages.workers.routing.errors.settings-busy');
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['worker' => $exception->getMessage().' '.Copy::text('pages.workers.routing.errors.retained')]);
        }

        return back()->with('status', Copy::text('pages.workers.routing.saved'));
    }

    /**
     * Set up and start a worker-owned tunnel using the existing guarded provisioning flow.
     *
     * @param  WorkerConnection  $worker  Worker selected from the compatibility table.
     * @param  CloudflareApi  $api  Enabled domain-service gate.
     * @param  CloudflareRouting  $routing  Guarded tunnel and connector provisioning.
     * @param  CloudflareWorkerCompatibility  $compatibility  Post-setup worker observation.
     * @return RedirectResponse Confirmed setup or an explicit retained-reservation error.
     */
    public function setupCloudflareWorker(WorkerConnection $worker, CloudflareApi $api, CloudflareRouting $routing, CloudflareWorkerCompatibility $compatibility): RedirectResponse
    {
        if (! $api->automaticDomains()) {
            throw ValidationException::withMessages(['worker' => Copy::text('messages.integrations.management.connect-cloudflare-then-test-and-enable-domains')]);
        }
        try {
            $routing->ensureWorkerTunnel($worker->id);
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['worker' => $exception->getMessage().' Any unresolved tunnel reservation was retained. Inspect it before retrying.']);
        }
        $result = $compatibility->check($worker);
        $connector = $worker->fresh()->cloudflare_connector_status ?? [];
        $deployment = CloudflareDeployment::where('worker_connection_id', $worker->id)->first();
        if ($result['compatible'] !== true || ! ($connector['running'] ?? false)
            || $deployment?->tunnel_id === null || ($connector['tunnel_id'] ?? null) !== $deployment->tunnel_id) {
            return back()->withErrors(['worker' => Copy::text('messages.integrations.management.tunnel-setup-completed-but-a-fresh-worker')]);
        }

        return back()->with('status', Copy::text('messages.integrations.management.managed-tunnel-set-up-on-this-worker'));
    }

    /**
     * Verify unsaved account credentials and issue a short-lived connection proof.
     *
     * @param  Request  $request  Super-admin connection request.
     * @param  CloudflareApi  $api  Non-destructive provider checks.
     * @return JsonResponse Per-service results and a credential-bound proof.
     */
    public function testCloudflareConnection(Request $request, CloudflareApi $api): JsonResponse
    {
        $request->session()->forget('cloudflare.connection_test');
        $data = $request->validate([
            'account_id' => ['required', 'regex:/\A[a-f0-9]{32}\z/i'],
            'token' => ['required', 'string', 'max:4096', 'not_regex:/[\x00-\x20\x7f]/'],
        ]);
        $integration = Integration::where('provider', 'cloudflare')->first();
        abort_if($integration?->connected(), 409, Copy::text('messages.shared.guards.disconnect-the-saved-account-before-replacing-its'));
        $account = strtolower($data['account_id']);
        $checks = $api->checkAccount($account, $data['token']);
        $verified = collect($checks)->every(fn (array $check): bool => $check['ok']);
        $verification = null;
        if ($verified) {
            $verification = Str::random(64);
            $request->session()->put('cloudflare.connection_test', [
                'account_id' => $account, 'token_hash' => hash('sha256', $data['token']),
                'verification' => $verification, 'expires_at' => now()->addMinutes(5)->timestamp,
                'record_id' => $integration?->id, 'revision' => $integration?->settings['connection_revision'] ?? null,
            ]);
        }

        return response()->json(['verified' => $verified, 'verification' => $verification, 'checks' => $checks])
            ->header('Cache-Control', 'no-store');
    }

    /**
     * Connect only the exact account credentials that passed both access checks.
     *
     * @param  Request  $request  Credential-bound connection confirmation.
     * @return RedirectResponse The newly connected integration.
     */
    public function connectCloudflare(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'account_id' => ['required', 'regex:/\A[a-f0-9]{32}\z/i'],
            'token' => ['required', 'string', 'max:4096', 'not_regex:/[\x00-\x20\x7f]/'],
            'verification' => ['required', 'string', 'size:64'],
        ]);

        return app(CloudflareSettingsLock::class)->synchronized(function () use ($request, $data): RedirectResponse {
            $integration = Integration::firstOrNew(['provider' => 'cloudflare']);
            abort_if($integration->connected(), 409, Copy::text('messages.shared.guards.disconnect-the-saved-account-before-replacing-its'));
            $proof = $request->session()->get('cloudflare.connection_test');
            if (! is_array($proof) || ($proof['expires_at'] ?? 0) <= now()->timestamp
                || ($proof['account_id'] ?? null) !== strtolower($data['account_id'])
                || ($proof['record_id'] ?? null) !== $integration->id
                || ($proof['revision'] ?? null) !== ($integration->settings['connection_revision'] ?? null)
                || ! hash_equals($proof['token_hash'] ?? '', hash('sha256', $data['token']))
                || ! hash_equals($proof['verification'] ?? '', $data['verification'])) {
                throw ValidationException::withMessages(['connection' => Copy::text('messages.integrations.management.test-these-account-credentials-again-before-connecting')]);
            }
            $this->assertCloudflareCanReset($integration);
            $integration->fill([
                'enabled' => false,
                'credentials' => ['token' => $data['token'], 'write_token' => $data['token']],
                'settings' => ['connected' => true, 'connection_revision' => (string) Str::uuid(),
                    'account_id' => strtolower($data['account_id']), 'instance_id' => (string) Str::uuid(),
                    'domains_enabled' => false, 'zone_verified' => false, 'automatic_domains' => false,
                    'storage_enabled' => false, 'backup_storage' => 'aeris'],
            ])->saveOrFail();
            $request->session()->forget('cloudflare.connection_test');

            return back()->with('status', Copy::text('messages.integrations.management.cloudflare-connected-configure-the-services-below'));
        }, 'connection', 'messages.integrations.management.cloudflare-settings-are-being-updated-refresh-this');
    }

    /**
     * Optionally clean unused owned resources before clearing account credentials.
     *
     * @param  Request  $request  Explicit disconnect confirmation.
     * @param  CloudflareCleanup  $cleanup  Guarded owned-resource cleanup.
     * @return RedirectResponse The reset integration screen.
     */
    public function disconnectCloudflare(Request $request, CloudflareCleanup $cleanup): RedirectResponse
    {
        $request->validate([
            'confirmed' => ['required', 'accepted'],
            'cleanup' => ['sometimes', 'boolean'],
            'cleanup_confirmation' => ['required_if:cleanup,1', 'nullable', Rule::in([Copy::text('pages.integrations.cloudflare.cleanup-confirmation-word')])],
        ]);
        try {
            return app(CloudflareSettingsLock::class)->synchronized(function () use ($request, $cleanup): RedirectResponse {
                if ($request->boolean('cleanup')) {
                    $integration = Integration::where('provider', 'cloudflare')->firstOrFail();
                    abort_unless($integration->connected(), 409);
                    $cleanup->run($integration);
                }

                return DB::transaction(function () use ($request): RedirectResponse {
                    $integration = Integration::where('provider', 'cloudflare')->lockForUpdate()->first();
                    $this->assertCloudflareCanReset($integration);
                    $integration ??= new Integration(['provider' => 'cloudflare']);
                    $integration->fill(['enabled' => false, 'credentials' => [],
                        'settings' => ['connected' => false, 'connection_revision' => (string) Str::uuid()]])->saveOrFail();
                    $request->session()->forget('cloudflare.connection_test');

                    return back()->with('status', Copy::text($request->boolean('cleanup')
                        ? 'pages.integrations.cloudflare.cleanup-complete'
                        : 'messages.integrations.management.cloudflare-disconnected-and-its-saved-configuration-removed'));
                });
            }, 'connection', 'messages.integrations.management.cloudflare-settings-are-being-updated-refresh-this');
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['connection' => $exception->getMessage().' '.Copy::text('pages.integrations.cloudflare.cleanup-retained')]);
        }
    }

    /**
     * Store validated service settings without changing connected account credentials.
     *
     * @param  Request  $request  The management request.
     * @param  CloudflareApi  $api  The Cloudflare API client.
     * @param  CloudflareR2Storage  $storage  Native private backup storage configuration.
     * @param  CloudflareEmail  $email  Optional email service.
     * @return RedirectResponse The result notice.
     */
    public function saveCloudflare(Request $request, CloudflareApi $api, CloudflareR2Storage $storage, CloudflareEmail $email): RedirectResponse
    {
        $data = $request->validate([
            'service' => ['sometimes', 'in:domains,storage,email,customer_email'],
            'operation' => ['sometimes', 'in:test,save'],
            'enabled' => ['sometimes', 'boolean'],
            'token' => ['nullable', 'string', 'max:4096', 'not_regex:/[\x00-\x20\x7f]/'],
            'write_token' => ['nullable', 'string', 'max:4096', 'not_regex:/[\x00-\x20\x7f]/'],
            'account_id' => ['nullable', 'regex:/\A[a-f0-9]{32}\z/i'],
            'zone_id' => ['required_if:enabled,1', 'nullable', 'regex:/\A[a-f0-9]{32}\z/i'],
            'base_domain' => ['prohibited'],
            'site_subdomain' => ['prohibited'],
            'update_site_subdomain' => ['prohibited'],
            'automatic_domains' => ['sometimes', 'boolean'],
            'storage_enabled' => ['sometimes', 'boolean'],
            'backup_storage' => ['sometimes', 'required', 'string', 'regex:/\A(?:aeris|r2|aeris-r2:[a-f0-9]{64})\z/'],
            'r2_bucket' => ['nullable', 'string', 'max:63'],
            'r2_access_key_id' => ['nullable', 'string', 'max:4096', 'not_regex:/[\x00-\x20\x7f]/'],
            'r2_secret_access_key' => ['nullable', 'string', 'max:4096', 'not_regex:/[\x00-\x20\x7f]/'],
            'email_enabled' => ['sometimes', 'boolean'],
            'email_from' => ['nullable', 'string', 'email', 'max:254', 'required_if:email_enabled,1'],
            'customer_email_enabled' => ['sometimes', 'boolean'],
            'customer_email_from' => ['nullable', 'string', 'email', 'max:254', 'required_if:customer_email_enabled,1'],
        ]);

        return app(CloudflareSettingsLock::class)->synchronized(function () use ($request, $data, $api, $storage, $email): RedirectResponse {
            $integration = Integration::firstOrNew(['provider' => 'cloudflare']);
            if (! $integration->connected()) {
                throw ValidationException::withMessages(['connection' => Copy::text('messages.integrations.management.test-and-connect-your-cloudflare-account-before')]);
            }
            $credentials = $integration->credentials ?? [];
            foreach (['token', 'write_token'] as $key) {
                if (filled($data[$key] ?? null) && ! hash_equals($credentials[$key] ?? '', $data[$key])) {
                    throw ValidationException::withMessages([$key => Copy::text('messages.integrations.management.disconnect-cloudflare-before-replacing-account-credentials')]);
                }
            }
            $settings = $integration->settings ?? [];
            if ($settings['cleanup_pending'] ?? false) {
                throw ValidationException::withMessages(['connection' => Copy::text('pages.integrations.cloudflare.cleanup-pending')]);
            }
            $domainsEnabled = $request->has('enabled') ? $request->boolean('enabled') : (bool) ($settings['domains_enabled'] ?? $integration->enabled);
            $request->merge(['enabled' => $domainsEnabled, 'automatic_domains' => $domainsEnabled]);
            $account = $settings['account_id'];
            if (isset($data['account_id']) && strtolower($data['account_id']) !== $account) {
                throw ValidationException::withMessages(['account_id' => Copy::text('messages.integrations.management.disconnect-cloudflare-before-changing-accounts')]);
            }
            $testing = ($data['operation'] ?? 'save') === 'test';
            $service = $data['service'] ?? (array_key_exists('storage_enabled', $data) ? 'storage' : 'domains');
            if ($service === 'email' || $service === 'customer_email') {
                $enabledKey = $service === 'email' ? 'email_enabled' : 'customer_email_enabled';
                $fromKey = $service === 'email' ? 'email_from' : 'customer_email_from';
                if ($service === 'customer_email' && ! app(Features::class)->enabled('aeris.customer-portals')) {
                    abort(404);
                }
                if (! array_key_exists($enabledKey, $data)) {
                    throw ValidationException::withMessages([$enabledKey => Copy::text('messages.integrations.management.cloudflare-email-select')]);
                }
                $enabled = $request->boolean($enabledKey);
                if ($enabled) {
                    try {
                        $email->verify($integration);
                    } catch (TransportExceptionInterface $exception) {
                        throw ValidationException::withMessages([$enabledKey => $exception->getMessage()]);
                    }
                }
                $domainsEnabled = (bool) ($settings['domains_enabled'] ?? $integration->enabled);
                $integration->settings = array_replace($settings, [
                    'domains_enabled' => $domainsEnabled,
                    $enabledKey => $enabled,
                    $fromKey => $data[$fromKey] ?? null,
                ]);
                $integration->enabled = $domainsEnabled || (bool) ($settings['storage_enabled'] ?? false)
                    || (bool) ($integration->settings['email_enabled'] ?? false)
                    || (bool) ($integration->settings['customer_email_enabled'] ?? false);
                $integration->saveOrFail();

                return back()->with('status', Copy::text('messages.integrations.management.cloudflare-email-saved'));
            }
            if ($service === 'storage') {
                try {
                    if ($testing) {
                        $this->saveCloudflareStorage($integration, $data, $storage, true);
                        $integration->saveOrFail();
                    } else {
                        DB::transaction(function () use ($integration, $data, $storage, $settings): void {
                            $this->pinLegacyBackupLocations($settings);
                            $this->saveCloudflareStorage($integration, $data, $storage, false);
                            $integration->saveOrFail();
                        });
                    }
                } catch (RuntimeException $exception) {
                    report($exception);
                    throw ValidationException::withMessages(['r2_bucket' => $exception->getMessage().($testing
                        ? ' Configuration was not saved. Any bucket created remains in Cloudflare.' : '')]);
                }

                return back()->with('status', $testing
                    ? Copy::text('messages.integrations.management.r2-configuration-tested-and-saved-you-can')
                    : Copy::text('messages.integrations.management.r2-storage-settings-saved-domains-and-tunnels'));
            }
            if ($testing) {
                $domainsEnabled = (bool) ($settings['domains_enabled'] ?? $integration->enabled);
                $request->merge(['enabled' => $domainsEnabled, 'automatic_domains' => $domainsEnabled]);
            }
            $zoneId = strtolower($data['zone_id'] ?? $settings['zone_id'] ?? '');
            if (strtolower($settings['zone_id'] ?? '') !== $zoneId && $this->cloudflareZoneLocked($integration)) {
                throw ValidationException::withMessages(['zone_id' => Copy::text('pages.integrations.cloudflare.zone-locked')]);
            }
            if (! $domainsEnabled && $this->cloudflareDomainsInUse($integration)) {
                throw ValidationException::withMessages(['enabled' => Copy::text('messages.integrations.management.remove-sites-using-cloudflare-vanity-domains-and')]);
            }
            if (! $testing && $domainsEnabled && ! $this->cloudflareZoneReady($integration)) {
                throw ValidationException::withMessages(['enabled' => Copy::text('messages.integrations.management.save-and-verify-the-zone-id-before')]);
            }
            if ($testing && $zoneId === '') {
                throw ValidationException::withMessages(['zone_id' => Copy::text('messages.integrations.management.enter-a-zone-id-before-testing-domains')]);
            }
            if ($domainsEnabled && ($settings['zone_id'] ?? '') !== $zoneId) {
                throw ValidationException::withMessages(['zone_id' => Copy::text('messages.integrations.management.disable-domains-and-tunnels-before-changing-the')]);
            }
            $zoneName = $settings['zone_name'] ?? null;
            $changedZone = ($settings['account_id'] ?? '') !== $account || ($settings['zone_id'] ?? '') !== $zoneId;
            $needsZone = $zoneId !== '' && ($changedZone || blank($zoneName) || ! $this->cloudflareZoneReady($integration));
            if ($needsZone && ! $testing) {
                throw ValidationException::withMessages(['zone_id' => Copy::text('messages.integrations.management.test-and-save-this-configuration-before-enabling')]);
            }
            $needsZone = $needsZone || $testing;
            if ($needsZone) {
                try {
                    $zoneName = $api->zoneName($account, $zoneId, $credentials['token']);
                } catch (CloudflareOperationException $exception) {
                    report($exception);
                    throw ValidationException::withMessages(['zone_id' => 'The zone settings were not changed. Verify the Zone ID and account token, then try again. '.$exception->getMessage()]);
                }
            }
            $storageEnabled = $settings['storage_enabled'] ?? false;
            $integration->fill([
                'enabled' => $request->boolean('enabled') || $storageEnabled || (bool) ($settings['email_enabled'] ?? false)
                    || (bool) ($settings['customer_email_enabled'] ?? false),
                'credentials' => $credentials,
                'settings' => array_replace($settings, [
                    'domains_enabled' => $request->boolean('enabled'),
                    'account_id' => $account,
                    'zone_id' => $zoneId,
                    'zone_name' => $zoneName,
                    'zone_verified' => $needsZone || $this->cloudflareZoneReady($integration),
                    'base_domain' => $zoneName,
                    'automatic_domains' => $request->boolean('automatic_domains'),
                    'instance_id' => $integration->settings['instance_id'] ?? (string) Str::uuid(),
                ]),
            ]);
            $integration->saveOrFail();

            return back()->with('status', $testing
                ? Copy::text('messages.integrations.management.domains-configuration-tested-and-saved-you-can')
                : Copy::text('messages.integrations.management.domains-and-tunnels-settings-saved-r2-storage'));
        }, 'integration', 'messages.integrations.management.another-administrator-is-updating-cloudflare-please-refresh');
    }

    /**
     * Preserve the current default for legacy sites before changing storage settings.
     *
     * @param  array<string, mixed>  $settings  Current Cloudflare settings.
     * @return void
     */
    private function pinLegacyBackupLocations(array $settings): void
    {
        if (! DB::table('sites')->whereNull('backup_location')->exists()) {
            return;
        }
        $selection = $settings['backup_storage'] ?? 'aeris';
        if ($selection === 'r2') {
            $id = $settings['r2_profile_id'] ?? null;
            $selection = is_string($id) ? 'aeris-r2:'.$id : '';
        }
        if (! is_string($selection) || ! preg_match('/\A(?:aeris|aeris-r2:[a-f0-9]{64})\z/', $selection)) {
            throw new RuntimeException(Copy::text('messages.cloudflare.storage.cloudflare-r2-is-selected-but-its-storage'));
        }
        DB::table('sites')->whereNull('backup_location')->update(['backup_location' => $selection]);
    }

    /**
     * Test storage configuration before accepting enablement or default-driver changes.
     *
     * @param  Integration  $integration  Connected account and saved service configuration.
     * @param  array<string, mixed>  $data  Validated storage fields.
     * @param  CloudflareR2Storage  $storage  Native R2 bucket manager.
     * @param  bool  $testing  Whether to test and save configuration rather than enable it.
     * @return void
     */
    private function saveCloudflareStorage(Integration $integration, #[\SensitiveParameter] array $data, CloudflareR2Storage $storage, bool $testing): void
    {
        $settings = $integration->settings ?? [];
        $domainsEnabled = (bool) ($settings['domains_enabled'] ?? $integration->enabled);
        $enabled = (bool) ($settings['storage_enabled'] ?? false);
        if ($testing) {
            $selection = $settings['backup_storage'] ?? 'aeris';
            if ($selection === 'r2') {
                $id = $settings['r2_profile_id'] ?? null;
                $selection = 'aeris-r2:'.(is_string($id) ? $id : '');
            }
            $storage->configure($integration, array_replace($data, ['storage_enabled' => true, 'backup_storage' => 'aeris']));
            $storage->testConnection($integration);
            $tested = $integration->settings;
            $tested['r2_profiles'][$tested['r2_profile_id']]['verified'] = true;
            $integration->settings = array_replace($tested, [
                'storage_verified' => true, 'storage_enabled' => $enabled,
                'backup_storage' => $selection,
            ]);
        } else {
            $profileId = $settings['r2_profile_id'] ?? '';
            $profileId = is_string($profileId) ? $profileId : '';
            $profile = $settings['r2_profiles'][$profileId] ?? [];
            $secrets = $integration->credentials['r2_profiles'][$profileId] ?? [];
            if ((array_key_exists('r2_bucket', $data) && ($data['r2_bucket'] ?? '') !== ($profile['bucket'] ?? ''))
                || (filled($data['r2_access_key_id'] ?? null) && ! hash_equals($secrets['access_key_id'] ?? '', $data['r2_access_key_id']))
                || (filled($data['r2_secret_access_key'] ?? null) && ! hash_equals($secrets['secret_access_key'] ?? '', $data['r2_secret_access_key']))) {
                throw new CloudflareOperationException(Copy::text('messages.integrations.management.test-and-save-the-changed-bucket-or'));
            }
            $enabled = array_key_exists('storage_enabled', $data) ? (bool) $data['storage_enabled'] : $enabled;
            $locations = $storage->verifiedLocations($integration);
            if ($enabled && $locations === []) {
                throw new CloudflareOperationException(Copy::text('messages.integrations.management.test-and-save-the-r2-configuration-before'));
            }
            $selection = $data['backup_storage'] ?? ($enabled ? ($settings['backup_storage'] ?? 'aeris') : 'aeris');
            if ($selection === 'r2') {
                $selection = 'aeris-r2:'.$profileId;
            }
            if (! $enabled && $selection !== 'aeris') {
                throw new CloudflareOperationException(Copy::text('messages.integrations.management.choose-aeris-storage-driver-before-disabling-r2'));
            }
            if (! $enabled) {
                $storage->assertCanDisable();
            }
            if ($selection !== 'aeris' && ! isset($locations[$selection])) {
                throw new CloudflareOperationException(Copy::text('messages.integrations.management.test-and-save-the-r2-configuration-before'));
            }
            $integration->settings = array_replace($settings, ['storage_enabled' => $enabled, 'backup_storage' => $selection]);
        }
        $integration->enabled = $domainsEnabled || $enabled || (bool) ($settings['email_enabled'] ?? false)
            || (bool) ($settings['customer_email_enabled'] ?? false);
    }

    /**
     * Verify the saved bucket using an isolated temporary upload, read and removal.
     *
     * @param  CloudflareR2Storage  $storage  Native R2 storage verifier.
     * @return RedirectResponse Confirmed access or a visible provider error.
     */
    public function checkCloudflareStorage(CloudflareR2Storage $storage): RedirectResponse
    {
        $integration = Integration::where('provider', 'cloudflare')->firstOrFail();
        abort_unless($integration->connected(), 409, Copy::text('messages.shared.guards.connect-your-cloudflare-account-before-testing-r2'));
        try {
            $storage->testConnection($integration);
        } catch (RuntimeException $exception) {
            report($exception);

            return back()->withErrors(['r2_storage' => $exception->getMessage()]);
        }

        return back()->with('status', Copy::text('messages.integrations.management.cloudflare-r2-storage-verified-a-private-test'));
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
            $zoneName = $api->zoneName($account, $zone);
            $base = $api->setting('base_domain');
            if (filled($base) && $base !== $zoneName && ! str_ends_with($base, '.'.$zoneName)) {
                throw new CloudflareOperationException(Copy::text('messages.integrations.management.the-zone-account-and-configured-base-domain'));
            }
        } catch (CloudflareOperationException $exception) {
            report($exception);

            return back()->withErrors(['integration' => $exception->getMessage()]);
        }

        return back()->with('status', Copy::text('messages.integrations.management.cloudflare-zone-access-verified-tunnel-and-dns'));
    }

    /**
     * Refuse to erase credentials referenced by managed resources or native R2 backups.
     *
     * @param  Integration|null  $integration  Current account configuration.
     * @return void
     */
    private function assertCloudflareCanReset(?Integration $integration): void
    {
        if ($this->cloudflareDomainsInUse($integration) || CloudflareDeployment::exists() || CloudflareTunnel::exists()) {
            throw ValidationException::withMessages(['connection' => Copy::text('messages.integrations.management.remove-cloudflare-managed-domains-routes-and-tunnels')]);
        }
        app(CloudflareCleanup::class)->assertNoBackupDependencies();
    }

    /**
     * Keep existing validated setups usable while requiring new accounts to save a zone.
     *
     * @param  Integration|null  $integration  Current account connection.
     * @return bool Whether domains may be enabled.
     */
    private function cloudflareZoneReady(?Integration $integration): bool
    {
        $settings = $integration?->settings ?? [];

        return filled($settings['zone_id'] ?? null) && ($settings['zone_verified']
            ?? ($settings['domains_enabled'] ?? $integration?->enabled ?? false)) === true;
    }

    /**
     * Lock zone changes while managed resources or public-address dependencies remain.
     *
     * @param  Integration|null  $integration  Current account and site base.
     * @return bool Whether the saved zone must be retained.
     */
    private function cloudflareZoneLocked(?Integration $integration): bool
    {
        return $this->cloudflareDomainsInUse($integration) || CloudflareDeployment::exists();
    }

    /**
     * Retain credentials and domain provisioning while any managed addresses depend on them.
     *
     * @param  Integration|null  $integration  Current account and site base.
     * @return bool Whether domains cannot safely be disabled.
     */
    private function cloudflareDomainsInUse(?Integration $integration): bool
    {
        if (WorkerConnection::where('cloudflare_enabled', true)->exists() || CloudflareRoute::exists() || CloudflareHostname::exists()) {
            return true;
        }
        $base = $integration?->settings['base_domain'] ?? $integration?->settings['zone_name'] ?? null;
        if (! is_string($base) || $base === '') {
            return false;
        }
        $base = strtolower(rtrim($base, '.'));

        return SiteEnvironment::where('status', '!=', 'removed')->get(['url', 'pending_url'])
            ->contains(function (SiteEnvironment $environment) use ($base): bool {
                foreach ([$environment->url, $environment->pending_url] as $url) {
                    $host = is_string($url) ? parse_url($url, PHP_URL_HOST) : null;
                    if (is_string($host) && (strtolower($host) === $base || str_ends_with(strtolower($host), '.'.$base))) {
                        return true;
                    }
                }

                return false;
            });
    }
}
