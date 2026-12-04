<?php

namespace MM\Aeris\Http\Controllers;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Forms\FormFields;
use MM\Aeris\Models\Organization;
use MM\Aeris\Rules\ValidUserPassword;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\Models;

class PortalUserController extends Controller
{
    /**
     * List portal users and their organization assignments.
     *
     * @param  Request  $request
     * @return View
     */
    public function index(Request $request): View
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'role' => ['nullable', Rule::enum(PortalRole::class)],
        ]);
        $query = Models::portalUser()::query()->with('organizationAssignments');
        if ($search = $filters['q'] ?? null) {
            $query->where(fn ($query) => $query->where('name', 'like', '%'.$search.'%')->orWhere('email', 'like', '%'.$search.'%'));
        }
        if ($role = $filters['role'] ?? null) {
            $query->where('role', $role);
        }

        return view('aeris::management.portal-users', [
            'portalUsers' => $query->orderBy('name')->orderBy('id')->paginate(50)->withQueryString(),
        ]);
    }

    /**
     * Show the portal user creation form.
     *
     * @return View The creation page.
     */
    public function create(): View
    {
        return view('aeris::management.portal-user-form', ['portalUser' => null, 'organizations' => collect()]);
    }

    /**
     * Show a portal user's details and assigned organizations.
     *
     * @param  int  $user  The portal user identifier.
     * @return View The edit page.
     */
    public function edit(int $user): View
    {
        return view('aeris::management.portal-user-form', [
            'portalUser' => Models::portalUser()::query()->with('organizationAssignments')->findOrFail($user),
            'organizations' => Models::organization()::query()->orderBy('name')->get(['id', 'name']),
        ]);
    }

    /**
     * Show a separate confirmation before deleting a portal user.
     *
     * @param  int  $user  The portal user identifier.
     * @return View The deletion confirmation page.
     */
    public function confirmDelete(int $user): View
    {
        return view('aeris::management.portal-user-delete', [
            'portalUser' => Models::portalUser()::query()->findOrFail($user),
        ]);
    }

    /**
     * Create a portal user with an explicitly chosen role.
     *
     * @param  Request  $request  The authorized super-admin request.
     * @return RedirectResponse
     */
    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'confirmed', Password::min(12), new ValidUserPassword],
            'role' => ['required', Rule::enum(PortalRole::class)],
        ]);
        $email = strtolower($data['email']);
        $fields = app(FormFields::class);
        $extensions = $fields->validate('portal_user', 'create', $request);
        if (Models::portalUser()::query()->whereRaw('LOWER(email) = ?', [$email])->exists()) {
            throw ValidationException::withMessages(['email' => Copy::text('messages.portal-user-controller.a-portal-user-already-exists-for-this-1b5666f')]);
        }
        try {
            DB::transaction(function () use ($data, $email, $fields, $extensions): void {
                $user = new (Models::portalUser())(['name' => $data['name'], 'email' => $email, 'password' => $data['password'], 'role' => $data['role']]);
                $fields->save($user, $extensions);
            });
        } catch (UniqueConstraintViolationException $exception) {
            if (! Models::portalUser()::query()->whereRaw('LOWER(email) = ?', [$email])->exists()) {
                throw $exception;
            }
            throw ValidationException::withMessages(['email' => Copy::text('messages.portal-user-controller.a-portal-user-already-exists-for-this-1b5666f')]);
        }

        return redirect()->route('management.portal-users.index')->with('status', Copy::text('messages.portal-user-controller.portal-user-created-share-the-initial-password-fbe8c65'));
    }

    /**
     * Change a role without removing the last super administrator.
     *
     * @param  Request  $request  The authorized super-admin request.
     * @param  int  $user  The target portal user.
     * @return RedirectResponse
     */
    public function update(Request $request, int $user): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'email' => ['sometimes', 'required', 'email', 'max:255'],
            'role' => ['required', Rule::enum(PortalRole::class)],
        ]);
        $fields = app(FormFields::class);
        $extensions = $fields->validate('portal_user', 'update', $request);
        try {
            DB::connection()->transaction(function () use ($request, $user, $data, $fields, $extensions): void {
                $users = Models::portalUser()::query()->orderBy('id')->lockForUpdate()->get();
                $target = $users->firstWhere('id', $user);
                abort_if($target === null, 404);
                if ($target->id === $request->user('management')->id && $data['role'] !== PortalRole::SuperAdmin->value) {
                    throw ValidationException::withMessages(['role' => Copy::text('messages.portal-user-controller.you-cannot-remove-your-own-super-admin-f258717')]);
                }
                if ($target->role === PortalRole::SuperAdmin && $data['role'] !== PortalRole::SuperAdmin->value
                    && $users->where('role', PortalRole::SuperAdmin)->count() <= 1) {
                    throw ValidationException::withMessages(['role' => Copy::text('messages.portal-user-controller.the-last-super-admin-cannot-be-demoted-edbc034')]);
                }
                if ($target->role === PortalRole::OrganizationManager && $data['role'] !== PortalRole::OrganizationManager->value) {
                    $target->organizationAssignments()->delete();
                }
                if (isset($data['email'])) {
                    $email = strtolower($data['email']);
                    if ($users->contains(fn ($other) => $other->id !== $target->id && strtolower($other->email) === $email)) {
                        throw ValidationException::withMessages(['email' => Copy::text('messages.portal-user-controller.a-portal-user-already-exists-for-this-1b5666f')]);
                    }
                    if (strtolower($target->email) !== $email) {
                        $target->email_verified_at = null;
                    }
                    $target->email = $email;
                }
                if (isset($data['name'])) {
                    $target->name = $data['name'];
                }
                $target->role = $data['role'];
                $fields->save($target, $extensions);
            });
        } catch (UniqueConstraintViolationException $exception) {
            if (! isset($data['email']) || ! Models::portalUser()::query()->whereKeyNot($user)->whereRaw('LOWER(email) = ?', [strtolower($data['email'])])->exists()) {
                throw $exception;
            }
            throw ValidationException::withMessages(['email' => Copy::text('messages.portal-user-controller.a-portal-user-already-exists-for-this-1b5666f')]);
        }

        return back()->with('status', Copy::text('messages.portal-user-controller.portal-user-updated-b9320f0'));
    }

    /**
     * Delete a confirmed portal user without removing the current or last super admin.
     *
     * @param  Request  $request  The deletion confirmation.
     * @param  int  $user  The target portal user.
     * @return RedirectResponse The directory page.
     */
    public function destroy(Request $request, int $user): RedirectResponse
    {
        $data = $request->validate(['confirmation' => ['required', 'string']]);
        DB::transaction(function () use ($request, $user, $data): void {
            $users = Models::portalUser()::query()->orderBy('id')->lockForUpdate()->get();
            $target = $users->firstWhere('id', $user);
            abort_if($target === null, 404);
            if ($target->id === $request->user('management')->id) {
                throw ValidationException::withMessages(['user' => Copy::text('messages.portal-user-controller.you-cannot-delete-the-account-you-are-aa07219')]);
            }
            if ($target->role === PortalRole::SuperAdmin && $users->where('role', PortalRole::SuperAdmin)->count() <= 1) {
                throw ValidationException::withMessages(['user' => Copy::text('messages.portal-user-controller.the-last-super-admin-cannot-be-deleted-3935928')]);
            }
            if (! hash_equals($target->email, $data['confirmation'])) {
                throw ValidationException::withMessages(['confirmation' => Copy::text('messages.portal-user-controller.enter-the-portal-user-s-email-address-99a146e')]);
            }
            $target->deleteOrFail();
        });

        return redirect()->route('management.portal-users.index')->with('status', Copy::text('messages.portal-user-controller.portal-user-deleted-3708d8e'));
    }

    /**
     * Assign an existing organization to an organization manager.
     *
     * @param  Request  $request
     * @param  int  $user
     * @return RedirectResponse
     */
    public function assign(Request $request, int $user): RedirectResponse
    {
        $data = $request->validate(['organization_id' => ['required', 'integer', 'min:1']]);
        DB::connection()->transaction(function () use ($user, $data): void {
            $target = Models::portalUser()::query()->lockForUpdate()->findOrFail($user);
            abort_unless($target->role === PortalRole::OrganizationManager, 409);
            DB::transaction(function () use ($target, $data): void {
                Models::organization()::query()->lockForUpdate()->findOrFail($data['organization_id']);
                if ($target->organizationAssignments()->where('organization_id', $data['organization_id'])->exists()) {
                    throw ValidationException::withMessages(['organization_id' => Copy::text('messages.portal-user-controller.this-organization-is-already-assigned-98c5aa7')]);
                }
                $target->organizationAssignments()->create(['organization_id' => $data['organization_id']]);
            });
        });

        return back()->with('status', Copy::text('messages.portal-user-controller.organization-assigned-2af1856'));
    }

    /**
     * Remove an organization assignment without changing its users or data.
     *
     * @param  int  $user
     * @param  int  $assignment
     * @return RedirectResponse
     */
    public function unassign(int $user, int $assignment): RedirectResponse
    {
        DB::connection()->transaction(function () use ($user, $assignment): void {
            $target = Models::portalUser()::query()->lockForUpdate()->findOrFail($user);
            $target->organizationAssignments()->lockForUpdate()->findOrFail($assignment)->deleteOrFail();
        });

        return back()->with('status', Copy::text('messages.portal-user-controller.organization-assignment-removed-f0973aa'));
    }
}
