<?php

namespace MM\Aeris\CustomerPortal\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use MM\Aeris\CustomerPortal\Notifications\ResetPassword;

class PortalUser extends Authenticatable
{
    use Notifiable, TwoFactorAuthenticatable;

    protected $fillable = ['name', 'email', 'password'];

    protected $hidden = ['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes'];

    /**
     * Bind session proof to this customer's current enrolled secret.
     *
     * @return string
     */
    public function mfaSessionProof(): string
    {
        return hash_hmac('sha256', $this->getAuthIdentifier().':'.$this->two_factor_secret, config('app.key'));
    }

    /**
     * Cast secrets and verification state.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['password' => 'hashed', 'email_verified_at' => 'datetime'];
    }

    /**
     * Get this customer's organization memberships.
     *
     * @return HasMany
     */
    public function memberships(): HasMany
    {
        return $this->hasMany(PortalMembership::class);
    }

    /**
     * Send a reset URL bound to the customer broker, never the operator broker.
     *
     * @param  string  $token  One-time reset token.
     * @return void
     */
    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new ResetPassword($token));
    }
}
