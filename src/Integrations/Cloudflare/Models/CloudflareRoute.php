<?php

namespace MM\Aeris\Integrations\Cloudflare\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CloudflareRoute extends Model
{
    protected $guarded = ['id'];

    /**
     * Decode the explicitly configured origin TLS options.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['origin_request' => 'array', 'site_environment_id' => 'integer'];
    }

    /**
     * Resolve the portal-managed tunnel.
     *
     * @return BelongsTo<CloudflareDeployment, $this>
     */
    public function deployment(): BelongsTo
    {
        return $this->belongsTo(CloudflareDeployment::class, 'cloudflare_deployment_id');
    }

    public function dnsZoneId(): string
    {
        return $this->zone_id ?? $this->deployment->zone_id;
    }
}
