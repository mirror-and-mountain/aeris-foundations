<?php

namespace MM\Aeris\Portal\Middleware;

use Closure;
use Illuminate\Database\DeadlockException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareSettingsLock;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Support\Models;
use Symfony\Component\HttpFoundation\Response;

class AuthorizePortalUser
{
    /**
     * Restrict portal routes and serialize assigned access with role and assignment changes.
     *
     * @param  Request  $request
     * @param  Closure  $next
     * @return Response
     */
    public function handle(Request $request, Closure $next): Response
    {
        $settingsRoute = $request->routeIs('integrations.cloudflare.save', 'integrations.cloudflare.connection.store',
            'integrations.cloudflare.connection.destroy', 'integrations.cloudflare.workers.save', 'integrations.cloudflare.zones.update');
        if ($request->routeIs('organizations.sites.store', 'organizations.sites.backup-location.update', 'settings.backups.location',
            'settings.mail.update', 'integrations.cloudflare.email.check')
            || $settingsRoute) {
            [$field, $copy] = match (true) {
                $request->routeIs('integrations.cloudflare.workers.save') => ['worker', 'pages.workers.routing.errors.settings-busy'],
                $request->routeIs('integrations.cloudflare.connection.store', 'integrations.cloudflare.connection.destroy') => ['connection', 'messages.integrations.management.cloudflare-settings-are-being-updated-refresh-this'],
                $request->routeIs('integrations.cloudflare.save') => ['integration', 'messages.integrations.management.another-administrator-is-updating-cloudflare-please-refresh'],
                $request->routeIs('integrations.cloudflare.zones.update') => ['zone_id', 'messages.integrations.management.another-administrator-is-updating-cloudflare-please-refresh'],
                $request->routeIs('settings.mail.update') => ['mailer', 'messages.integrations.management.cloudflare-settings-are-being-updated-refresh-this'],
                $request->routeIs('integrations.cloudflare.email.check') => ['cloudflare_email', 'messages.integrations.management.cloudflare-settings-are-being-updated-refresh-this'],
                $request->routeIs('settings.backups.location') => ['default_backup_location', 'forms.sites.backup-location.settings-busy'],
                default => ['backup_location', 'forms.sites.backup-location.settings-busy'],
            };

            return app(CloudflareSettingsLock::class)->synchronized(fn () => $this->authorize($request, $next), $field, $copy);
        }

        return $this->authorize($request, $next);
    }

    /**
     * Recheck the actor and organization assignment inside the authorization transaction.
     *
     * @param  Request  $request  Operator request.
     * @param  Closure  $next  Next request handler.
     * @return Response The authorized response.
     */
    private function authorize(Request $request, Closure $next): Response
    {
        $id = $request->user('web')?->id;
        abort_if($id === null, 401);

        $durableSeedCreate = $request->routeIs('organizations.sites.environments.remote-seeds.create', 'customer-orders.cancel', 'customer-orders.resume',
            'infrastructure.runs.store',
            'customer-services.web-hosting.store',
            'organizations.sites.environments.runtime.start', 'organizations.sites.environments.runtime.submit',
            'organizations.sites.environments.runtime.check', 'organizations.sites.environments.runtime.retry', 'organizations.sites.environments.runtime.recover',
            'organizations.sites.environments.runtime.cancel');
        $refreshAttempts = $request->routeIs('organizations.sites.environments.refresh') ? 3 : 1;
        if ($refreshAttempts > 1) {
            $downstream = $next;
            $next = static function (Request $request) use ($downstream): Response {
                $response = $downstream($request);
                // Laravel's routing pipeline converts downstream exceptions into responses.
                if (($response->exception ?? null) instanceof DeadlockException) {
                    throw $response->exception;
                }

                return $response;
            };
        }
        $response = DB::connection()->transaction(function () use ($request, $next, $id, $durableSeedCreate): ?Response {
            $user = Models::user()::query()->lockForUpdate()->findOrFail($id);
            Auth::guard('web')->setUser($user);
            if ($user->role === PortalRole::SuperAdmin) {
                return $durableSeedCreate ? null : $next($request);
            }
            if ($request->routeIs('management.security', 'management.security.*')) {
                return $next($request);
            }
            if ($request->routeIs('sites.index')) {
                return redirect()->route('organizations.index');
            }
            if ($request->routeIs('organizations.index')) {
                return $next($request);
            }
            if ($request->routeIs('backups.index')) {
                return $next($request);
            }
            if ($request->routeIs('backups.destroy') && $user->role === PortalRole::OrganizationManager) {
                return $next($request);
            }
            $organization = $request->route('organization');
            $organizationId = $organization instanceof Organization ? $organization->id : $organization;
            if (! Str::isUlid($organizationId)) {
                abort(403);
            }
            if ($user->role === PortalRole::ViewOnly && $request->routeIs('organizations.show', 'organizations.sites.show', 'organizations.sites.environments.analytics')) {
                return $next($request);
            }
            abort_unless($user->role === PortalRole::OrganizationManager, 403);
            abort_unless($user->organizationAssignments()->where('organization_id', $organizationId)->lockForUpdate()->first() !== null, 404);
            abort_unless($request->routeIs(
                'organizations.show', 'organizations.settings', 'organizations.sites.show', 'organizations.details.update', 'organizations.destroy',
                'organizations.customer-ssh.update', 'organizations.customer-vscode.update', 'organizations.customer-mfa.update',
                'organizations.customer-billing-contact.update', 'organizations.customer-alerts.update', 'organizations.operator-alerts.update',
                'organizations.users', 'organizations.users.customer', 'organizations.users.store', 'organizations.users.invitations.resend', 'organizations.users.invitations.cancel',
                'organizations.domains.destroy',
                'organizations.extensions.settings', 'organizations.extensions.update', 'organizations.extensions.show',
                'organizations.domains', 'organizations.domains.store', 'organizations.domains.verify',
                'organizations.domains.prepare', 'organizations.domains.validation',
                'organizations.sites.create', 'organizations.sites.workers.check', 'organizations.sites.workers.capacity', 'organizations.sites.store', 'organizations.sites.refresh',
                'organizations.sites.lifecycle', 'organizations.sites.destroy', 'organizations.sites.backups.destroy', 'organizations.sites.backups.restore', 'organizations.sites.backup-location.update',
                'organizations.sites.clone', 'organizations.sites.migrate', 'organizations.sites.migration-resources', 'organizations.sites.recoveries.routing', 'organizations.sites.recoveries.resume', 'organizations.sites.recoveries.release',
                'organizations.sites.environments.*',
            ), 403);

            return $durableSeedCreate ? null : $next($request);
        }, $refreshAttempts);

        return $response ?? $next($request);
    }
}
