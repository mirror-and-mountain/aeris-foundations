<?php

namespace MM\Aeris\Services;

use Illuminate\Http\Request;
use MM\Aeris\Enums\OrganizationRole;
use MM\Aeris\Models\Organization;
use MM\Aeris\Models\PortalUser;
use MM\Aeris\Models\User;
use MM\Aeris\Support\Models;

class OrganizationAccess
{
    /**
     * Select the route's actual guard rather than an unrelated signed-in account.
     *
     * @param  Request  $request  The authenticated user or management request.
     * @return User|null The user actor, or the middleware-authorized portal operator.
     */
    public function actor(Request $request): ?User
    {
        if ($request->routeIs('user.*')) {
            $actor = $request->user('web');
            abort_unless($actor instanceof User, 401);

            return $actor;
        }
        abort_unless($request->user('management') instanceof PortalUser, 401);

        return null;
    }

    /**
     * Lock an organization and recheck a user's administrative access inside a transaction.
     *
     * @param  int  $id
     * @param  User|null  $actor
     * @return Organization
     */
    public function lockForManagement(int $id, ?User $actor): Organization
    {
        $organization = Models::organization()::query()->lockForUpdate()->findOrFail($id);
        if ($actor === null) {
            return $organization;
        }

        $membership = $actor->organizations()->whereKey($id)->firstOrFail();
        abort_if($organization->require_mfa && ! $actor->hasEnabledTwoFactorAuthentication(), 403);
        abort_unless(in_array($membership->pivot->role, [OrganizationRole::Owner, OrganizationRole::Admin], true), 403);

        return $membership;
    }
}
