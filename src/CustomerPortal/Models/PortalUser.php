<?php

namespace MM\Aeris\CustomerPortal\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use MM\Aeris\CustomerPortal\Notifications\ResetPassword;

class PortalUser extends Authenticatable
{
    use Notifiable;

    protected $fillable = ['name', 'email', 'password'];

    protected $hidden = ['password', 'remember_token'];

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
