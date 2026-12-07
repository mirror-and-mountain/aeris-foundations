<?php

namespace MM\Aeris\Sites\Models;

use Illuminate\Database\Eloquent\Model;

class SiteAddressClaim extends Model
{
    public $timestamps = false;

    protected $fillable = ['hostname', 'site_environment_id'];

    /**
     * Normalize ownership identifiers across database drivers.
     *
     * @return array<string, string> Attribute casts.
     */
    protected function casts(): array
    {
        return ['site_environment_id' => 'integer'];
    }
}
