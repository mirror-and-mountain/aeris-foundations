<?php

namespace MM\Aeris\Workers\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class WorkerBundleBuild extends Model
{
    use HasUuids;

    protected $guarded = [];

    /**
     * Cast public build parameters and the private download expiry.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['parameters' => 'array', 'expires_at' => 'datetime'];
    }
}
