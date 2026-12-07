<?php

namespace MM\Aeris\Users\Controllers;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MM\Aeris\Api\Models\ApiToken;
use MM\Aeris\Api\Support\ApiResources;
use MM\Aeris\Auth\Rules\ValidUserPassword;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Forms\FormFields;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\Models;
use MM\Aeris\Users\Models\User;

class OperatorUserController extends Controller
{
    /**
     * List users and their organization assignments.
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
        $query = Models::user()::query()->with('organizationAssignments');
        if ($search = $filters['q'] ?? null) {
            $query->where(fn ($query) => $query->where('name', 'like', '%'.$search.'%')->orWhere('email', 'like', '%'.$search.'%'));
        }
        if ($role = $filters['role'] ?? null) {
            $query->where('role', $role);
        }

        return view('aeris::users.index', [
            'portalUsers' => $query->orderBy('name')->orderBy('id')->paginate(50)->withQueryString(),
        ]);
    }

    /**
     * Show the user creation form.
     *
     * @return View The creation page.
     */
    public function create(): View
    {
        return view('aeris::users.form', ['portalUser' => null, 'organizations' => collect()]);
    }

    /**
     * Show a user's details and assigned organizations.
     *
     * @param  int  $user  The user identifier.
     * @return View The edit page.
     */
    public function edit(int $user): View
    {
        return view('aeris::users.form', [
            'portalUser' => Models::user()::query()->with('organizationAssignments')->findOrFail($user),
            'organizations' => Models::organization()::query()->orderBy('name')->get(['id', 'name']),
        ]);
    }

    /**
     * Show a separate confirmation before deleting a user.
     *
     * @param  int  $user  The user identifier.
     * @return View The deletion confirmation page.
     */
    public function confirmDelete(int $user): View
    {
        return view('aeris::users.delete', [
            'portalUser' => Models::user()::query()->findOrFail($user),
        ]);
    }

    /**
     * Create a user with an explicitly chosen role.
     *
     * @param  Request  $request  The authorized super-admin request.
     * @return RedirectResponse|JsonResponse
     */
    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'confirmed', Password::min(12), new ValidUserPassword],
            'role' => ['required', Rule::enum(PortalRole::class)],
        ]);
        $email = strtolower($data['email']);
        $fields = app(FormFields::class);
        $extensions = $fields->validate('user', 'create', $request);
        if (Models::user()::query()->whereRaw('LOWER(email) = ?', [$email])->exists()) {
            throw ValidationException::withMessages(['email' => Copy::text('messages.users.operators.a-portal-user-already-exists-for-this')]);
        }
        try {
            $user = DB::transaction(function () use ($data, $email, $fields, $extensions): User {
                $user = new (Models::user())(['name' => $data['name'], 'email' => $email, 'password' => $data['password'], 'role' => $data['role']]);
                $fields->save($user, $extensions);

                return $user;
            });
        } catch (UniqueConstraintViolationException $exception) {
            if (! Models::user()::query()->whereRaw('LOWER(email) = ?', [$email])->exists()) {
                throw $exception;
            }
            throw ValidationException::withMessages(['email' => Copy::text('messages.users.operators.a-portal-user-already-exists-for-this')]);
        }

        return $this->mutationSuccess($request, Copy::text('messages.users.operators.portal-user-created-share-the-initial-password'), route('management.users.index'), ApiResources::user($user), 201);
    }

    /**
     * Change a role without removing the last super administrator.
     *
     * @param  Request  $request  The authorized super-admin request.
     * @param  int  $user  The target user.
     * @return RedirectResponse|JsonResponse
     */
    public function update(Request $request, int $user): RedirectResponse|JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'email' => ['sometimes', 'required', 'email', 'max:255'],
            'role' => ['required', Rule::enum(PortalRole::class)],
        ]);
        $fields = app(FormFields::class);
        $extensions = $fields->validate('user', 'update', $request);
        $browserId = $request->attributes->get(ApiToken::class) instanceof ApiToken ? null : $request->user('web')?->id;
        try {
            DB::connection()->transaction(function () use ($browserId, $user, $data, $fields, $extensions): void {
                $users = Models::user()::query()->orderBy('id')->lockForUpdate()->get();
                $target = $users->firstWhere('id', $user);
                abort_if($target === null, 404);
                if ($target->id === $browserId && $data['role'] !== PortalRole::SuperAdmin->value) {
                    throw ValidationException::withMessages(['role' => Copy::text('messages.users.operators.you-cannot-remove-your-own-super-admin')]);
                }
                if ($target->role === PortalRole::SuperAdmin && $data['role'] !== PortalRole::SuperAdmin->value
                    && $users->where('role', PortalRole::SuperAdmin)->count() <= 1) {
                    throw ValidationException::withMessages(['role' => Copy::text('messages.users.operators.the-last-super-admin-cannot-be-demoted')]);
                }
                if ($target->role === PortalRole::OrganizationManager && $data['role'] !== PortalRole::OrganizationManager->value) {
                    $target->organizationAssignments()->delete();
                }
                if (isset($data['email'])) {
                    $email = strtolower($data['email']);
                    if ($users->contains(fn ($other) => $other->id !== $target->id && strtolower($other->email) === $email)) {
                        throw ValidationException::withMessages(['email' => Copy::text('messages.users.operators.a-portal-user-already-exists-for-this')]);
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
            if (! isset($data['email']) || ! Models::user()::query()->whereKeyNot($user)->whereRaw('LOWER(email) = ?', [strtolower($data['email'])])->exists()) {
                throw $exception;
            }
            throw ValidationException::withMessages(['email' => Copy::text('messages.users.operators.a-portal-user-already-exists-for-this')]);
        }

        return $this->mutationSuccess($request, Copy::text('messages.users.operators.portal-user-updated'), data: ApiResources::user(Models::user()::query()->findOrFail($user)));
    }

    /**
     * Delete a confirmed user without removing the current or last super admin.
     *
     * @param  Request  $request  The deletion confirmation.
     * @param  int  $user  The target user.
     * @return RedirectResponse|JsonResponse The directory page or confirmed API result.
     */
    public function destroy(Request $request, int $user): RedirectResponse|JsonResponse
    {
        $data = $request->validate(['confirmation' => ['required', 'string']]);
        $browserId = $request->attributes->get(ApiToken::class) instanceof ApiToken ? null : $request->user('web')?->id;
        DB::transaction(function () use ($browserId, $user, $data): void {
            $users = Models::user()::query()->orderBy('id')->lockForUpdate()->get();
            $target = $users->firstWhere('id', $user);
            abort_if($target === null, 404);
            if ($target->id === $browserId) {
                throw ValidationException::withMessages(['user' => Copy::text('messages.users.operators.you-cannot-delete-the-account-you-are')]);
            }
            if ($target->role === PortalRole::SuperAdmin && $users->where('role', PortalRole::SuperAdmin)->count() <= 1) {
                throw ValidationException::withMessages(['user' => Copy::text('messages.users.operators.the-last-super-admin-cannot-be-deleted')]);
            }
            if (! hash_equals($target->email, $data['confirmation'])) {
                throw ValidationException::withMessages(['confirmation' => Copy::text('messages.users.operators.enter-the-portal-user-s-email-address')]);
            }
            $target->deleteOrFail();
        });

        return $this->mutationSuccess($request, Copy::text('messages.users.operators.portal-user-deleted'), route('management.users.index'));
    }

    /**
     * Assign an existing organization to an organization manager.
     *
     * @param  Request  $request
     * @param  int  $user
     * @return RedirectResponse|JsonResponse
     */
    public function assign(Request $request, int $user): RedirectResponse|JsonResponse
    {
        $data = $request->validate(['organization_id' => ['required', 'integer', 'min:1']]);
        DB::connection()->transaction(function () use ($user, $data): void {
            $target = Models::user()::query()->lockForUpdate()->findOrFail($user);
            abort_unless($target->role === PortalRole::OrganizationManager, 409);
            DB::transaction(function () use ($target, $data): void {
                Models::organization()::query()->lockForUpdate()->findOrFail($data['organization_id']);
                if ($target->organizationAssignments()->where('organization_id', $data['organization_id'])->exists()) {
                    throw ValidationException::withMessages(['organization_id' => Copy::text('messages.users.operators.this-organization-is-already-assigned')]);
                }
                $target->organizationAssignments()->create(['organization_id' => $data['organization_id']]);
            });
        });

        return $this->mutationSuccess($request, Copy::text('messages.users.operators.organization-assigned'));
    }

    /**
     * Remove an organization assignment without changing its users or data.
     *
     * @param  Request  $request  The browser or independent API request.
     * @param  int  $user
     * @param  int  $assignment
     * @return RedirectResponse|JsonResponse
     */
    public function unassign(Request $request, int $user, int $assignment): RedirectResponse|JsonResponse
    {
        DB::connection()->transaction(function () use ($user, $assignment): void {
            $target = Models::user()::query()->lockForUpdate()->findOrFail($user);
            $target->organizationAssignments()->lockForUpdate()->findOrFail($assignment)->deleteOrFail();
        });

        return $this->mutationSuccess($request, Copy::text('messages.users.operators.organization-assignment-removed'));
    }
}
