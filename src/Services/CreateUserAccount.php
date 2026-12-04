<?php

namespace MM\Aeris\Services;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Forms\FormFields;
use MM\Aeris\Models\User;
use MM\Aeris\Rules\ValidUserPassword;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\Models;

class CreateUserAccount
{
    /**
     * Create an independent unverified user.
     *
     * @param  Request  $request  The authorized registration or administrative request.
     * @return User
     */
    public function create(Request $request): User
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'confirmed', Password::min(12), new ValidUserPassword],
        ]);
        $email = strtolower($data['email']);
        $fields = app(FormFields::class);
        $extensions = $fields->validate('user', 'create', $request);
        if (Models::user()::query()->whereRaw('LOWER(email) = ?', [$email])->exists()) {
            throw ValidationException::withMessages(['email' => Copy::text('messages.create-user-account.an-account-already-exists-for-this-email-1bdf039')]);
        }
        try {
            return DB::transaction(function () use ($data, $email, $fields, $extensions): User {
                $user = new (Models::user())(['name' => $data['name'], 'email' => $email, 'password' => $data['password']]);
                $fields->save($user, $extensions);

                return $user;
            });
        } catch (UniqueConstraintViolationException $exception) {
            if (! Models::user()::query()->whereRaw('LOWER(email) = ?', [$email])->exists()) {
                throw $exception;
            }
            throw ValidationException::withMessages(['email' => Copy::text('messages.create-user-account.an-account-already-exists-for-this-email-1bdf039')]);
        }
    }
}
