<?php

namespace MM\Aeris\Api\Models;

use Illuminate\Database\Eloquent\Model;

class WebhookEndpoint extends Model
{
    public const EVENTS = [
        'environment.provisioned', 'environment.provisioning_failed', 'environment.provisioning_unconfirmed',
        'environment.started', 'environment.stopped', 'environment.removed', 'environment.failed',
        'environment.address_changed', 'environment.deleted', 'environment.operation_unconfirmed', 'environment.operation_resolved',
    ];

    protected $fillable = ['organization_id', 'label', 'url', 'events', 'enabled'];

    protected $hidden = ['signing_secret'];

    /**
     * Encrypt the recoverable HMAC credential independently of public settings.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['organization_id' => 'integer', 'events' => 'array', 'enabled' => 'boolean', 'signing_secret' => 'encrypted'];
    }
}
