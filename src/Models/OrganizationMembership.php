<?php

namespace MM\Aeris\Models;

use Illuminate\Database\Eloquent\Relations\Pivot;
use MM\Aeris\Enums\OrganizationRole;

class OrganizationMembership extends Pivot
{
    /**
     * Cast the membership role to its supported enum.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['role' => OrganizationRole::class];
    }
}
