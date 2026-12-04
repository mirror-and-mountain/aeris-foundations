<?php

namespace MM\Aeris\Services;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Enums\OrganizationRole;
use MM\Aeris\Forms\FormFields;
use MM\Aeris\Models\User;
use MM\Aeris\Rules\ValidUserPassword;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\Models;

class CreateOrganizationUser
{
    /**
     * Create the service with its dependencies.
     *
     * @param  OrganizationAccess  $access
     * @return void
     */
    public function __construct(private OrganizationAccess $access) {}

    /**
     * Create a new user and their first membership as a single transaction.
     *
     * @param  Request  $request  The authorized creation request.
     * @param  int  $organizationId  The organization receiving the membership.
     * @param  User|null  $actor  The owner, or null for a portal operator.
     * @return void
     */
    public function create(Request $request, int $organizationId, ?User $actor): void
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'confirmed', Password::min(12), new ValidUserPassword],
            'role' => ['required', Rule::enum(OrganizationRole::class)],
        ]);
        $email = strtolower($data['email']);
        $fields = app(FormFields::class);
        $extensions = $fields->validate('user', 'create', $request);

        try {
            DB::transaction(function () use ($organizationId, $actor, $data, $email, $fields, $extensions): void {
                $organization = $this->access->lockForManagement($organizationId, $actor);
                abort_if($actor !== null && $organization->pivot->role !== OrganizationRole::Owner, 403);
                if (Models::user()::query()->whereRaw('LOWER(email) = ?', [$email])->exists()) {
                    throw ValidationException::withMessages(['email' => Copy::text('messages.create-organization-user.a-user-account-already-exists-for-this-7d89c57')]);
                }

                $user = new (Models::user())(['name' => $data['name'], 'email' => $email, 'password' => $data['password']]);
                $fields->save($user, $extensions);
                $organization->users()->attach($user->id, ['role' => $data['role']]);
            });
        } catch (UniqueConstraintViolationException $exception) {
            if (! Models::user()::query()->whereRaw('LOWER(email) = ?', [$email])->exists()) {
                throw $exception;
            }

            throw ValidationException::withMessages(['email' => Copy::text('messages.create-organization-user.a-user-account-already-exists-for-this-7d89c57')]);
        }
    }
}
