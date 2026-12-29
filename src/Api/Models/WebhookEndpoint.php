<?php

namespace MM\Aeris\Api\Models;

use Illuminate\Database\Eloquent\Model;

class WebhookEndpoint extends Model
{
    public const EVENTS = [
        'organization.created', 'organization.updated', 'organization.deleted',
        'organization_user.created', 'organization_user.updated', 'organization_user.deleted',
    ];

    protected $fillable = ['label', 'url', 'events', 'enabled'];

    protected $hidden = ['signing_secret'];

    /**
     * Encrypt the recoverable HMAC credential independently of public settings.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['events' => 'array', 'enabled' => 'boolean', 'signing_secret' => 'encrypted'];
    }
}
