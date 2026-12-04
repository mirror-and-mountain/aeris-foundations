<?php

namespace MM\Aeris\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Models\Organization;
use MM\Aeris\Models\User;
use MM\Aeris\Services\CreateUserAccount;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\Models;

class UserManagementController extends Controller
{
    /**
     * Show the form for creating an independent user account.
     *
     * @return View The user creation page.
     */
    public function create(): View
    {
        return view('aeris::management.user-create');
    }

    /**
     * List users and their organization memberships for management.
     *
     * @param  Request  $request
     * @return View
     */
    public function index(Request $request): View
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'organization' => ['nullable', 'integer', 'min:1'],
        ]);
        $portalUser = $request->user('management');
        $assignedIds = $portalUser->role === PortalRole::OrganizationManager
            ? $portalUser->organizationAssignments()->pluck('organization_id')->all() : null;
        $query = Models::user()::query()->with(['organizations' => fn ($query) => $query->select('organizations.id', 'name', 'slug')
            ->when($assignedIds !== null, fn ($query) => $query->whereIn('organizations.id', $assignedIds))]);
        if ($assignedIds !== null) {
            $query->whereHas('organizations', fn ($query) => $query->whereIn('organizations.id', $assignedIds));
        }
        if ($search = $filters['q'] ?? null) {
            $query->where(fn ($query) => $query->where('name', 'like', '%'.$search.'%')->orWhere('email', 'like', '%'.$search.'%'));
        }
        if ($organization = $filters['organization'] ?? null) {
            $query->whereHas('organizations', fn ($query) => $query->whereKey($organization));
        }

        return view('aeris::management.users', [
            'users' => $query->orderBy('name')->orderBy('id')->paginate(50)->withQueryString(),
            'organizations' => Models::organization()::query()->when($assignedIds !== null, fn ($query) => $query->whereIn('id', $assignedIds))
                ->orderBy('name')->get(['id', 'name']),
        ]);
    }

    /**
     * Create an independent user without sending an invitation.
     *
     * @param  Request  $request
     * @param  CreateUserAccount  $creator
     * @return RedirectResponse
     */
    public function store(Request $request, CreateUserAccount $creator): RedirectResponse
    {
        $creator->create($request);

        return redirect()->route('management.users.index')
            ->with('status', Copy::text('messages.user-management-controller.user-created-share-the-initial-password-securely-c18b053'));
    }

    /**
     * Permanently remove a confirmed account only if it has no memberships.
     *
     * @param  Request  $request
     * @param  int  $user
     * @return RedirectResponse
     */
    public function destroy(Request $request, int $user): RedirectResponse
    {
        $data = $request->validate(['confirmation' => ['required', 'string']]);
        DB::transaction(function () use ($user, $data): void {
            $user = Models::user()::query()->lockForUpdate()->findOrFail($user);
            if ($user->hasOrganizationsForUpdate()) {
                throw ValidationException::withMessages(['user' => Copy::text('messages.user-management-controller.this-account-belongs-to-an-organization-manage-a458ba7')]);
            }
            if (! hash_equals($user->email, $data['confirmation'])) {
                throw ValidationException::withMessages(['confirmation' => Copy::text('messages.user-management-controller.enter-the-user-email-address-to-confirm-58df676')]);
            }
            $user->deleteOrFail();
        });

        return redirect()->route('management.users.index')->with('status', Copy::text('messages.user-management-controller.unattached-user-account-deleted-1a0858b'));
    }
}
