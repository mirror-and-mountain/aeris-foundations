<?php

namespace MM\Aeris\Organizations\Services;

use Illuminate\Http\Request;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Support\Models;
use MM\Aeris\Users\Models\User;

class OrganizationAccess
{
    /**
     * Validate the authentication realm without impersonating a browser user.
     *
     * @param  Request  $request  The management request.
     * @return User|null Null denotes a portal operator already authorized by route middleware.
     */
    public function actor(Request $request): ?User
    {
        abort_unless($request->user('web') instanceof User, 401);

        return null;
    }

    /**
     * Lock organization data for an operator-authorized mutation.
     *
     * @param  string  $id  The target organization.
     * @param  User|null  $actor  The existing browser authorization context.
     * @return Organization
     */
    public function lockForManagement(string $id, ?User $actor): Organization
    {
        abort_if($actor !== null, 403);

        return Models::organization()::query()->lockForUpdate()->findOrFail($id);
    }
}
