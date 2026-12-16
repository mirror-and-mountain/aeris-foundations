<?php

namespace MM\Aeris\CustomerPortal\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use MM\Aeris\CustomerPortal\Models\PortalMembership;
use MM\Aeris\CustomerPortal\Models\PortalUser;

class CustomerMfaPolicy
{
    /**
     * Check the signed-in customer's MFA proof.
     *
     * @param  Request  $request  Browser session.
     * @return bool
     */
    public function hasProof(Request $request): bool
    {
        $user = $request->user('customer');

        return $user !== null && $this->hasProofFor($request, $user);
    }

    /**
     * Check proof against the current persisted enrollment.
     *
     * @param  Request  $request  Browser session.
     * @param  PortalUser  $user  Current customer.
     * @return bool
     */
    public function hasProofFor(Request $request, PortalUser $user): bool
    {
        return $user->hasEnabledTwoFactorAuthentication()
            && hash_equals($user->mfaSessionProof(), (string) $request->session()->get('customer_mfa_proof'));
    }

    /**
     * Suspend only the customer identity until the enrolled factor is verified.
     *
     * @param  Request  $request  Browser session.
     * @param  PortalUser  $user  Current customer.
     * @return RedirectResponse
     */
    public function challenge(Request $request, PortalUser $user): RedirectResponse
    {
        $request->session()->put('customer_mfa_pending', [
            'id' => $user->getKey(),
            'password_version' => hash_hmac('sha256', $user->password, config('app.key')),
            'secret_proof' => $user->mfaSessionProof(), 'expires' => time() + 300,
        ]);
        auth('customer')->logout();
        $request->session()->forget(['customer_password_version', 'customer_mfa_proof']);

        return redirect()->route('customer.mfa.challenge');
    }

    /**
     * Determine whether any current membership requires MFA.
     *
     * @param  PortalUser  $user  Customer.
     * @return bool
     */
    public function requiredForUser(PortalUser $user): bool
    {
        return $user->memberships()->whereHas('organization', fn (Builder $query) => $query->where('require_customer_mfa', true))->exists();
    }

    /**
     * Build an organization ID subquery restricted to this session's MFA access.
     *
     * @param  Request  $request  Authenticated browser session.
     * @return Builder
     */
    public function accessibleOrganizationIds(Request $request): Builder
    {
        $query = PortalMembership::query()->where('portal_user_id', $request->user('customer')->getKey())
            ->select('organization_id');
        if (! $this->hasProof($request)) {
            $query->whereHas('organization', fn (Builder $organization) => $organization->where('require_customer_mfa', false));
        }

        return $query;
    }

    /**
     * Check whether this session can access an organization.
     *
     * @param  Request  $request  Authenticated browser session.
     * @param  string  $organization  Organization identifier.
     * @return bool
     */
    public function organizationAllowed(Request $request, string $organization): bool
    {
        return $this->accessibleOrganizationIds($request)->where('organization_id', $organization)->exists();
    }
}
