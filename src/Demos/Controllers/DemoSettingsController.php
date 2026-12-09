<?php

namespace MM\Aeris\Demos\Controllers;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MM\Aeris\Api\Models\ApiToken;
use MM\Aeris\Demos\Exceptions\DemoCredentialsUnavailable;
use MM\Aeris\Demos\Models\DemoCredential;
use MM\Aeris\Demos\Models\DemoRequest;
use MM\Aeris\Demos\Services\DemoCredentials;
use MM\Aeris\Demos\Services\DemoRequests;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Services\CreateLocalSite;
use MM\Aeris\Sites\Services\LocalSiteRegistry;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\Models;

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
        $requests = DemoRequest::latest()->orderByDesc('id')->limit(20)->get();

        return view('aeris::settings.demo', [
            'settings' => $settings,
            'source' => $settings->demo_source_site_id ? Site::findOrFail($settings->demo_source_site_id) : null,
            'demoTokens' => ApiToken::whereNull('organization_id')->orderBy('label')->get()->filter(fn ($token) => $token->allows('demos:write')),
            'demoRequests' => $requests,
            'claimableDemoIds' => DemoCredential::whereNotNull('available_at')->whereNotNull('ciphertext')
                ->whereIn('demo_id', $requests->modelKeys())->whereNull('claimed_at')->where('expires_at', '>', now())->pluck('demo_id')->all(),
            'idempotencyKey' => (string) Str::uuid(),
        ]);
    }

    /**
     * Exercise the REST API's reservation and queued provisioning with a selected token owner.
     *
     * @param  Request  $request  Super-administrator test request.
     * @param  DemoRequests  $requests  Shared API reservation gateway.
     * @return RedirectResponse Demo settings with the durable test in its history.
     */
    public function createTest(Request $request, DemoRequests $requests): RedirectResponse
    {
        abort_unless(PortalSetting::current()->demo_site_enabled, 404);
        $data = $request->validate([
            'api_token_id' => ['required', 'integer', 'min:1'],
            'idempotency_key' => ['required', 'uuid'],
        ]);
        $token = ApiToken::whereNull('organization_id')->findOrFail($data['api_token_id']);
        abort_unless($token->allows('demos:write'), 403);
        $userId = $request->user('web')->id;
        $requests->reserve($token, $data['idempotency_key'], static function () use ($userId): void {
            $user = Models::user()::query()->lockForUpdate()->findOrFail($userId);
            abort_unless($user->role === PortalRole::SuperAdmin, 403);
        });

        return redirect()->route('settings.demo')->with('status', Copy::text('pages.settings.demo.test-started'));
    }

    /**
     * Consume the same one-time credentials as the API without storing them in the session.
     *
     * @param  DemoRequest  $demo  Requested clone.
     * @param  DemoCredentials  $credentials  Shared one-time credential gateway.
     * @return Response Private, non-cacheable one-time credential page.
     */
    public function claimTest(DemoRequest $demo, DemoCredentials $credentials): Response
    {
        abort_unless(PortalSetting::current()->demo_site_enabled, 404);
        abort_unless($demo->state === 'ready' && $demo->expires_at?->isFuture(), 409, Copy::text('pages.settings.demo.credentials-unavailable'));
        $token = ApiToken::whereNull('organization_id')->findOrFail($demo->api_token_id);
        try {
            $result = $credentials->claim($demo->id, $token);
        } catch (DemoCredentialsUnavailable|ModelNotFoundException) {
            abort(409, Copy::text('pages.settings.demo.credentials-unavailable'));
        }

        return response()->view('aeris::settings.demo-credentials', ['credentials' => $result])
            ->header('Cache-Control', 'no-store, private')->header('Referrer-Policy', 'no-referrer');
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
