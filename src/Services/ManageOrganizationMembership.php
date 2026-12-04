<?php

namespace MM\Aeris\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Enums\OrganizationRole;
use MM\Aeris\Models\User;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\Models;

class ManageOrganizationMembership
{
    /**
     * Create the service with its dependencies.
     *
     * @param  OrganizationAccess  $access
     * @return void
     */
    public function __construct(private OrganizationAccess $access) {}

    /**
     * Add an existing user without changing an existing membership.
     *
     * @param  int  $organizationId
     * @param  string  $email
     * @param  OrganizationRole  $role
     * @return void
     */
    public function addExisting(int $organizationId, string $email, OrganizationRole $role): void
    {
        DB::transaction(function () use ($organizationId, $email, $role): void {
            $organization = $this->access->lockForManagement($organizationId, null);
            $users = Models::user()::query()->whereRaw('LOWER(email) = ?', [strtolower($email)])->lockForUpdate()->get();
            if ($users->isEmpty()) {
                throw ValidationException::withMessages(['user_email' => Copy::text('messages.manage-organization-membership.no-user-account-was-found-for-this-44417b3')]);
            }
            if ($users->count() !== 1) {
                throw ValidationException::withMessages(['user_email' => Copy::text('messages.manage-organization-membership.multiple-accounts-match-this-email-resolve-the-8480008')]);
            }
            $user = $users->first();
            if ($organization->users()->whereKey($user->id)->exists()) {
                throw ValidationException::withMessages(['user_email' => Copy::text('messages.manage-organization-membership.this-user-is-already-a-member-of-359be30')]);
            }
            $organization->users()->attach($user->id, ['role' => $role->value]);
        });
    }

    /**
     * Change a membership without deleting the user's independent account.
     *
     * @param  int  $organizationId
     * @param  int  $userId
     * @param  OrganizationRole|null  $role
     * @param  User|null  $actor
     * @return void
     */
    public function change(int $organizationId, int $userId, ?OrganizationRole $role, ?User $actor = null): void
    {
        DB::transaction(function () use ($organizationId, $userId, $role, $actor): void {
            $organization = $this->access->lockForManagement($organizationId, $actor);
            $member = $organization->users()->whereKey($userId)->firstOrFail();
            abort_if($actor !== null && $organization->pivot->role !== OrganizationRole::Owner, 403);
            if ($member->pivot->role === OrganizationRole::Owner && $role !== OrganizationRole::Owner
                && $organization->users()->wherePivot('role', OrganizationRole::Owner->value)->count() <= 1) {
                throw ValidationException::withMessages(['role' => Copy::text('messages.manage-organization-membership.the-last-owner-cannot-be-removed-or-3a966b7')]);
            }
            if ($role === null) {
                Models::user()::query()->lockForUpdate()->findOrFail($member->id);
                $organization->users()->detach($member->id);
            } else {
                $organization->users()->updateExistingPivot($member->id, ['role' => $role->value]);
            }
        });
    }
}
