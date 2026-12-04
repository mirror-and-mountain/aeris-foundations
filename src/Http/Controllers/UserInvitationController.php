<?php

namespace MM\Aeris\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use MM\Aeris\Forms\FormFields;
use MM\Aeris\Models\OrganizationInvitation;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\Models;
use Symfony\Component\HttpFoundation\Response;

class UserInvitationController extends Controller
{
    /**
     * Show the acceptance form without sending the token in the URL to the server.
     *
     * @return Response
     */
    public function show(): Response
    {
        return response()->view('aeris::user.invitation')
            ->header('Cache-Control', 'no-store')
            ->header('Referrer-Policy', 'no-referrer');
    }

    /**
     * Consume an invitation and add its authenticated or newly created recipient.
     *
     * @param  Request  $request  The token-bearing invitation request.
     * @return Response|RedirectResponse
     */
    public function accept(Request $request): Response|RedirectResponse
    {
        $token = $request->input('token');
        abort_unless(is_string($token) && preg_match('/\A[a-f0-9]{64}\z/', $token), 404);
        $request->request->remove('token');
        $signedIn = Auth::guard('web')->user();
        if ($signedIn && $signedIn->hasEnabledTwoFactorAuthentication()) {
            abort_unless(hash_equals($signedIn->mfaSessionProof(), (string) $request->session()->get('user_mfa_proof', '')), 403);
        }

        $validator = Validator::make($request->all(), $signedIn ? [] : [
            'name' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', 'max:256', 'confirmed', Password::min(12)],
        ]);
        if ($validator->fails()) {
            return response()->view('aeris::user.invitation', ['errors' => $validator->errors()], 422)
                ->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
        }

        $organizationId = OrganizationInvitation::query()->where('token_hash', hash('sha256', $token))
            ->whereNull('accepted_at')->where('expires_at', '>', now())->value('organization_id');
        abort_if($organizationId === null, 404);
        $extensions = $signedIn ? [] : app(FormFields::class)->validate('user', 'create', $request);
        DB::transaction(function () use ($token, $signedIn, $validator, $organizationId, $extensions): void {
            Models::organization()::query()->lockForUpdate()->findOrFail($organizationId);
            $invitation = OrganizationInvitation::query()->where('token_hash', hash('sha256', $token))
                ->where('organization_id', $organizationId)->whereNull('accepted_at')->where('expires_at', '>', now())->lockForUpdate()->first();
            abort_unless($invitation !== null, 404);
            $matches = Models::user()::query()->whereRaw('LOWER(email) = ?', [$invitation->email])->lockForUpdate()->get();
            if ($signedIn) {
                abort_unless($matches->count() === 1 && $matches->first()->is($signedIn) && $matches->first()->email_verified_at !== null, 403);
                $user = $matches->first();
            } else {
                abort_if($matches->isNotEmpty(), 403, Copy::text('messages.guards.sign-in-to-the-existing-verified-user-a553f7b'));
                $user = new (Models::user())($validator->validated() + ['email' => $invitation->email]);
                $user->email_verified_at = now();
                app(FormFields::class)->save($user, $extensions);
            }

            if (! $user->organizations()->whereKey($invitation->organization_id)->exists()) {
                $user->organizations()->attach($invitation->organization_id, ['role' => $invitation->role->value]);
            }
            $invitation->update(['accepted_at' => now()]);
        });

        return redirect()->route($signedIn ? 'user.home' : 'user.login')
            ->with('status', $signedIn ? Copy::text('messages.user-invitation-controller.invitation-accepted-0087286') : Copy::text('messages.user-invitation-controller.account-created-sign-in-to-continue-e12d422'));
    }
}
