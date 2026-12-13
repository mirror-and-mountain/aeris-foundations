<?php

namespace MM\Aeris\Integrations\Cloudflare\Models;

use Illuminate\Database\Eloquent\Model;

class CloudflareSSHHostname extends Model
{
    protected $table = 'cloudflare_ssh_hostnames';

    protected $guarded = ['id'];
}
