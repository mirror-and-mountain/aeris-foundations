<?php

namespace MM\Aeris\CustomerPortal\Controllers;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MM\Aeris\CustomerPortal\Models\PortalMembership;
use MM\Aeris\CustomerPortal\Models\PortalUser;
use MM\Aeris\CustomerPortal\Services\CustomerAccess;
use MM\Aeris\CustomerPortal\Services\CustomerSsh;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Organizations\Services\BillingContact;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\Models;
use Throwable;

class OperatorCustomerAccountController extends Controller
{
    /**
     * List customer portal accounts and their organization memberships.
     *
     * @param  Request  $request  Search filters.
     * @return View
     */
    public function index(Request $request): View
    {
        $filters = $request->validate(['q' => ['nullable', 'string', 'max:100']]);
        $query = PortalUser::query()->with(['memberships.organization']);
        if ($search = trim($filters['q'] ?? '')) {
            $query->where(fn ($query) => $query->where('name', 'like', '%'.$search.'%')
                ->orWhere('email', 'like', '%'.$search.'%'));
        }

        return view('aeris::customers.index', [
            'customers' => $query->orderBy('name')->orderBy('id')->paginate(50)->withQueryString(),
        ]);
    }

    /**
     * Show a customer account and its organization associations.
     *
     * @param  int  $customer  Customer identifier.
     * @return View
     */
    public function edit(int $customer): View
    {
        $record = PortalUser::query()->with(['memberships.organization.sites', 'memberships.sites'])
            ->findOrFail($customer);
        $organizations = Models::organization()::query()->with('sites')->orderBy('name')->get();
        $organizationIds = $record->memberships->pluck('organization_id');
        $ownerCounts = PortalMembership::query()->whereIn('organization_id', $organizationIds)->where('role', 'owner')
            ->selectRaw('organization_id, COUNT(*) as owners')->groupBy('organization_id')->pluck('owners', 'organization_id');

        return view('aeris::customers.edit', [
            'customer' => $record,
            'organizations' => $organizations,
            'ownerCounts' => $ownerCounts,
        ]);
    }

    /**
     * Show the explicit account deletion confirmation.
     *
     * @param  int  $customer  Customer identifier.
     * @return View
     */
    public function confirmDelete(int $customer): View
    {
        return view('aeris::customers.delete', [
            'customer' => PortalUser::query()->with('memberships.organization')->findOrFail($customer),
        ]);
    }

    /**
     * Update customer contact details, invalidating email verification on change.
     *
     * @param  Request  $request  Validated account details.
     * @param  int  $customer  Customer identifier.
     * @return RedirectResponse
     */
    public function update(Request $request, int $customer): RedirectResponse
    {
        $request->merge(['email' => mb_strtolower(trim((string) $request->input('email')))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'email' => ['required', 'email:rfc', 'max:254'],
        ]);

        try {
            DB::transaction(function () use ($data, $customer): void {
                $record = PortalUser::query()->lockForUpdate()->findOrFail($customer);
                $email = mb_strtolower($data['email']);
                if (PortalUser::query()->whereKeyNot($record->id)->whereRaw('LOWER(email) = ?', [$email])->exists()) {
                    throw ValidationException::withMessages([
                        'email' => Copy::text('messages.customers.email-already-in-use'),
                    ]);
                }
                if (mb_strtolower($record->email) !== $email) {
                    Password::broker('customers')->deleteToken($record);
                    $record->email_verified_at = null;
                }
                $record->name = $data['name'];
                $record->email = $email;
                $record->saveOrFail();
            });
        } catch (UniqueConstraintViolationException $exception) {
            if (! PortalUser::query()->whereRaw('LOWER(email) = ?', [$data['email']])->exists()) {
                throw $exception;
            }
            throw ValidationException::withMessages(['email' => Copy::text('messages.customers.email-already-in-use')]);
        }

        return back()->with('status', Copy::text('messages.customers.account-updated'));
    }

    /**
     * Send a reset link through the customer password broker and notification channel.
     *
     * @param  int  $customer  Customer identifier.
     * @return RedirectResponse
     */
    public function sendResetLink(int $customer): RedirectResponse
    {
        $record = PortalUser::query()->findOrFail($customer);
        try {
            $status = Password::broker('customers')->sendResetLink(['email' => $record->email]);
        } catch (Throwable $exception) {
            report($exception);

            return back()->withErrors(['email' => Copy::text('messages.customers.reset-link-failed')]);
        }
        if ($status !== 'passwords.sent') {
            return back()->withErrors(['email' => Copy::text('messages.customers.reset-link-failed')]);
        }

        return back()->with('status', Copy::text('messages.customers.reset-link-sent'));
    }

    /**
     * Add the customer to an organization with validated role and site scope.
     *
     * @param  Request  $request  Organization, role and optional site assignments.
     * @param  int  $customer  Customer identifier.
     * @param  CustomerAccess  $access  Shared membership boundary.
     * @return RedirectResponse
     */
    public function addMembership(Request $request, int $customer, CustomerAccess $access): RedirectResponse
    {
        $data = $request->validate([
            'organization_id' => ['required', 'ulid'],
            'role' => ['required', Rule::in(['owner', 'reader', 'site_admin'])],
            'site_ids' => ['sometimes', 'array'],
            'site_ids.*' => ['required', 'ulid', 'distinct'],
        ]);
        DB::transaction(function () use ($customer, $data, $access): void {
            PortalUser::query()->lockForUpdate()->findOrFail($customer);
            $organization = Models::organization()::query()->lockForUpdate()->findOrFail($data['organization_id']);
            if (PortalMembership::query()->where('organization_id', $organization->id)->where('portal_user_id', $customer)->exists()) {
                throw ValidationException::withMessages(['organization_id' => Copy::text('messages.customers.already-a-member')]);
            }
            $siteIds = $access->validateSites($organization, $data['role'], $data['site_ids'] ?? []);
            $member = PortalMembership::create([
                'organization_id' => $organization->id,
                'portal_user_id' => $customer,
                'role' => $data['role'],
            ]);
            $member->sites()->sync($siteIds);
        });

        return back()->with('status', Copy::text('messages.customers.organization-added'));
    }

    /**
     * Change a customer's organization role and site assignments safely.
     *
     * @param  Request  $request  Membership details.
     * @param  int  $customer  Customer identifier.
     * @param  int  $membership  Membership identifier.
     * @param  CustomerAccess  $access  Shared membership boundary.
     * @param  CustomerSsh  $ssh  Access revocation service.
     * @return RedirectResponse
     */
    public function updateMembership(Request $request, int $customer, int $membership, CustomerAccess $access, CustomerSsh $ssh): RedirectResponse
    {
        $data = $request->validate([
            'role' => ['required', Rule::in(['owner', 'reader', 'site_admin'])],
            'site_ids' => ['sometimes', 'array'],
            'site_ids.*' => ['required', 'ulid', 'distinct'],
        ]);
        $environmentIds = DB::transaction(function () use ($customer, $membership, $data, $access, $ssh): array {
            PortalUser::query()->lockForUpdate()->findOrFail($customer);
            $snapshot = PortalMembership::query()->where('portal_user_id', $customer)->findOrFail($membership);
            $organization = Models::organization()::query()->lockForUpdate()->findOrFail($snapshot->organization_id);
            $member = PortalMembership::query()->where('portal_user_id', $customer)->lockForUpdate()->findOrFail($membership);
            $siteIds = $access->validateSites($organization, $data['role'], $data['site_ids'] ?? []);
            $access->assertOwnerRemains($member, $data['role']);
            $environmentIds = $ssh->markOrganization($organization->id);
            $ssh->pruneMember($member, $data['role'], $siteIds);
            $member->update(['role' => $data['role']]);
            $member->sites()->sync($siteIds);

            return $environmentIds;
        });
        $failed = false;
        foreach ($environmentIds as $environmentId) {
            $failed = ! $ssh->reconcile($environmentId) || $failed;
        }
        if ($failed) {
            return back()->withErrors(['ssh' => Copy::text('messages.customers.ssh-revocation-pending')]);
        }

        return back()->with('status', Copy::text('messages.customers.membership-updated'));
    }

    /**
     * Remove an organization membership without removing its last owner.
     *
     * @param  int  $customer  Customer identifier.
     * @param  int  $membership  Membership identifier.
     * @param  CustomerAccess  $access  Shared membership boundary.
     * @param  CustomerSsh  $ssh  Access revocation service.
     * @return RedirectResponse
     */
    public function removeMembership(int $customer, int $membership, CustomerAccess $access, CustomerSsh $ssh): RedirectResponse
    {
        $ids = DB::transaction(function () use ($customer, $membership, $access, $ssh): array {
            PortalUser::query()->lockForUpdate()->findOrFail($customer);
            $snapshot = PortalMembership::query()->where('portal_user_id', $customer)->findOrFail($membership);
            Models::organization()::query()->lockForUpdate()->findOrFail($snapshot->organization_id);
            $member = PortalMembership::query()->where('portal_user_id', $customer)->lockForUpdate()->findOrFail($membership);
            $access->assertOwnerRemains($member, null);
            $ids = $ssh->markOrganization($member->organization_id);
            $ssh->pruneMember($member, null);
            $member->deleteOrFail();

            return $ids;
        });
        $failed = false;
        foreach ($ids as $environmentId) {
            $failed = ! $ssh->reconcile($environmentId) || $failed;
        }
        if ($failed) {
            return back()->withErrors(['ssh' => Copy::text('messages.customers.ssh-revocation-pending')]);
        }

        return back()->with('status', Copy::text('messages.customers.membership-removed'));
    }

    /**
     * Delete a customer account after confirmation and safe SSH/owner cleanup.
     *
     * @param  Request  $request  Email confirmation.
     * @param  int  $customer  Customer identifier.
     * @param  BillingContact  $contact  Required organization billing contact.
     * @param  CustomerSsh  $ssh  Access revocation service.
     * @return RedirectResponse
     */
    public function destroy(Request $request, int $customer, BillingContact $contact, CustomerSsh $ssh): RedirectResponse
    {
        $data = $request->validate(['confirmation' => ['required', 'string']]);
        $environmentIds = DB::transaction(function () use ($customer, $data, $contact, $ssh): array {
            $record = PortalUser::query()->lockForUpdate()->findOrFail($customer);
            if (! hash_equals($record->email, $data['confirmation'])) {
                throw ValidationException::withMessages([
                    'confirmation' => Copy::text('messages.customers.confirm-email-address'),
                ]);
            }
            $members = PortalMembership::query()->where('portal_user_id', $customer)->orderBy('organization_id')->get();
            $organizationIds = $members->pluck('organization_id')->unique()->sort()->values();
            $organizations = Models::organization()::query()->whereIn('id', $organizationIds)->orderBy('id')->lockForUpdate()->get();
            foreach ($organizations as $organization) {
                if (! $contact->complete($organization) || $organization->billing_contact_updated_at === null) {
                    throw ValidationException::withMessages([
                        'confirmation' => Copy::text('messages.customers.deletion-requires-billing-contact', ['organization' => $organization->name]),
                    ]);
                }
            }
            $members = PortalMembership::query()->where('portal_user_id', $customer)->orderBy('organization_id')->lockForUpdate()->get();
            $environmentIds = [];
            foreach ($members as $member) {
                $environmentIds = [...$environmentIds, ...$ssh->markOrganization($member->organization_id)];
                $ssh->pruneMember($member, null);
            }
            Password::broker('customers')->deleteToken($record);
            $record->deleteOrFail();

            return array_values(array_unique($environmentIds));
        });
        $failed = false;
        foreach ($environmentIds as $environmentId) {
            $failed = ! $ssh->reconcile($environmentId) || $failed;
        }
        if ($failed) {
            return redirect()->route('management.customers.index')
                ->with('status', Copy::text('messages.customers.account-deleted-ssh-pending'));
        }

        return redirect()->route('management.customers.index')->with('status', Copy::text('messages.customers.account-deleted'));
    }
}
