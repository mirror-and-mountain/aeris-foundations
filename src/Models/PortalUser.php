<?php

namespace MM\Aeris\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use MM\Aeris\Enums\PortalRole;

#[Fillable(['name', 'email', 'password', 'role'])]
#[Hidden(['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes'])]
class PortalUser extends Authenticatable
{
    use Notifiable, TwoFactorAuthenticatable;

    protected $table = 'portal_users';

    /**
     * Get the organizations explicitly assigned to this portal user.
     *
     * @return HasMany
     */
    public function organizationAssignments(): HasMany
    {
        return $this->hasMany(PortalOrganizationAssignment::class, 'portal_user_id');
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
