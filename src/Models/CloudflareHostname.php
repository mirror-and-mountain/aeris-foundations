<?php

namespace MM\Aeris\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CloudflareHostname extends Model
{
    protected $fillable = ['zone_id', 'request_key', 'state'];

    /**
     * Get the verified domain associated with this resource.
     *
     * @return BelongsTo<OrganizationDomain, $this>
     */
    public function domain(): BelongsTo
    {
        return $this->belongsTo(OrganizationDomain::class, 'organization_domain_id');
    }
}
