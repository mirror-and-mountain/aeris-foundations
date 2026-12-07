<?php

namespace MM\Aeris\Api\Models;

use Illuminate\Database\Eloquent\Model;

class WebhookDelivery extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'webhook_endpoint_id', 'webhook_event_id', 'state', 'attempts', 'next_attempt_at',
        'lease', 'leased_until', 'started_at', 'delivered_at', 'http_status', 'error'];

    /**
     * Cast retry counters and durable queue leases.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['attempts' => 'integer', 'http_status' => 'integer', 'next_attempt_at' => 'datetime',
            'leased_until' => 'datetime', 'started_at' => 'datetime', 'delivered_at' => 'datetime'];
    }
}
