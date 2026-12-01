<?php

namespace MM\Aeris\Models;

use Illuminate\Database\Eloquent\Model;

class SiteAddressClaim extends Model
{
    public $timestamps = false;

    protected $fillable = ['hostname', 'site_environment_id'];
}
