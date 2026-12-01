<?php

namespace MM\Aeris\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\TwoFactorAuthenticatable;
use MM\Aeris\Database\Factories\UserFactory;
use MM\Aeris\Support\Models;

#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes'])]
class User extends Authenticatable
{
    protected $table = 'users';

    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, TwoFactorAuthenticatable;

    /**
     * Resolve the package factory independently of the consuming application's namespace.
     *
     * @return UserFactory
     */
    protected static function newFactory(): UserFactory
    {
        return UserFactory::new();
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
     * Get the organizations this user belongs to.
     *
     * @return BelongsToMany
     */
    public function organizations(): BelongsToMany
    {
        return $this->belongsToMany(Models::organization(), 'organization_user', 'user_id', 'organization_id')
            ->using(OrganizationMembership::class)
            ->withPivot('role')
            ->withTimestamps();
    }

    /**
     * Check current membership state after locking this user's row in a transaction.
     *
     * @param  int|null  $excludingOrganizationId
     * @return bool
     */
    public function hasOrganizationsForUpdate(?int $excludingOrganizationId = null): bool
    {
        return DB::table('organization_user')
            ->where('user_id', $this->id)
            ->when($excludingOrganizationId !== null, fn ($query) => $query->where('organization_id', '!=', $excludingOrganizationId))
            ->lockForUpdate()
            ->first(['organization_id']) !== null;
    }

    /**
     * Get the user's explicitly linked social identities.
     *
     * @return HasMany
     */
    public function socialAccounts(): HasMany
    {
        return $this->hasMany(UserSocialAccount::class, 'user_id');
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }
}
