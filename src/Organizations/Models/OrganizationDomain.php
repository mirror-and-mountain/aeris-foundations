<?php

namespace MM\Aeris\Organizations\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use MM\Aeris\Integrations\Cloudflare\Models\CloudflareHostname;
use MM\Aeris\Support\Models;

class OrganizationDomain extends Model
{
    protected $fillable = ['hostname', 'verification_token'];

    protected $hidden = ['verification_token'];

    /**
     * Encrypt the DNS challenge and cast the verification time.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['verification_token' => 'encrypted', 'verified_at' => 'datetime'];
    }

    /**
     * Get the organization that initiated this claim.
     *
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Models::organization());
    }

    /**
     * Get the optional Cloudflare resource reservation.
     *
     * @return HasOne<CloudflareHostname, $this>
     */
    public function cloudflareHostname(): HasOne
    {
        return $this->hasOne(CloudflareHostname::class);
    }
}
