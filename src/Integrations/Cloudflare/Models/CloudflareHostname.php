<?php

namespace MM\Aeris\Integrations\Cloudflare\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use MM\Aeris\Organizations\Models\OrganizationDomain;
use MM\Aeris\Sites\Models\SiteEnvironment;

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
        return ['site_environment_id' => 'integer', 'validation' => 'array', 'validated_at' => 'datetime'];
    }

    /**
     * Require successful routing and certificate checks for this exact connection.
     *
     * @return bool Whether the saved check permits selecting this custom address.
     */
    public function readyForUse(): bool
    {
        return $this->state === 'recorded' && $this->validated_at !== null
            && ($this->validation['hostname'] ?? null) === $this->domain?->hostname
            && $this->target_hostname !== null && ($this->validation['origin'] ?? null) === $this->target_hostname
            && ($this->validation['status'] ?? null) === 'active'
            && ($this->validation['certificate'] ?? null) === 'active'
            && ($this->validation['dns_matches'] ?? false) === true;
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
