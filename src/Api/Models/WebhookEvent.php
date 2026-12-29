<?php

namespace MM\Aeris\Api\Models;

use Illuminate\Database\Eloquent\Model;

class WebhookEvent extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'type', 'payload', 'created_at'];

    /**
     * Keep the original payload and owner immutable across delivery retries.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['payload' => 'array', 'created_at' => 'datetime'];
    }
}
