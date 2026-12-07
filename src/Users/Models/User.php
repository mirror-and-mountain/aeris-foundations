<?php

namespace MM\Aeris\Users\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use MM\Aeris\Database\Factories\UserFactory;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Support\Concerns\TransactionalModelEvents;

#[Fillable(['name', 'email', 'password', 'role'])]
#[Hidden(['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes'])]
class User extends Authenticatable
{
    use HasFactory, Notifiable, TransactionalModelEvents, TwoFactorAuthenticatable;

    protected static function newFactory(): UserFactory
    {
        return UserFactory::new();
    }

    protected $table = 'users';

    /**
     * Get the organizations explicitly assigned to this user.
     *
     * @return HasMany
     */
    public function organizationAssignments(): HasMany
    {
        return $this->hasMany(PortalOrganizationAssignment::class, 'user_id');
    }

    /**
     * Bind MFA proof to this account and its current enrolled secret.
     *
     * @return string
     */
    public function mfaSessionProof(): string
    {
        return hash_hmac('sha256', $this->getAuthIdentifier().':'.$this->two_factor_secret, config('app.key'));
    }

    /**
     * Cast the account's password and verification date.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => PortalRole::class,
        ];
    }
}
