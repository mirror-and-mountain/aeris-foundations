<?php

namespace MM\Aeris\CustomerPortal\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MM\Aeris\CustomerPortal\Models\PortalInvitation;
use MM\Aeris\CustomerPortal\Models\PortalMembership;
use MM\Aeris\CustomerPortal\Models\PortalUser;
use MM\Aeris\CustomerPortal\Services\CustomerAccess;
use MM\Aeris\CustomerPortal\Services\CustomerInvitationReturn;
use MM\Aeris\CustomerPortal\Services\CustomerInvitations;
use MM\Aeris\CustomerPortal\Services\CustomerMfaPolicy;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Support\Models;

class CustomerInvitationController extends Controller
{
    /**
     * Issue an expiring one-time invitation after locking the owner boundary.
     *
     * @param  Request  $request  Invitation details.
     * @param  string  $organization  Organization identifier.
     * @param  CustomerAccess  $access  Membership boundary.
     * @param  CustomerInvitations  $invitations  Invitation mail delivery.
     * @return RedirectResponse
     */
    public function store(Request $request, string $organization, CustomerAccess $access, CustomerInvitations $invitations): RedirectResponse
    {
        $data = $request->validate(['email' => ['required', 'email:rfc', 'max:254'], 'role' => ['required', 'in:owner,reader,site_admin'],
            'site_ids' => ['sometimes', 'array'], 'site_ids.*' => ['required', 'ulid', 'distinct']]);
        $token = bin2hex(random_bytes(32));
        $invitation = DB::transaction(function () use ($request, $organization, $access, $data, $token): PortalInvitation {
            $org = $access->lockOwner($request, $organization);
            $ids = $access->validateSites($org, $data['role'], $data['site_ids'] ?? []);
            $email = strtolower($data['email']);
            if (PortalMembership::where('organization_id', $organization)->whereHas('user', fn ($query) => $query->where('email', $email))->exists()) {
                throw ValidationException::withMessages(['email' => 'That customer is already a member.']);
            }

            return PortalInvitation::create(['organization_id' => $organization, 'invited_by' => $request->user('customer')->id,
                'email' => $email, 'role' => $data['role'], 'site_ids' => $ids, 'token_hash' => hash('sha256', $token),
                'expires_at' => now()->addDays(7)]);
        });
        if (! $invitations->send($invitation, $token)) {
            return back()->withErrors(['email' => 'The invitation was recorded, but email delivery failed. Send a new invitation to retry.']);
        }

        return back()->with('status', 'Invitation sent.');
    }

    /**
     * Show an invitation without exposing its token through referrers or caches.
     *
     * @param  Request  $request  Browser session.
     * @param  string  $token  Raw one-time invitation token.
     * @return Response
     */
    public function show(Request $request, string $token): Response
    {
        $invitation = $this->invitation($token);
        $existing = PortalUser::where('email', $invitation->email)->exists();
        if ($existing) {
            app(CustomerInvitationReturn::class)->remember($request, $invitation, $token);
        }

        return response()->view('aeris::customer.invitation', [
            'invitation' => $invitation, 'token' => $token,
            'existing' => $existing,
        ])->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }

    /**
     * Consume an invitation only for its intended email and currently authorized issuer.
     *
     * @param  Request  $request  Existing or new customer details.
     * @param  string  $token  Raw one-time token.
     * @param  CustomerAccess  $access  Membership boundary.
     * @return RedirectResponse
     */
    public function accept(Request $request, string $token, CustomerAccess $access): RedirectResponse
    {
        $invitation = $this->invitation($token);
        $user = $request->user('customer');
        if ($user !== null && $user->email !== $invitation->email) {
            abort(403, 'Sign in with the invited customer account.');
        }
        $existing = PortalUser::where('email', $invitation->email)->first();
        if ($existing !== null && $user === null) {
            app(CustomerInvitationReturn::class)->remember($request, $invitation, $token);

            return redirect()->route('customer.login')->withErrors(['email' => 'Sign in with the invited account, then open the invitation again.']);
        }
        $data = $user === null ? $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'password' => ['required', 'string', 'min:12', 'max:256', 'confirmed'],
        ]) : [];
        $result = DB::transaction(function () use ($request, $invitation, $user, $data, $access, $token): array {
            $operator = $invitation->issuer_type === 'operator' && $invitation->operator_invited_by !== null
                ? Models::user()::whereKey($invitation->operator_invited_by)->lockForUpdate()->first() : null;
            $org = Models::organization()::query()->lockForUpdate()->findOrFail($invitation->organization_id);
            $current = PortalInvitation::whereKey($invitation->id)->lockForUpdate()->firstOrFail();
            abort_if($current->accepted_at !== null || $current->expires_at->isPast()
                || ! hash_equals($current->token_hash, hash('sha256', $token)), 404);
            if ($user !== null) {
                $user = PortalUser::whereKey($user->getKey())->lockForUpdate()->first();
                if (! $user || ! hash_equals(hash_hmac('sha256', $user->password, config('app.key')),
                    (string) $request->session()->get('customer_password_version'))) {
                    return ['action' => 'login'];
                }
                if ($user->hasEnabledTwoFactorAuthentication() && ! app(CustomerMfaPolicy::class)->hasProofFor($request, $user)) {
                    return ['action' => 'challenge', 'user' => $user];
                }
            }
            $authorized = match ($current->issuer_type) {
                'customer' => $current->invited_by !== null && PortalMembership::where('organization_id', $org->id)
                    ->where('portal_user_id', $current->invited_by)->where('role', 'owner')->exists(),
                'operator' => $operator !== null && $operator->id === $current->operator_invited_by
                    && ($operator->role === PortalRole::SuperAdmin || ($operator->role === PortalRole::OrganizationManager
                        && $operator->organizationAssignments()->where('organization_id', $org->id)->exists())),
                'api' => true,
                default => false,
            };
            abort_unless($authorized, 409, 'The invitation is no longer authorized.');
            $ids = $access->validateSites($org, $current->role, $current->site_ids);
            $customer = $user ?? PortalUser::create(['name' => $data['name'], 'email' => $current->email, 'password' => $data['password']]);
            abort_unless($customer->email === $current->email, 403);
            if (PortalMembership::where('organization_id', $org->id)->where('portal_user_id', $customer->id)->exists()) {
                throw ValidationException::withMessages(['email' => 'This account is already a member.']);
            }
            $customer->forceFill(['email_verified_at' => $customer->email_verified_at ?? now()])->saveOrFail();
            $member = PortalMembership::create(['organization_id' => $org->id, 'portal_user_id' => $customer->id, 'role' => $current->role]);
            $member->sites()->sync($ids);
            $current->update(['accepted_at' => now()]);

            return ['action' => 'accepted', 'user' => $customer];
        });
        if ($result['action'] !== 'accepted') {
            app(CustomerInvitationReturn::class)->remember($request, $invitation, $token);
            if ($result['action'] === 'challenge') {
                return app(CustomerMfaPolicy::class)->challenge($request, $result['user']);
            }
            Auth::guard('customer')->logout();
            $request->session()->forget(['customer_password_version', 'customer_mfa_proof']);

            return redirect()->route('customer.login');
        }
        $user = $result['user'];
        Auth::guard('customer')->login($user);
        $request->session()->regenerate();
        $request->session()->put('customer_password_version', hash_hmac('sha256', $user->password, config('app.key')));
        $request->session()->forget('customer_invitation_return');

        return redirect()->route('customer.organizations.show', $invitation->organization_id)->with('status', 'Invitation accepted.');
    }

    /**
     * Resolve only an unexpired, unused invitation.
     *
     * @param  string  $token  Raw token.
     * @return PortalInvitation
     */
    private function invitation(#[\SensitiveParameter] string $token): PortalInvitation
    {
        abort_unless(preg_match('/\A[a-f0-9]{64}\z/', $token) === 1, 404);

        return PortalInvitation::where('token_hash', hash('sha256', $token))->whereNull('accepted_at')
            ->where('expires_at', '>', now())->firstOrFail();
    }
}
