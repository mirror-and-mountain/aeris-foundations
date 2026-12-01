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
            'organizations' => Models::organization()::query()->orderBy('name')->get(['id', 'name']),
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
            throw ValidationException::withMessages(['email' => 'A portal user already exists for this email.']);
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
            throw ValidationException::withMessages(['email' => 'A portal user already exists for this email.']);
        }

        return back()->with('status', 'Portal user created. Share the initial password securely and ask them to change it.');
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
        $data = $request->validate(['role' => ['required', Rule::enum(PortalRole::class)]]);
        $fields = app(FormFields::class);
        $extensions = $fields->validate('portal_user', 'update', $request);
        DB::connection()->transaction(function () use ($user, $data, $fields, $extensions): void {
            $users = Models::portalUser()::query()->orderBy('id')->lockForUpdate()->get();
            $target = $users->firstWhere('id', $user);
            abort_if($target === null, 404);
            if ($target->role === PortalRole::SuperAdmin && $data['role'] !== PortalRole::SuperAdmin->value
                && $users->where('role', PortalRole::SuperAdmin)->count() <= 1) {
                throw ValidationException::withMessages(['role' => 'The last super admin cannot be demoted.']);
            }
            if ($target->role === PortalRole::OrganizationManager && $data['role'] !== PortalRole::OrganizationManager->value) {
                $target->organizationAssignments()->delete();
            }
            $target->role = $data['role'];
            $fields->save($target, $extensions);
        });

        return back()->with('status', 'Portal user role updated.');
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
                    throw ValidationException::withMessages(['organization_id' => 'This organization is already assigned.']);
                }
                $target->organizationAssignments()->create(['organization_id' => $data['organization_id']]);
            });
        });

        return back()->with('status', 'Organization assigned.');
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

        return back()->with('status', 'Organization assignment removed.');
    }
}
