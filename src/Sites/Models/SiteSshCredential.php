<?php

namespace MM\Aeris\Sites\Models;

use Illuminate\Database\Eloquent\Model;

class SiteSshCredential extends Model
{
    protected $fillable = ['site_environment_id', 'private_key', 'public_key', 'fingerprint', 'state', 'error', 'rotated_at', 'rotate_after'];

    protected $hidden = ['private_key'];

    /**
     * Encrypt automation secrets and interpret rotation timestamps.
     *
     * @return array<string, string> The credential casts.
     */
    protected function casts(): array
    {
        return ['private_key' => 'encrypted', 'rotated_at' => 'datetime', 'rotate_after' => 'datetime'];
    }
}
