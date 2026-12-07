<?php

namespace MM\Aeris\Integrations\Cloudflare\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CloudflareDeployment extends Model
{
    protected $guarded = ['id'];

    /**
     * List routes explicitly owned by this portal.
     *
     * @return HasMany<CloudflareRoute, $this>
     */
    public function routes(): HasMany
    {
        return $this->hasMany(CloudflareRoute::class);
    }
}
