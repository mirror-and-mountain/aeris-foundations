<?php

namespace MM\Aeris\Organizations\Services;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Backups\Models\SiteBackup;
use MM\Aeris\CustomerPortal\Models\PortalBillingAccount;
use MM\Aeris\CustomerPortal\Models\PortalPurchase;
use MM\Aeris\Forms\FormFields;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Support\Copy;
use MM\Aeris\Users\Models\PortalOrganizationAssignment;
use MM\Aeris\Users\Models\User;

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
     * @param  string|null  $ignoreId  The current organization when editing.
     * @return array<string, mixed>
     */
    public function details(Request $request, ?string $ignoreId = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'string', 'max:63', 'regex:/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', Rule::unique('organizations', 'slug')->ignore($ignoreId)],
        ]) + app(FormFields::class)->validate('organization', $ignoreId === null ? 'create' : 'update', $request);
    }

    /**
     * Rename an organization after rechecking ownership or management access.
     *
     * @param  string  $id  The target organization.
     * @param  User|null  $actor  The owner, or null for a portal operator.
     * @param  array<string, mixed>  $data  Validated core and extension attributes.
     * @return void
     */
    public function update(string $id, ?User $actor, array $data): void
    {
        try {
            DB::transaction(function () use ($id, $actor, $data): void {
                $organization = $this->lockOwner($id, $actor);
                $organization->forceFill($data)->saveOrFail();
            });
        } catch (UniqueConstraintViolationException $exception) {
            report($exception);
            throw ValidationException::withMessages(['slug' => Copy::text('messages.organizations.lifecycle.this-organization-slug-is-already-in-use')]);
        }
    }

    /**
     * Delete an organization after explicit confirmation, retaining user accounts.
     *
     * @param  string  $id
     * @param  User|null  $actor
     * @param  string  $confirmation
     * @return void
     */
    public function delete(string $id, ?User $actor, string $confirmation): void
    {
        DB::connection()->transaction(function () use ($id, $actor, $confirmation): void {
            PortalOrganizationAssignment::query()->where('organization_id', $id)->lockForUpdate()->get();
            DB::transaction(function () use ($id, $actor, $confirmation): void {
                $organization = $this->lockOwner($id, $actor);
                if ($confirmation !== $organization->slug) {
                    throw ValidationException::withMessages(['confirmation' => Copy::text('messages.organizations.lifecycle.enter-the-current-organization-slug-to-confirm')]);
                }
                if ($organization->sites()->exists() || $organization->domains()->exists() || $organization->workerAssignments()->exists()) {
                    throw ValidationException::withMessages(['organization' => Copy::text('messages.organizations.lifecycle.remove-or-transfer-all-site-domain-and')]);
                }
                if (SiteBackup::where('organization_id', $organization->id)->exists()) {
                    throw ValidationException::withMessages(['organization' => Copy::text('messages.organizations.lifecycle.delete-retained-site-backups-before-deleting-this')]);
                }
                if (PortalBillingAccount::where('organization_id', $id)->exists() || PortalPurchase::where('organization_id', $id)->exists()) {
                    throw ValidationException::withMessages(['organization' => 'This organization has retained billing records and cannot be deleted.']);
                }
                PortalOrganizationAssignment::query()->where('organization_id', $id)->delete();
                $organization->deleteOrFail();
            });
        });
    }

    /**
     * Lock the organization and require the user to be an owner.
     *
     * @param  string  $id
     * @param  User|null  $actor
     * @return Organization
     */
    private function lockOwner(string $id, ?User $actor): Organization
    {
        $organization = $this->access->lockForManagement($id, $actor);

        return $organization;
    }
}
