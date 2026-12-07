<?php

namespace MM\Aeris\Auth\Services;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Forms\FormFields;
use MM\Aeris\Support\Copy;
use MM\Aeris\Users\Models\User;

class UpdateAccountDetails
{
    /**
     * Update an account's name and email without carrying verification to a new address.
     *
     * @param  array{name: string, email: string}  $data
     * @param  User  $user  The authenticated account.
     * @param  array<string, mixed>  $extensions  Validated custom profile fields.
     * @return bool Whether the email address changed.
     */
    public function update(User $user, array $data, array $extensions = []): bool
    {
        $email = strtolower($data['email']);
        $duplicate = fn () => $user->newQuery()->whereKeyNot($user->getKey())
            ->whereRaw('LOWER(email) = ?', [$email])->exists();
        try {
            $emailChanged = DB::connection($user->getConnectionName())->transaction(function () use ($user, $data, $email, $duplicate, $extensions): bool {
                $current = $user->newQuery()->lockForUpdate()->findOrFail($user->getKey());
                if ($duplicate()) {
                    throw ValidationException::withMessages(['email' => Copy::text('messages.users.accounts.details.an-account-already-exists-for-this-email')]);
                }
                $emailChanged = strtolower($current->email) !== $email;
                $current->name = $data['name'];
                $current->email = $email;
                if ($emailChanged) {
                    $current->email_verified_at = null;
                }
                app(FormFields::class)->save($current, $extensions);

                return $emailChanged;
            });
            $user->refresh();

            return $emailChanged;
        } catch (UniqueConstraintViolationException $exception) {
            if (! $duplicate()) {
                throw $exception;
            }
            throw ValidationException::withMessages(['email' => Copy::text('messages.users.accounts.details.an-account-already-exists-for-this-email')]);
        }
    }
}
