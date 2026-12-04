<?php

namespace MM\Aeris\Services;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Enums\OrganizationRole;
use MM\Aeris\Forms\FormFields;
use MM\Aeris\Models\Organization;
use MM\Aeris\Models\PortalOrganizationAssignment;
use MM\Aeris\Models\SiteBackup;
use MM\Aeris\Models\User;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\Models;

class OrganizationLifecycle
{
    /**
     * Create the service with its dependencies.
     *
     * @param  OrganizationAccess  $access
     * @return void
     */
    public function __construct(private OrganizationAccess $access) {}

    /**
     * Validate the same organization details for creation and editing.
     *
     * @param  Request  $request  The authorized organization request.
     * @param  int|null  $ignoreId  The current organization when editing.
     * @return array<string, mixed>
     */
    public function details(Request $request, ?int $ignoreId = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'string', 'max:63', 'regex:/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', Rule::unique('organizations', 'slug')->ignore($ignoreId)],
        ]) + app(FormFields::class)->validate('organization', $ignoreId === null ? 'create' : 'update', $request);
    }

    /**
     * Create an organization with its verified user as owner.
     *
     * @param  User  $user  The verified owner.
     * @param  array<string, mixed>  $data  Validated core and extension attributes.
     * @return Organization
     */
    public function createForUser(User $user, array $data): Organization
    {
        try {
            return DB::transaction(function () use ($user, $data): Organization {
                $user = Models::user()::query()->lockForUpdate()->findOrFail($user->id);
                abort_unless($user->email_verified_at !== null, 403, Copy::text('messages.guards.a-verified-email-address-is-required-da70383'));
                $organization = new (Models::organization());
                $organization->forceFill($data)->saveOrFail();
                $organization->users()->attach($user, ['role' => OrganizationRole::Owner->value]);

                return $organization;
            });
        } catch (UniqueConstraintViolationException $exception) {
            report($exception);
            throw ValidationException::withMessages(['slug' => Copy::text('messages.organization-lifecycle.this-organization-slug-is-already-in-use-e000182')]);
        }
    }

    /**
     * Rename an organization after rechecking ownership or management access.
     *
     * @param  int  $id  The target organization.
     * @param  User|null  $actor  The owner, or null for a portal operator.
     * @param  array<string, mixed>  $data  Validated core and extension attributes.
     * @return void
     */
    public function update(int $id, ?User $actor, array $data): void
    {
        try {
            DB::transaction(function () use ($id, $actor, $data): void {
                $organization = $this->lockOwner($id, $actor);
                $organization->forceFill($data)->saveOrFail();
            });
        } catch (UniqueConstraintViolationException $exception) {
            report($exception);
            throw ValidationException::withMessages(['slug' => Copy::text('messages.organization-lifecycle.this-organization-slug-is-already-in-use-e000182')]);
        }
    }

    /**
     * Delete an organization after explicit confirmation, retaining user accounts.
     *
     * @param  int  $id
     * @param  User|null  $actor
     * @param  string  $confirmation
     * @return void
     */
    public function delete(int $id, ?User $actor, string $confirmation): void
    {
        DB::connection()->transaction(function () use ($id, $actor, $confirmation): void {
            PortalOrganizationAssignment::query()->where('organization_id', $id)->lockForUpdate()->get();
            DB::transaction(function () use ($id, $actor, $confirmation): void {
                $organization = $this->lockOwner($id, $actor);
                if ($confirmation !== $organization->slug) {
                    throw ValidationException::withMessages(['confirmation' => Copy::text('messages.organization-lifecycle.enter-the-current-organization-slug-to-confirm-cbf594d')]);
                }
                if ($organization->sites()->exists() || $organization->domains()->exists() || $organization->workerAssignments()->exists()) {
                    throw ValidationException::withMessages(['organization' => Copy::text('messages.organization-lifecycle.remove-or-transfer-all-site-domain-and-a0bb201')]);
                }
                if (SiteBackup::where('organization_id', $organization->id)->exists()) {
                    throw ValidationException::withMessages(['organization' => Copy::text('messages.organization-lifecycle.delete-retained-site-backups-before-deleting-this-b3993d2')]);
                }
                if ($organization->onboardingRequests()->where('state', 'pending')->exists()) {
                    throw ValidationException::withMessages(['organization' => Copy::text('messages.organization-lifecycle.review-the-unresolved-onboarding-delivery-before-deleting-5b52edf')]);
                }
                $memberIds = $organization->users()->orderBy('users.id')->pluck('users.id');
                $members = Models::user()::query()->whereIn('id', $memberIds)->orderBy('id')->lockForUpdate()->get();
                $organization->users()->detach($members->modelKeys());
                PortalOrganizationAssignment::query()->where('organization_id', $id)->delete();
                $organization->deleteOrFail();
            });
        });
    }

    /**
     * Lock the organization and require the user to be an owner.
     *
     * @param  int  $id
     * @param  User|null  $actor
     * @return Organization
     */
    private function lockOwner(int $id, ?User $actor): Organization
    {
        $organization = $this->access->lockForManagement($id, $actor);
        abort_if($actor !== null && $organization->pivot->role !== OrganizationRole::Owner, 403);

        return $organization;
    }
}
