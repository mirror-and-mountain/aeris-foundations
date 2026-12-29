<?php

namespace MM\Aeris\CustomerPortal\Services;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use MM\Aeris\CustomerPortal\Models\PortalMembership;
use MM\Aeris\CustomerPortal\Models\PortalUser;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\Models;

class CustomerAccounts
{
    public function __construct(private CustomerAccess $access, private CustomerSsh $ssh) {}

    /**
     * Update customer contact details, invalidating email verification and reset links on an email change.
     *
     * @param  int  $customer  Customer identifier.
     * @param  array{name?: string, email?: string}  $data  Validated details; absent keys are unchanged.
     * @return void
     */
    public function updateDetails(int $customer, array $data): void
    {
        $email = isset($data['email']) ? mb_strtolower(trim($data['email'])) : null;
        try {
            DB::transaction(function () use ($customer, $data, $email): void {
                $record = PortalUser::query()->lockForUpdate()->findOrFail($customer);
                if ($email !== null) {
                    if (PortalUser::query()->whereKeyNot($record->id)->whereRaw('LOWER(email) = ?', [$email])->exists()) {
                        throw ValidationException::withMessages(['email' => Copy::text('messages.customers.email-already-in-use')]);
                    }
                    if (mb_strtolower($record->email) !== $email) {
                        Password::broker('customers')->deleteToken($record);
                        $record->email_verified_at = null;
                    }
                    $record->email = $email;
                }
                if (isset($data['name'])) {
                    $record->name = $data['name'];
                }
                $record->saveOrFail();
            });
        } catch (UniqueConstraintViolationException $exception) {
            if ($email === null || ! PortalUser::query()->whereKeyNot($customer)->whereRaw('LOWER(email) = ?', [$email])->exists()) {
                throw $exception;
            }
            throw ValidationException::withMessages(['email' => Copy::text('messages.customers.email-already-in-use')]);
        }
    }

    /**
     * Change a membership's role and site assignments, keeping an owner and pruning revoked SSH access.
     *
     * @param  int  $customer  Customer identifier.
     * @param  int  $membership  Membership identifier belonging to the customer.
     * @param  string  $role  The new role.
     * @param  array<int, string>|null  $siteIds  The complete site assignment, or null to keep a site administrator's current sites.
     * @return bool Whether SSH access was reconciled on every affected worker.
     */
    public function updateMembership(int $customer, int $membership, string $role, ?array $siteIds): bool
    {
        $environmentIds = DB::transaction(function () use ($customer, $membership, $role, $siteIds): array {
            PortalUser::query()->lockForUpdate()->findOrFail($customer);
            $snapshot = PortalMembership::query()->where('portal_user_id', $customer)->findOrFail($membership);
            $organization = Models::organization()::query()->lockForUpdate()->findOrFail($snapshot->organization_id);
            $member = PortalMembership::query()->where('portal_user_id', $customer)->lockForUpdate()->findOrFail($membership);
            $siteIds ??= $role === 'site_admin' ? $member->sites()->pluck('sites.id')->all() : [];
            $siteIds = $this->access->validateSites($organization, $role, $siteIds);
            $this->access->assertOwnerRemains($member, $role);
            $environmentIds = $this->ssh->markOrganization($organization->id);
            $this->ssh->pruneMember($member, $role, $siteIds);
            $member->update(['role' => $role]);
            $member->syncSites($siteIds);

            return $environmentIds;
        });
        $reconciled = true;
        foreach ($environmentIds as $environmentId) {
            $reconciled = $this->ssh->reconcile($environmentId) && $reconciled;
        }

        return $reconciled;
    }
}
