<?php

namespace MM\Aeris\Demos\Models;

use Illuminate\Database\Eloquent\Model;

class DemoCredential extends Model
{
    protected $primaryKey = 'demo_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $hidden = ['ciphertext'];

    /**
     * Cast credential deadlines and claims.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['available_at' => 'immutable_datetime', 'expires_at' => 'immutable_datetime', 'claimed_at' => 'immutable_datetime',
            'submission_started_at' => 'immutable_datetime'];
    }
}
