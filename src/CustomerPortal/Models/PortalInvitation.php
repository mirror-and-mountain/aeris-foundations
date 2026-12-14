<?php

namespace MM\Aeris\CustomerPortal\Models;

use Illuminate\Database\Eloquent\Model;

class PortalInvitation extends Model
{
    protected $fillable = ['organization_id', 'invited_by', 'operator_invited_by', 'issuer_type', 'email', 'role', 'site_ids', 'token_hash', 'expires_at', 'accepted_at'];

    protected $hidden = ['token_hash'];

    /**
     * Cast invitation state.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['site_ids' => 'array', 'expires_at' => 'datetime', 'accepted_at' => 'datetime'];
    }
}
