<?php

namespace MM\Aeris\Features\Models;

use Illuminate\Database\Eloquent\Model;

class FeatureConfiguration extends Model
{
    protected $fillable = ['feature', 'scope_key', 'organization_id', 'settings'];

    protected $hidden = ['settings'];

    /**
     * Encrypt configuration, including secrets, without exposing it through serialization.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['settings' => 'encrypted:array', 'organization_id' => 'integer'];
    }
}
