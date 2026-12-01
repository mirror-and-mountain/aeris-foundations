<?php

namespace MM\Aeris\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use MM\Aeris\Enums\OrganizationRole;
use MM\Aeris\Support\Models;

class OrganizationInvitation extends Model
{
    protected $fillable = ['organization_id', 'email', 'role', 'token_hash', 'expires_at', 'accepted_at'];

    protected $hidden = ['token_hash'];

    /**
     * Cast the invitation state and role.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['role' => OrganizationRole::class, 'expires_at' => 'datetime', 'accepted_at' => 'datetime'];
    }

    /**
     * Get the organization that issued the invitation.
     *
     * @return BelongsTo
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Models::organization());
    }
}
