<?php

namespace MM\Aeris\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Models\Organization;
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
        $id = $request->user('management')?->id;
        abort_if($id === null, 401);

        return DB::connection()->transaction(function () use ($request, $next, $id): Response {
            $user = Models::portalUser()::query()->lockForUpdate()->findOrFail($id);
            Auth::guard('management')->setUser($user);
            if ($user->role === PortalRole::SuperAdmin) {
                return $next($request);
            }
            if ($request->routeIs('management.security', 'management.security.*')) {
                return $next($request);
            }
            if ($request->routeIs('sites.index')) {
                return redirect()->route('organizations.index');
            }
            if ($request->routeIs('organizations.index', 'management.users.index')) {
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
            if (! is_numeric($organizationId)) {
                abort(403);
            }
            if ($user->role === PortalRole::ViewOnly && $request->routeIs('organizations.show', 'organizations.sites.show')) {
                return $next($request);
            }
            abort_unless($user->role === PortalRole::OrganizationManager, 403);
            abort_unless($user->organizationAssignments()->where('organization_id', $organizationId)->lockForUpdate()->first() !== null, 404);
            abort_unless($request->routeIs(
                'organizations.show', 'organizations.people', 'organizations.people.add', 'organizations.settings', 'organizations.sites.show', 'organizations.details.update', 'organizations.destroy', 'organizations.update',
                'organizations.members.create', 'organizations.members.update',
                'organizations.invitations.send', 'organizations.invitations.revoke',
                'organizations.domains.destroy',
                'organizations.domains', 'organizations.domains.store', 'organizations.domains.verify',
                'organizations.domains.prepare', 'organizations.domains.validation',
                'organizations.sites.create', 'organizations.sites.store', 'organizations.sites.refresh',
                'organizations.sites.lifecycle', 'organizations.sites.destroy', 'organizations.sites.backups.destroy', 'organizations.sites.backups.restore',
                'organizations.sites.clone', 'organizations.sites.migrate', 'organizations.sites.recoveries.routing', 'organizations.sites.recoveries.resume', 'organizations.sites.recoveries.release',
                'organizations.sites.environments.*',
            ), 403);

            return $next($request);
        });
    }
}
