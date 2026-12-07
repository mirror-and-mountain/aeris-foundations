<?php

namespace MM\Aeris\Users\Models;

use Illuminate\Database\Eloquent\Model;

class PortalOrganizationAssignment extends Model
{
    protected $fillable = ['user_id', 'organization_id'];
}
