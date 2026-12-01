<?php

namespace MM\Aeris\Models;

use Illuminate\Database\Eloquent\Model;

class PortalOrganizationAssignment extends Model
{
    protected $fillable = ['portal_user_id', 'organization_id'];
}
