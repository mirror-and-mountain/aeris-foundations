<?php

namespace MM\Aeris\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

class WorkerConnection extends Model
{
    protected $fillable = ['name', 'url', 'token', 'server_label', 'tags'];

    protected $hidden = ['token'];

    /**
     * Encrypt worker credentials at rest.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['token' => 'encrypted', 'tags' => 'array'];
    }

    /**
     * Get this worker's optional Cloudflare tunnel reservation.
     *
     * @return HasOne<CloudflareTunnel, $this>
     */
    public function cloudflareTunnel(): HasOne
    {
        return $this->hasOne(CloudflareTunnel::class);
    }
}
