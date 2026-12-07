<?php

namespace MM\Aeris\Api\Controllers;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use MM\Aeris\Api\Models\ApiToken;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\Models;
use Symfony\Component\HttpFoundation\Response;

class ApiTokenController extends Controller
{
    /**
     * Show nonsensitive token metadata for the portal or selected organization.
     *
     * @param  Request  $request  The authorized browser request.
     * @return Response
     */
    public function index(Request $request): Response
    {
        $organization = $this->owner($request);

        return response()->view('aeris::api.tokens', [
            'organization' => $organization,
            'tokens' => $this->tokens($organization)->orderByDesc('id')->paginate(50),
        ])->header('Cache-Control', 'no-store');
    }

    /**
     * Issue a one-time plaintext response without flashing it into the session.
     *
     * @param  Request  $request  The chosen label and resource permissions.
     * @return JsonResponse
     */
    public function store(Request $request): JsonResponse
    {
        $organization = $this->owner($request);
        $categories = $organization === null ? ['users', 'workers', 'organizations', 'sites', 'domains', 'webhooks', 'demos'] : ['workers', 'organizations', 'sites', 'domains', 'webhooks'];
        $rules = ['label' => ['required', 'string', 'max:100'], 'permissions' => ['required', 'array:'.implode(',', $categories)]];
        foreach ($categories as $category) {
            $choices = match (true) {
                $category === 'demos' => ['none', 'write'],
                $category === 'workers' && $organization !== null => ['none', 'read'],
                default => ['none', 'read', 'write'],
            };
            $rules['permissions.'.$category] = ['sometimes', 'string', Rule::in($choices)];
        }
        $data = $request->validate($rules);
        $abilities = [];
        foreach ($data['permissions'] as $category => $permission) {
            if ($permission !== 'none') {
                $abilities[] = $category.':'.$permission;
            }
        }
        $issued = ApiToken::issue($data['label'], $abilities, $organization?->id);

        return response()->json(['secret' => $issued['secret']], 201)->header('Cache-Control', 'no-store');
    }

    /**
     * Rename a scoped credential without modifying its secret or permissions.
     *
     * @param  Request  $request  The new label.
     * @param  int  $token  The credential identifier.
     * @return RedirectResponse
     */
    public function update(Request $request, int $token): RedirectResponse
    {
        $owner = $this->owner($request);
        $data = $request->validate(['label' => ['required', 'string', 'max:100']]);
        $this->tokens($owner)->findOrFail($token)->update($data);

        return back()->with('status', Copy::text('pages.settings.api.label-updated'));
    }

    /**
     * Invalidate the previous secret and display its replacement exactly once.
     *
     * @param  Request  $request  The explicit rotation request.
     * @param  int  $token  The scoped credential identifier.
     * @return JsonResponse
     */
    public function rotate(Request $request, int $token): JsonResponse
    {
        $owner = $this->owner($request);
        $request->validate(['confirmation' => ['required', 'accepted']]);
        $secret = $this->tokens($owner)->findOrFail($token)->rotate();

        return response()->json(['secret' => $secret])->header('Cache-Control', 'no-store');
    }

    /**
     * Revoke a scoped credential without deleting its owner.
     *
     * @param  Request  $request  The explicit revocation request.
     * @param  int  $token  The scoped credential identifier.
     * @return RedirectResponse
     */
    public function destroy(Request $request, int $token): RedirectResponse
    {
        $owner = $this->owner($request);
        $request->validate(['confirmation' => ['required', 'accepted']]);
        $this->tokens($owner)->findOrFail($token)->deleteOrFail();

        return back()->with('status', Copy::text('pages.settings.api.deleted'));
    }

    /**
     * Resolve ownership independently of a token's numeric identifier.
     *
     * @param  Request  $request  The authorized management route.
     * @return Organization|null Null identifies portal-owned credentials.
     */
    private function owner(Request $request): ?Organization
    {
        $user = $request->user('web');
        abort_unless($user !== null, 401);
        $id = $request->route('organization');
        if ($id === null) {
            abort_unless($user->role === PortalRole::SuperAdmin, 403);

            return null;
        }
        $id = $id instanceof Organization ? $id->id : (int) $id;
        abort_unless($user->role === PortalRole::SuperAdmin
            || ($user->role === PortalRole::OrganizationManager && $user->organizationAssignments()->where('organization_id', $id)->exists()), 404);

        return Models::organization()::query()->lockForUpdate()->findOrFail($id);
    }

    /**
     * Keep portal and organization inventories strictly separate.
     *
     * @param  Organization|null  $owner  The selected ownership boundary.
     * @return Builder<ApiToken>
     */
    private function tokens(?Organization $owner): Builder
    {
        return ApiToken::query()->where('organization_id', $owner?->id);
    }
}
