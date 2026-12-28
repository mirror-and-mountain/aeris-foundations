<?php

namespace MM\Aeris\Analytics\Models;

use Illuminate\Database\Eloquent\Model;

class AnalyticsAccount extends Model
{
    public const CUSTOMER = 'customer';

    public const OPERATOR = 'operator';

    protected $fillable = ['account_type', 'account_id', 'umami_user_id', 'username', 'password', 'role', 'synced_hash'];

    protected $hidden = ['password'];

    /**
     * Encrypt the generated Umami password.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['account_id' => 'integer', 'password' => 'encrypted'];
    }
}
