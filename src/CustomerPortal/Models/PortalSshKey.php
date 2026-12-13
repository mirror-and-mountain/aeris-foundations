<?php

namespace MM\Aeris\CustomerPortal\Models;

use Illuminate\Database\Eloquent\Model;

class PortalSshKey extends Model
{
    protected $fillable = ['portal_user_id', 'site_environment_id', 'public_keys'];

    /**
     * Decode the customer's public key list.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['public_keys' => 'array'];
    }
}
