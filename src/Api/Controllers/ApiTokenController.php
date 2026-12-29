<?php

namespace MM\Aeris\Api\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use MM\Aeris\Api\Models\ApiToken;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Support\Copy;
use Symfony\Component\HttpFoundation\Response;

class ApiTokenController extends Controller
{
    /**
     * Show nonsensitive portal token metadata.
     *
     * @return Response
     */
    public function index(): Response
    {
        return response()->view('aeris::api.tokens', [
            'tokens' => ApiToken::query()->orderByDesc('id')->paginate(50),
            'categories' => ApiToken::CATEGORIES,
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
        $rules = ['label' => ['required', 'string', 'max:100'], 'permissions' => ['required', 'array:'.implode(',', ApiToken::CATEGORIES)]];
        foreach (ApiToken::CATEGORIES as $category) {
            $rules['permissions.'.$category] = ['sometimes', 'string', Rule::in(['none', 'read', 'write'])];
        }
        $data = $request->validate($rules);
        $abilities = [];
        foreach ($data['permissions'] as $category => $permission) {
            if ($permission !== 'none') {
                $abilities[] = $category.':'.$permission;
            }
        }
        $issued = ApiToken::issue($data['label'], $abilities);

        return response()->json(['secret' => $issued['secret']], 201)->header('Cache-Control', 'no-store');
    }

    /**
     * Rename a credential without modifying its secret or permissions.
     *
     * @param  Request  $request  The new label.
     * @param  int  $token  The token identifier.
     * @return RedirectResponse
     */
    public function update(Request $request, int $token): RedirectResponse
    {
        $data = $request->validate(['label' => ['required', 'string', 'max:100']]);
        ApiToken::query()->findOrFail($token)->update($data);

        return back()->with('status', Copy::text('pages.settings.api.label-updated'));
    }

    /**
     * Invalidate the previous secret and display its replacement exactly once.
     *
     * @param  Request  $request  The explicit rotation request.
     * @param  int  $token  The token identifier.
     * @return JsonResponse
     */
    public function rotate(Request $request, int $token): JsonResponse
    {
        $request->validate(['confirmation' => ['required', 'accepted']]);
        $secret = ApiToken::query()->findOrFail($token)->rotate();

        return response()->json(['secret' => $secret])->header('Cache-Control', 'no-store');
    }

    /**
     * Revoke a credential.
     *
     * @param  Request  $request  The explicit revocation request.
     * @param  int  $token  The token identifier.
     * @return RedirectResponse
     */
    public function destroy(Request $request, int $token): RedirectResponse
    {
        $request->validate(['confirmation' => ['required', 'accepted']]);
        ApiToken::query()->findOrFail($token)->deleteOrFail();

        return back()->with('status', Copy::text('pages.settings.api.deleted'));
    }
}
