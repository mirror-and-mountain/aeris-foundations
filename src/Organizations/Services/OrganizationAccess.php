<?php

namespace MM\Aeris\Organizations\Services;

use Illuminate\Http\Request;
use MM\Aeris\Api\Models\ApiToken;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Support\Models;
use MM\Aeris\Users\Models\User;

class OrganizationAccess
{
    /**
     * Validate the authentication realm without impersonating a browser user.
     *
     * @param  Request  $request  The management or scoped API request.
     * @return User|null Null denotes an independently authorized portal principal.
     */
    public function actor(Request $request): ?User
    {
        abort_unless($request->attributes->get(ApiToken::class) instanceof ApiToken || $request->user('web') instanceof User, 401);

        return null;
    }

    /**
     * Recheck an API ownership boundary before locking organization data.
     *
     * @param  string  $id  The target organization.
     * @param  User|null  $actor  The existing browser authorization context.
     * @return Organization
     */
    public function lockForManagement(string $id, ?User $actor): Organization
    {
        abort_if($actor !== null, 403);
        $token = request()->attributes->get(ApiToken::class);
        abort_if($token instanceof ApiToken && $token->organization_id !== null && $token->organization_id !== $id, 404);

        return Models::organization()::query()->lockForUpdate()->findOrFail($id);
    }
}
