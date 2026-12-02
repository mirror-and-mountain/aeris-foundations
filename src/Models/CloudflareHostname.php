<?php

namespace MM\Aeris\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CloudflareHostname extends Model
{
    protected $fillable = ['zone_id', 'request_key', 'state', 'site_environment_id', 'target_hostname'];

    /**
     * Cast the optional environment identifier.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['site_environment_id' => 'integer'];
    }

    /**
     * Get the verified domain associated with this resource.
     *
     * @return BelongsTo<OrganizationDomain, $this>
     */
    public function domain(): BelongsTo
    {
        return $this->belongsTo(OrganizationDomain::class, 'organization_domain_id');
    }

    /**
     * Get the environment selected for this custom hostname.
     *
     * @return BelongsTo<SiteEnvironment, $this>
     */
    public function environment(): BelongsTo
    {
        return $this->belongsTo(SiteEnvironment::class, 'site_environment_id');
    }
}
