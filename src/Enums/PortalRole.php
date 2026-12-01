<?php

namespace MM\Aeris\Enums;

enum PortalRole: string
{
    case SuperAdmin = 'super_admin';
    case OrganizationManager = 'organization_manager';
    case ViewOnly = 'view_only';
}
